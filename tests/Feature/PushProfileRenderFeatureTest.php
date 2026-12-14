<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\User;
use App\Services\MailQueueService;
use App\Services\NotificationService;
use App\Services\PushSubscriptionService;
use App\Util\NotificationChannel;
use App\Util\PasswordHasher;
use App\Util\PushConfig;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Push im Profil und im Layout: nur sichtbar, wenn die Installation
 * VAPID-Schlüssel hat - sonst verspräche die Oberfläche etwas, das nie kommt.
 */
final class PushProfileRenderFeatureTest extends TestCase
{
    use BuildsControllers;

    private const VAPID_KEYS = ['VAPID_PUBLIC_KEY', 'VAPID_PRIVATE_KEY', 'VAPID_SUBJECT'];

    private User $user;

    /** @var array<string, string|false> */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        foreach (self::VAPID_KEYS as $key) {
            $this->previousEnv[$key] = getenv($key);
        }

        $this->user = User::create([
            'first_name' => 'Petra',
            'last_name' => 'Push',
            'email' => 'petra.push.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('test123'),
            'is_active' => 1,
        ]);
        $_SESSION = ['user_id' => (int) $this->user->id];
    }

    protected function tearDown(): void
    {
        foreach ($this->previousEnv as $key => $value) {
            $this->setEnv($key, $value === false ? null : $value);
        }

        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        $_SESSION = [];

        parent::tearDown();
    }

    public function testProfileOffersPushWhenConfigured(): void
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/x';
        PushSubscription::create([
            'user_id' => $this->user->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            'public_key' => 'k',
            'auth_token' => 'a',
        ]);

        $data = $this->profileViewData(new PushConfig('pub', 'priv', 'mailto:chor@example.test'));

        $this->assertTrue($data['push_available']);
        $this->assertSame(1, $data['push_device_count']);
        $this->assertArrayHasKey(NotificationChannel::PUSH, $data['notification_channels']);
        $this->assertSame('Push', $data['notification_channels'][NotificationChannel::PUSH]);

        $html = $this->renderNotificationSettings($data);
        $this->assertMatchesRegularExpression('/name="notifications\[event_created\]\[push\]"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="notifications\[task_assigned\]\[push\]"[^>]*checked/', $html);
        $this->assertStringContainsString('Push auf diesem Gerät', $html);
    }

    public function testProfileHidesPushWithoutConfig(): void
    {
        $data = $this->profileViewData(new PushConfig('', '', ''));

        $this->assertFalse($data['push_available']);
        $this->assertArrayNotHasKey(NotificationChannel::PUSH, $data['notification_channels']);

        $html = $this->renderNotificationSettings($data);
        $this->assertStringNotContainsString('[push]', $html);
        $this->assertStringNotContainsString('Push auf diesem Gerät', $html);
    }

    public function testLayoutCarriesPublicKeyOnlyWhenConfigured(): void
    {
        $this->setEnv('VAPID_PUBLIC_KEY', 'BPublicKeyForTest');
        $this->setEnv('VAPID_PRIVATE_KEY', 'private');
        $this->setEnv('VAPID_SUBJECT', 'mailto:chor@example.test');
        $_SESSION['user_id'] = 4711;
        $html = $this->buildTwig()->getEnvironment()->render('partials/push_banner.twig');
        $this->assertStringContainsString('data-push-public-key="BPublicKeyForTest"', $html);
        // Der Abgleich hängt an der Person - ohne sie wanderte ein geteiltes Gerät nicht mit.
        $this->assertStringContainsString('data-push-user="4711"', $html);
        $this->assertStringContainsString('Benachrichtigungen auf dieses Gerät holen', $html);

        $this->setEnv('VAPID_PRIVATE_KEY', null);
        $html = $this->buildTwig()->getEnvironment()->render('partials/push_banner.twig');
        $this->assertStringNotContainsString('data-push-public-key', $html);
    }

    /**
     * @return array<string, mixed>
     */
    private function profileViewData(PushConfig $config): array
    {
        $captured = null;
        $twig = $this->createStub(Twig::class);
        $twig->method('render')->willReturnCallback(
            function ($response, string $template, array $data) use (&$captured) {
                $captured = $data;

                return $response;
            }
        );

        $notifications = new NotificationService(
            new MailQueueService(),
            Twig::create(dirname(__DIR__, 2) . '/templates'),
            new NullLogger(),
            ['tasks' => true],
            null,
            $config
        );

        $controller = $this->profileController([
            'view' => $twig,
            'notificationService' => $notifications,
            'pushSubscriptions' => new PushSubscriptionService(),
        ]);

        $controller->index((new ServerRequestFactory())->createServerRequest('GET', '/profile'), new SlimResponse());
        $this->assertIsArray($captured);

        return $captured;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderNotificationSettings(array $data): string
    {
        // Die ganze Profilseite, nicht nur der Reiter: Der Reiter wird per include
        // eingebunden, und nur so fällt auf, wenn dort die Daten nicht ankommen.
        return $this->buildTwig()->getEnvironment()->render('profile/index.twig', $data);
    }

    private function buildTwig(): Twig
    {
        $containerBuilder = new ContainerBuilder();
        $settings = require dirname(__DIR__, 2) . '/src/Settings.php';
        $settings($containerBuilder);
        $dependencies = require dirname(__DIR__, 2) . '/src/Dependencies.php';
        $dependencies($containerBuilder);
        $container = $containerBuilder->build();

        return $container->get(Twig::class);
    }

    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}
