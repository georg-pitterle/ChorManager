<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PushQueueEntry;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Push\WebPushSender;
use App\Util\PasswordHasher;
use App\Util\PushConfig;
use Carbon\Carbon;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Capsule\Manager as Capsule;
use Minishlink\WebPush\VAPID;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\PushTestKeys;
use Tests\Unit\Bootstrap;

/**
 * Der Sender mit der echten Bibliothek - nur das HTTP ist ersetzt. Die übrigen
 * Push-Tests laufen über FakePushSender und sehen deshalb nicht, woran die
 * Verschlüsselung scheitern kann.
 */
final class WebPushSenderFeatureTest extends TestCase
{
    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->anna = User::create([
            'first_name' => 'Anna',
            'last_name' => 'Sender',
            'email' => 'anna.sender.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('test123'),
            'is_active' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testHealthyDeviceIsDelivered(): void
    {
        $entry = $this->entry($this->device(PushTestKeys::devicePublicKey()));
        $http = $this->http();

        $results = $this->sender($http)->send([$entry]);

        $this->assertTrue($results[$entry->id]->success);
        $this->assertCount(1, $http->requests);
        $this->assertSame('fcm.googleapis.com', $http->requests[0]->getUri()->getHost());
    }

    /**
     * Ein Gerät mit kaputtem Schlüssel (an der Anmeldung vorbei in die Tabelle
     * gekommen) scheitert allein - die anderen Geräte im selben Lauf werden
     * trotzdem beliefert.
     */
    public function testBrokenDeviceKeyDoesNotStopOtherDevices(): void
    {
        $broken = $this->entry($this->device(PushTestKeys::offCurvePublicKey()));
        $healthy = $this->entry($this->device(PushTestKeys::devicePublicKey()));
        $http = $this->http();

        $results = $this->sender($http)->send([$broken, $healthy]);

        $this->assertFalse($results[$broken->id]->success);
        $this->assertNotNull($results[$broken->id]->error);
        $this->assertTrue($results[$healthy->id]->success);
        $this->assertCount(1, $http->requests);
    }

    public function testGoneDeviceIsReported(): void
    {
        $entry = $this->entry($this->device(PushTestKeys::devicePublicKey()));

        $results = $this->sender($this->http(410))->send([$entry]);

        $this->assertFalse($results[$entry->id]->success);
        $this->assertTrue($results[$entry->id]->subscriptionGone);
    }

    private function sender(ClientInterface $http): WebPushSender
    {
        $keys = VAPID::createVapidKeys();

        return new WebPushSender(new PushConfig($keys['publicKey'], $keys['privateKey'], 'mailto:chor@example.test'), $http);
    }

    private function http(int $status = 201): ClientInterface
    {
        return new class ($status) implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $requests = [];

            public function __construct(private readonly int $status)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;

                return new Response($this->status);
            }
        };
    }

    private function device(string $publicKey): PushSubscription
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/' . bin2hex(random_bytes(6));

        return PushSubscription::create([
            'user_id' => $this->anna->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            'public_key' => $publicKey,
            'auth_token' => PushTestKeys::authToken(),
        ]);
    }

    private function entry(PushSubscription $device): PushQueueEntry
    {
        return PushQueueEntry::create([
            'push_subscription_id' => $device->id,
            'notification_type' => 'event_created',
            'payload' => ['title' => 'Neuer Termin', 'body' => null, 'url' => '/events/1', 'tag' => 'event_created:event:1'],
            'status' => PushQueueEntry::STATUS_SENDING,
            'attempts' => 0,
            'max_attempts' => 3,
            'next_attempt_at' => Carbon::now(),
        ]);
    }
}
