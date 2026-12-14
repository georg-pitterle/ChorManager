<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AuthController;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PasswordPolicyService;
use App\Services\PushSubscriptionService;
use App\Services\RateLimiterService;
use App\Services\RememberLoginService;
use App\Services\SessionAuthService;
use App\Queries\UserQuery;
use App\Services\NameFormatterService;
use App\Util\PasswordHasher;
use App\Logging\RequestContext;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Beim Abmelden verliert das Gerät die Push-Nachrichten der Person - und zwar
 * im Logout selbst, solange die Sitzung noch weiß, wer das ist. Ein eigener
 * Aufruf aus dem Browser käme womöglich erst nach dem Ende der Sitzung an
 * und liefe dann ins Leere; ein geteilter Rechner bekäme weiter fremde
 * Nachrichten.
 */
final class PushLogoutFeatureTest extends TestCase
{
    private User $anna;
    private User $bernd;

    private string $rateLimiterDir;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->anna = $this->createUser('Anna');
        $this->bernd = $this->createUser('Bernd');
        $this->rateLimiterDir = sys_get_temp_dir() . '/push-logout-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        $_SESSION = [];

        parent::tearDown();
    }

    public function testLogoutRemovesThisDevice(): void
    {
        $device = $this->device($this->anna, 'anna');
        $_SESSION = ['user_id' => (int) $this->anna->id];

        $this->logout(['push_endpoint' => $device->endpoint]);

        $this->assertNull(PushSubscription::find($device->id));
    }

    public function testLogoutLeavesForeignDeviceAlone(): void
    {
        $foreign = $this->device($this->bernd, 'bernd');
        $_SESSION = ['user_id' => (int) $this->anna->id];

        $this->logout(['push_endpoint' => $foreign->endpoint]);

        $this->assertNotNull(PushSubscription::find($foreign->id));
    }

    public function testLogoutWithoutEndpointStillSignsOut(): void
    {
        $_SESSION = ['user_id' => (int) $this->anna->id];

        $response = $this->logout([]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('Location'));
    }

    /**
     * @param array<string, string> $body
     */
    private function logout(array $body): \Psr\Http\Message\ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/logout');
        if ($body !== []) {
            $request = $request->withParsedBody($body);
        }

        return $this->controller()->logout($request, new SlimResponse());
    }

    private function controller(): AuthController
    {
        return new AuthController(
            $this->createStub(Twig::class),
            new UserQuery(new NameFormatterService()),
            new RememberLoginService(),
            new SessionAuthService(new NameFormatterService(), new RequestContext()),
            new RateLimiterService($this->rateLimiterDir),
            new PasswordPolicyService(),
            new NullLogger(),
            new PushSubscriptionService()
        );
    }

    private function device(User $user, string $suffix): PushSubscription
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/' . $suffix . '-' . bin2hex(random_bytes(4));

        return PushSubscription::create([
            'user_id' => $user->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            'public_key' => 'k',
            'auth_token' => 'a',
        ]);
    }

    private function createUser(string $firstName): User
    {
        return User::create([
            'first_name' => $firstName,
            'last_name' => 'Abmeldung',
            'email' => strtolower($firstName) . '.logout.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('test123'),
            'is_active' => 1,
        ]);
    }
}
