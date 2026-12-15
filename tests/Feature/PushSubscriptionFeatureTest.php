<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\PushSubscriptionController;
use App\Models\PushQueueEntry;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\MailQueueService;
use App\Services\NotificationService;
use App\Services\PushSubscriptionService;
use App\Util\PasswordHasher;
use App\Util\PushConfig;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Views\Twig;
use Tests\Support\PushTestKeys;
use Tests\Unit\Bootstrap;

/**
 * Ein Gerät meldet sich für Push an oder ab.
 *
 * Das Abo folgt der angemeldeten Person: Meldet sich auf demselben Browser
 * jemand anderes an, wandert der Eintrag zu ihr. Abmelden darf jede Person nur
 * ihr eigenes Gerät - sonst könnte man anderen still die Nachrichten abdrehen.
 */
final class PushSubscriptionFeatureTest extends TestCase
{
    use TestHttpHelpers;

    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/abc123';

    private User $anna;
    private User $bernd;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->anna = $this->createUser('Anna');
        $this->bernd = $this->createUser('Bernd');
        $_SESSION = ['user_id' => (int) $this->anna->id];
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

    public function testStoreRegistersDevice(): void
    {
        [$status, $payload] = $this->store($this->validBody());

        $this->assertSame(200, $status);
        $this->assertSame(['ok' => true, 'devices' => 1], $payload);
        $subscription = PushSubscription::firstOrFail();
        $this->assertSame((int) $this->anna->id, (int) $subscription->user_id);
        $this->assertSame(self::ENDPOINT, (string) $subscription->endpoint);
    }

    public function testStoreSameEndpointTwiceKeepsOneRow(): void
    {
        $this->store($this->validBody());
        $this->store($this->validBody());

        $this->assertSame(1, PushSubscription::count());
    }

    public function testSameEndpointMovesToOtherUser(): void
    {
        $this->store($this->validBody());

        $_SESSION = ['user_id' => (int) $this->bernd->id];
        $this->store($this->validBody());

        $this->assertSame(1, PushSubscription::count());
        $this->assertSame((int) $this->bernd->id, (int) PushSubscription::firstOrFail()->user_id);
    }

    /**
     * Wandert ein Gerät zu einer anderen Person, gehen deren noch offene
     * Nachrichten nicht mit: Titel und Text der vorigen Person dürfen nicht
     * auf dem Gerät der nächsten erscheinen. Zugestelltes bleibt als Protokoll.
     */
    public function testMovingDeviceDropsPreviousOwnersOpenMessages(): void
    {
        $this->store($this->validBody());
        $device = PushSubscription::firstOrFail();
        $sent = $this->queued($device, PushQueueEntry::STATUS_SENT);
        foreach ([PushQueueEntry::STATUS_PENDING, PushQueueEntry::STATUS_FAILED, PushQueueEntry::STATUS_SENDING] as $status) {
            $this->queued($device, $status);
        }

        $_SESSION = ['user_id' => (int) $this->bernd->id];
        $this->store($this->validBody());

        $this->assertSame([$sent->id], PushQueueEntry::query()->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function testSameOwnerReRegisteringKeepsOpenMessages(): void
    {
        $this->store($this->validBody());
        $this->queued(PushSubscription::firstOrFail(), PushQueueEntry::STATUS_PENDING);

        $this->store($this->validBody());

        $this->assertSame(1, PushQueueEntry::query()->count());
    }

    public function testHttpEndpointRejected(): void
    {
        [$status, $payload] = $this->store(['endpoint' => 'http://fcm.googleapis.com/fcm/send/x'] + $this->validBody());

        $this->assertSame(422, $status);
        $this->assertFalse($payload['ok']);
        $this->assertSame(0, PushSubscription::count());
    }

    /**
     * Den Endpoint liefert der Browser, also letztlich die Person. Ginge jede
     * https-Adresse durch, schickte der Server POST-Anfragen an beliebige
     * Ziele, auch ins interne Netz (SSRF). Erlaubt sind nur die Push-Dienste
     * der Browserhersteller.
     */
    public function testNonPushServiceHostRejected(): void
    {
        $blocked = [
            'https://10.0.0.5/push',
            'https://intranet.example/push',
            'https://fcm.googleapis.com.evil.example/x',
        ];
        foreach ($blocked as $endpoint) {
            [$status] = $this->store(['endpoint' => $endpoint] + $this->validBody());
            $this->assertSame(422, $status, $endpoint);
        }

        $this->assertSame(0, PushSubscription::count());
    }

    public function testKnownPushServicesAccepted(): void
    {
        $accepted = [
            'https://fcm.googleapis.com/fcm/send/a',
            'https://web.push.apple.com/b',
            'https://updates.push.services.mozilla.com/wpush/v2/c',
            'https://wns2-par02p.notify.windows.com/w/?token=d',
        ];
        foreach ($accepted as $endpoint) {
            [$status] = $this->store(['endpoint' => $endpoint] + $this->validBody());
            $this->assertSame(200, $status, $endpoint);
        }
    }

    public function testMalformedKeysRejected(): void
    {
        [$status] = $this->store(['p256dh' => 'abc'] + $this->validBody());

        $this->assertSame(422, $status);
        $this->assertSame(0, PushSubscription::count());
    }

    /**
     * Ein Schlüssel, der nicht auf der Kurve liegt, lässt die Verschlüsselung
     * scheitern - so ein Gerät darf gar nicht erst in die Tabelle.
     */
    public function testPublicKeyOffTheCurveRejected(): void
    {
        [$status] = $this->store(['p256dh' => PushTestKeys::offCurvePublicKey()] + $this->validBody());

        $this->assertSame(422, $status);
        $this->assertSame(0, PushSubscription::count());
    }

    public function testDeleteRemovesOwnDevice(): void
    {
        $this->store($this->validBody());

        [$status, $payload] = $this->delete(['endpoint' => self::ENDPOINT]);

        $this->assertSame(200, $status);
        $this->assertSame(['ok' => true, 'devices' => 0], $payload);
        $this->assertSame(0, PushSubscription::count());
    }

    public function testDeleteForeignDeviceRemovesNothing(): void
    {
        $this->store($this->validBody());

        $_SESSION = ['user_id' => (int) $this->bernd->id];
        $this->delete(['endpoint' => self::ENDPOINT]);

        $this->assertSame(1, PushSubscription::count());
        $this->assertSame((int) $this->anna->id, (int) PushSubscription::firstOrFail()->user_id);
    }

    public function testWithoutPushConfigReturns404(): void
    {
        [$status] = $this->store($this->validBody(), new PushConfig('', '', ''));

        $this->assertSame(404, $status);
        $this->assertSame(0, PushSubscription::count());
    }

    private function queued(PushSubscription $device, string $status): PushQueueEntry
    {
        return PushQueueEntry::create([
            'push_subscription_id' => $device->id,
            'notification_type' => 'event_created',
            'payload' => ['title' => 'Neuer Termin', 'body' => null, 'url' => '/events/1', 'tag' => 'event_created:event:1'],
            'status' => $status,
            'attempts' => 0,
            'max_attempts' => 3,
            'next_attempt_at' => Carbon::now(),
        ]);
    }

    /**
     * @return array{endpoint: string, p256dh: string, auth: string}
     */
    private function validBody(): array
    {
        return [
            'endpoint' => self::ENDPOINT,
            'p256dh' => PushTestKeys::devicePublicKey(),
            'auth' => PushTestKeys::authToken(),
        ];
    }

    /**
     * @param array<string, string> $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function store(array $body, ?PushConfig $config = null): array
    {
        $response = $this->controller($config)->store(
            $this->makeRequest('POST', '/profile/push-subscriptions', $body),
            $this->makeResponse()
        );

        return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true)];
    }

    /**
     * @param array<string, string> $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function delete(array $body): array
    {
        $response = $this->controller(null)->delete(
            $this->makeRequest('POST', '/profile/push-subscriptions/delete', $body),
            $this->makeResponse()
        );

        return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true)];
    }

    private function controller(?PushConfig $config): PushSubscriptionController
    {
        $notifications = new NotificationService(
            new MailQueueService(),
            Twig::create(dirname(__DIR__, 2) . '/templates'),
            new NullLogger(),
            [],
            null,
            $config ?? new PushConfig('public', 'private', 'mailto:chor@example.test')
        );

        return new PushSubscriptionController(new PushSubscriptionService(), $notifications, new NullLogger());
    }

    private function createUser(string $firstName): User
    {
        return User::create([
            'first_name' => $firstName,
            'last_name' => 'Push',
            'email' => strtolower($firstName) . '.push.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('test123'),
            'is_active' => 1,
        ]);
    }
}
