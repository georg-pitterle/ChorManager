<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AuthController;
use App\Logging\RequestContext;
use App\Models\Role;
use App\Models\User;
use App\Queries\UserQuery;
use App\Services\PasswordPolicyService;
use App\Services\RateLimiterService;
use App\Services\RememberLoginService;
use App\Services\SessionAuthService;
use App\Util\PasswordHasher;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

final class AuthLoggingTest extends TestCase
{
    use TestHttpHelpers;

    private string $rateLimiterStoreDir;
    private Role $role;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();

        User::where('email', 'admin@example.org')->delete();

        $this->role = Role::create([
            'name' => 'Auth Logging Test Role ' . bin2hex(random_bytes(4)),
            'hierarchy_level' => 10,
        ]);
        $this->user = User::create([
            'first_name' => 'Admin',
            'last_name' => 'Example',
            'email' => 'admin@example.org',
            'password' => PasswordHasher::hash('correct-password'),
            'is_active' => 1,
        ]);
        $this->user->roles()->attach($this->role->id);

        $this->rateLimiterStoreDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'chormanager_auth_logging_test_' . bin2hex(random_bytes(4));

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $this->user->delete();
        $this->role->delete();

        if (is_dir($this->rateLimiterStoreDir)) {
            foreach (glob($this->rateLimiterStoreDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->rateLimiterStoreDir);
        }

        parent::tearDown();
    }

    public function testSuccessfulLoginIsLogged(): void
    {
        [$logger, $handler] = $this->logger();

        $controller = $this->makeAuthController($logger);
        $this->submitLogin($controller, 'admin@example.org', 'correct-password');

        $this->assertTrue($this->hasEvent($handler, 'auth.login.succeeded'));
    }

    public function testFailedLoginIsLoggedWithReason(): void
    {
        [$logger, $handler] = $this->logger();

        $controller = $this->makeAuthController($logger);
        $this->submitLogin($controller, 'admin@example.org', 'wrong-password');

        $records = $handler->getRecords();
        $match = array_filter(
            $records,
            static fn ($record): bool => ($record->context['event'] ?? null) === 'auth.login.failed'
        );

        $this->assertNotEmpty($match);
        $this->assertSame('bad_credentials', array_values($match)[0]->context['reason']);
    }

    public function testFailedLoginForUnknownEmailIsLoggedWithUnknownUserReason(): void
    {
        [$logger, $handler] = $this->logger();

        $controller = $this->makeAuthController($logger);
        $this->submitLogin($controller, 'no-such-account@example.org', 'whatever-password');

        $records = $handler->getRecords();
        $match = array_filter(
            $records,
            static fn ($record): bool => ($record->context['event'] ?? null) === 'auth.login.failed'
        );

        $this->assertNotEmpty($match);
        $this->assertSame('unknown_user', array_values($match)[0]->context['reason']);
    }

    /**
     * A deactivated member's login attempt must not read as account enumeration:
     * UserQuery::findByEmail filters is_active=1, so the lookup also returns null
     * for a deactivated account. Without a dedicated 'inactive' reason, repeated
     * attempts by an archived member would be indistinguishable from a guess
     * against a nonexistent address in the log.
     */
    public function testFailedLoginForInactiveAccountIsLoggedWithInactiveReason(): void
    {
        [$logger, $handler] = $this->logger();

        $inactiveEmail = 'inactive-member@example.org';
        $inactiveUser = User::create([
            'first_name' => 'Inactive',
            'last_name' => 'Member',
            'email' => $inactiveEmail,
            'password' => PasswordHasher::hash('correct-password'),
            'is_active' => 0,
        ]);

        try {
            $controller = $this->makeAuthController($logger);
            $this->submitLogin($controller, $inactiveEmail, 'correct-password');

            $records = $handler->getRecords();
            $match = array_filter(
                $records,
                static fn ($record): bool => ($record->context['event'] ?? null) === 'auth.login.failed'
            );

            $this->assertNotEmpty($match);
            $this->assertSame('inactive', array_values($match)[0]->context['reason']);
        } finally {
            $inactiveUser->delete();
        }
    }

    public function testPasswordIsNeverLogged(): void
    {
        [$logger, $handler] = $this->logger();

        $controller = $this->makeAuthController($logger);
        $this->submitLogin($controller, 'admin@example.org', 'super-secret-value');

        foreach ($handler->getRecords() as $record) {
            $this->assertStringNotContainsString('super-secret-value', json_encode($record->context));
        }
    }

    public function testLogoutIsLogged(): void
    {
        [$logger, $handler] = $this->logger();

        $controller = $this->makeAuthController($logger);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/logout');
        $controller->logout($request, new SlimResponse());

        $this->assertTrue($this->hasEvent($handler, 'auth.logout'));
    }

    /** Gespeichertes Probenmaterial gehört nach der Abmeldung nicht mehr aufs Gerät. */
    public function testLogoutTellsTheDeviceToClearOfflineMaterial(): void
    {
        [$logger] = $this->logger();
        $controller = $this->makeAuthController($logger);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/logout');

        $_SESSION = [];
        $this->assertSame('', $controller->logout($request, new SlimResponse())->getHeaderLine('Set-Cookie'));

        $_SESSION['user_id'] = 4711;
        $cookie = $controller->logout($request, new SlimResponse())->getHeaderLine('Set-Cookie');
        $this->assertStringStartsWith('offline_purge=1;', $cookie);
        // Das Skript muss es lesen können.
        $this->assertStringNotContainsStringIgnoringCase('httponly', $cookie);
    }

    public function testRateLimitedLoginIsLogged(): void
    {
        [$logger, $handler] = $this->logger();

        $controller = $this->makeAuthController($logger);
        for ($i = 0; $i < 11; $i++) {
            $this->submitLogin($controller, 'admin@example.org', 'wrong-password');
        }

        $this->assertTrue($this->hasEvent($handler, 'auth.login.rate_limited'));
    }

    /**
     * Owner decision: a brute-force signal must survive an operator lowering
     * noise by raising the level to WARNING, so this event is WARNING rather
     * than INFO - consistent with security.csrf.rejected and
     * security.upload.rejected.
     */
    public function testRateLimitedLoginIsLoggedAtWarningLevel(): void
    {
        [$logger, $handler] = $this->logger();

        $controller = $this->makeAuthController($logger);
        for ($i = 0; $i < 11; $i++) {
            $this->submitLogin($controller, 'admin@example.org', 'wrong-password');
        }

        $records = $handler->getRecords();
        $match = array_values(array_filter(
            $records,
            static fn ($record): bool => ($record->context['event'] ?? null) === 'auth.login.rate_limited'
        ));

        $this->assertNotEmpty($match);
        $this->assertSame(\Monolog\Level::Warning, $match[0]->level);
    }

    /**
     * Ein verteilter Brute-Force-Versuch wechselt die Quell-IP pro Versuch. Das Limit muss
     * deshalb zusätzlich pro Zielkonto greifen, sonst bleibt das IP-Limit wirkungslos.
     * Es liegt bewusst weit über dem Limit je IP - siehe den folgenden Test.
     */
    public function testRateLimitAlsoAppliesPerEmailAcrossChangingIpAddresses(): void
    {
        [$logger, $handler] = $this->logger();

        $controller = $this->makeAuthController($logger);
        for ($i = 0; $i <= AuthController::LOGIN_ATTEMPTS_PER_ACCOUNT; $i++) {
            $this->submitLogin(
                $controller,
                'admin@example.org',
                'wrong-password',
                '203.0.' . intdiv($i, 250) . '.' . ($i % 250 + 1)
            );
        }

        $this->assertTrue($this->hasEvent($handler, 'auth.login.rate_limited'));
    }

    /**
     * Das Limit je Konto lag früher bei zehn Versuchen - so niedrig wie das je IP.
     * Wer eine Adresse kannte, hielt das Konto damit von einem einzigen Rechner
     * aus dauerhaft gesperrt: Alle neunzig Sekunden ein falsches Passwort genügte.
     * Heute sperrt ein Angreifer nur seine eigene IP; das Mitglied meldet sich
     * von seiner aus weiter an.
     */
    public function testFailedAttemptsFromOneAddressDoNotLockTheOwnerOut(): void
    {
        [$logger, $handler] = $this->logger();

        $controller = $this->makeAuthController($logger);
        for ($i = 0; $i < 15; $i++) {
            $this->submitLogin($controller, 'admin@example.org', 'wrong-password', '203.0.113.66');
        }
        $this->assertTrue($this->hasEvent($handler, 'auth.login.rate_limited'), 'Die IP des Angreifers ist gebremst');

        $handler->clear();
        $this->submitLogin($controller, 'admin@example.org', 'wrong-password', '198.51.100.20');

        $this->assertFalse($this->hasEvent($handler, 'auth.login.rate_limited'));
    }

    public function testRateLimitPerEmailDoesNotBlockOtherAccounts(): void
    {
        [$logger, $handler] = $this->logger();

        $controller = $this->makeAuthController($logger);
        for ($i = 0; $i < 11; $i++) {
            $this->submitLogin($controller, 'admin@example.org', 'wrong-password', '203.0.113.' . $i);
        }

        $handler->clear();
        $this->submitLogin($controller, 'someone-else@example.org', 'wrong-password', '198.51.100.7');

        $this->assertFalse($this->hasEvent($handler, 'auth.login.rate_limited'));
    }

    private function makeAuthController(Logger $logger): AuthController
    {
        return new AuthController(
            $this->createStub(Twig::class),
            new UserQuery(new \App\Services\NameFormatterService()),
            new RememberLoginService(),
            new SessionAuthService(new \App\Services\NameFormatterService(), new RequestContext()),
            new RateLimiterService($this->rateLimiterStoreDir),
            new PasswordPolicyService(),
            $logger
        );
    }

    private function submitLogin(
        AuthController $controller,
        string $email,
        string $password,
        string $remoteAddress = '198.51.100.1'
    ): ResponseInterface {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/login', ['REMOTE_ADDR' => $remoteAddress])
            ->withParsedBody([
                'email' => $email,
                'password' => $password,
            ]);

        return $controller->processLogin($request, new SlimResponse());
    }
}
