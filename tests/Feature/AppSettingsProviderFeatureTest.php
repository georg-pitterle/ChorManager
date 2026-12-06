<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\AuthMiddleware;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\AppSettingsProvider;
use App\Util\PasswordHasher;
use DI\ContainerBuilder;
use Dotenv\Dotenv;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;
use Tests\Unit\Bootstrap;

/**
 * Die Text-Einstellungen werden je Anfrage einmal gelesen.
 *
 * Vorher las die AuthMiddleware bei jeder geschützten Anfrage
 * `session_valid_after` mit einer eigenen Abfrage, und kurz darauf holte die
 * Twig-Global `app_settings` dieselbe Tabelle noch einmal ganz. Zwei Zugriffe
 * je gerenderter Seite, wo einer reicht (Antwort 3B aus Review-Lauf 96).
 */
final class AppSettingsProviderFeatureTest extends TestCase
{
    use TestHttpHelpers;

    private ?User $user = null;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        // Die AuthMiddleware ruft `session_start()` selbst auf, und das ersetzte
        // `$_SESSION` samt der hier gesetzten Benutzerkennung. Eine schon offene
        // Sitzung lässt sie in Ruhe - dieselbe Vorbereitung wie in
        // MiddlewareErrorHandlingFeatureTest.
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }

        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $this->user = null;
        $_SESSION = [];

        parent::tearDown();
    }

    public function testTheWholeTableIsReadOnlyOncePerInstance(): void
    {
        AppSetting::putText('app_name', 'Chorkuma');
        $provider = new AppSettingsProvider();

        $first = $this->settingStatementsDuring(static function () use ($provider): void {
            $provider->all();
        });
        $second = $this->settingStatementsDuring(static function () use ($provider): void {
            $provider->all();
            $provider->text('app_name');
            $provider->all();
        });

        $this->assertCount(1, $first, 'Der erste Zugriff liest genau einmal.');
        $this->assertSame([], $second, 'Jeder weitere Zugriff fragt die Datenbank nicht mehr.');
        $this->assertSame('Chorkuma', $provider->text('app_name'));
    }

    /**
     * Dieselbe Bedeutung wie `AppSetting::text()` - sonst verhielte sich die
     * AuthMiddleware nach der Umstellung anders als vorher.
     */
    public function testASingleSettingMeansExactlyWhatAppSettingTextMeans(): void
    {
        AppSetting::putText('app_name', 'Chorkuma');
        AppSetting::putText('primary_color', '');

        foreach ([['app_name', 'x'], ['primary_color', 'x'], ['never_written', 'x'], ['never_written', null]] as $case) {
            [$key, $default] = $case;

            $this->assertSame(
                AppSetting::text($key, $default),
                (new AppSettingsProvider())->text($key, $default),
                "Schlüssel {$key} wird anders ausgelegt als in AppSetting::text()."
            );
        }
    }

    public function testForgettingTheSnapshotMakesTheNextAccessReadAgain(): void
    {
        AppSetting::putText('app_name', 'Vorher');
        $provider = new AppSettingsProvider();
        $this->assertSame('Vorher', $provider->text('app_name'));

        AppSetting::putText('app_name', 'Nachher');
        $this->assertSame('Vorher', $provider->text('app_name'), 'Der Stand steht bis zum Verwerfen fest.');

        $provider->forget();

        $this->assertSame('Nachher', $provider->text('app_name'));
    }

    /**
     * Der Kern der Umstellung: Die AuthMiddleware aus dem Container nutzt
     * denselben Stand wie die Twig-Global, liest also nicht noch einmal selbst.
     *
     * Geprüft wird das am gebauten Container und nicht an einer von Hand
     * gebauten Middleware - der Dienst ist ein Parameter mit Ersatzwert, und
     * dass die Autowiring-Reflexion einen solchen Parameter überspringt, sieht
     * man der Middleware selbst nicht an (dieselbe Falle wie beim Logger, siehe
     * AuthMiddlewareSessionEndLoggingFeatureTest).
     */
    public function testTheAuthMiddlewareFromTheContainerSharesTheSnapshot(): void
    {
        $container = $this->buildContainer();
        $user = $this->createActiveUser();

        $_SESSION['user_id'] = $user->id;
        $_SESSION['auth_epoch'] = time();

        // Die Twig-Global entsteht beim Rendern und liest den Stand. Dieser eine
        // Zugriff steht hier für sie.
        $container->get(AppSettingsProvider::class)->all();

        $middleware = $container->get(AuthMiddleware::class);
        $this->assertInstanceOf(AuthMiddleware::class, $middleware);

        $statements = $this->settingStatementsDuring(function () use ($middleware): void {
            $response = $middleware->process($this->makeRequest('GET', '/dashboard'), $this->okHandler());
            $this->assertSame(200, $response->getStatusCode(), 'Die Anfrage muss durchkommen.');
        });

        $this->assertSame(
            [],
            $statements,
            'Die AuthMiddleware liest app_settings noch einmal selbst - der Stand wird nicht geteilt.'
        );
    }

    private function createActiveUser(): User
    {
        $this->user = User::create([
            'first_name' => 'Settings',
            'last_name' => 'Tester',
            'email' => 'settings.tester.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('test123'),
            'is_active' => 1,
        ]);

        return $this->user;
    }

    private function buildContainer(): \Psr\Container\ContainerInterface
    {
        $builder = new ContainerBuilder();
        Dotenv::createImmutable(dirname(__DIR__, 2))->safeLoad();
        (require dirname(__DIR__, 2) . '/src/Settings.php')($builder);
        (require dirname(__DIR__, 2) . '/src/Dependencies.php')($builder);

        return $builder->build();
    }

    private function okHandler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
    }

    /**
     * @param callable(): void $run
     * @return list<string>
     */
    private function settingStatementsDuring(callable $run): array
    {
        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $run();
            $log = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        return array_values(array_filter(
            array_map(static fn (array $entry): string => (string) ($entry['query'] ?? ''), $log),
            static fn (string $sql): bool => str_contains($sql, '`app_settings`')
        ));
    }
}
