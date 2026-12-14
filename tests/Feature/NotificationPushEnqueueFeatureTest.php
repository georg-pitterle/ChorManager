<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MailQueue;
use App\Models\PushQueueEntry;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\UserNotificationSetting;
use App\Services\MailQueueService;
use App\Services\NotificationService;
use App\Services\Notifications\InAppMessage;
use App\Services\PushQueueService;
use App\Util\NotificationChannel;
use App\Util\NotificationType;
use App\Util\PasswordHasher;
use App\Util\PushConfig;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * `notify()` reiht Push je Gerät ein - mit denselben drei Instanzen wie Mail
 * und Glocke (Modul, Verwaltung, Person) und der Push-Vorgabe der Gruppe.
 */
final class NotificationPushEnqueueFeatureTest extends TestCase
{
    use TestHttpHelpers;

    private const TEMPLATE = 'emails/notification_project_member_added.twig';

    private User $anna;
    private User $bernd;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->anna = $this->createUser('Anna');
        $this->bernd = $this->createUser('Bernd');
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testOneRowPerDevice(): void
    {
        $this->device($this->anna, 'a1');
        $this->device($this->anna, 'a2');

        $this->notifyAnna(NotificationType::EVENT_CREATED);

        $rows = PushQueueEntry::query()->orderBy('id')->get();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame(PushQueueEntry::STATUS_PENDING, (string) $row->status);
            $this->assertSame(NotificationType::EVENT_CREATED, (string) $row->notification_type);
            $this->assertSame('Neuer Termin: Probe', $row->payload['title']);
            $this->assertSame('/events/7', $row->payload['url']);
            $this->assertSame('event_created:event:7', $row->payload['tag']);
        }
    }

    public function testTasksOffByDefault(): void
    {
        $this->device($this->anna, 'a1');

        $this->notifyAnna(NotificationType::TASK_ASSIGNED);

        $this->assertSame(0, PushQueueEntry::count());
    }

    public function testOptOutRespected(): void
    {
        $this->device($this->anna, 'a1');
        UserNotificationSetting::create([
            'user_id' => $this->anna->id,
            'notification_type' => NotificationType::EVENT_CREATED,
            'channel' => NotificationChannel::PUSH,
            'enabled' => false,
        ]);

        $this->notifyAnna(NotificationType::EVENT_CREATED);

        $this->assertSame(0, PushQueueEntry::count());
        $this->assertSame(1, MailQueue::where('recipient_email', $this->anna->email)->count());
    }

    public function testNothingWithoutPushConfig(): void
    {
        $this->device($this->anna, 'a1');

        $this->notifyAnna(NotificationType::EVENT_CREATED, new PushConfig('', '', ''));

        $this->assertSame(0, PushQueueEntry::count());
    }

    public function testActorGetsNothing(): void
    {
        $this->device($this->anna, 'a1');
        $this->device($this->bernd, 'b1');

        $this->service()->notify(
            NotificationType::EVENT_CREATED,
            [$this->anna, $this->bernd],
            'Neuer Termin',
            self::TEMPLATE,
            $this->inApp(),
            $this->context(),
            (int) $this->anna->id
        );

        $this->assertSame(1, PushQueueEntry::count());
        $subscriptionId = (int) PushQueueEntry::firstOrFail()->push_subscription_id;
        $this->assertSame((int) $this->bernd->id, (int) PushSubscription::findOrFail($subscriptionId)->user_id);
    }

    public function testPushFailureDoesNotStopMail(): void
    {
        $this->device($this->anna, 'a1');
        [$logger, $handler] = $this->logger();
        $queue = $this->createStub(PushQueueService::class);
        $queue->method('enqueueForUsers')->willThrowException(new \RuntimeException('kaputt'));

        $sent = $this->service(null, $queue, $logger)->notify(
            NotificationType::EVENT_CREATED,
            [$this->anna],
            'Neuer Termin',
            self::TEMPLATE,
            $this->inApp(),
            $this->context()
        );

        $this->assertSame(1, $sent);
        $this->assertNotNull($this->recordFor($handler, 'notification.push_failed'));
    }

    private function notifyAnna(string $type, ?PushConfig $config = null): void
    {
        $this->service($config)->notify(
            $type,
            [$this->anna],
            'Neuer Termin',
            self::TEMPLATE,
            $this->inApp(),
            $this->context()
        );
    }

    private function service(
        ?PushConfig $config = null,
        ?PushQueueService $queue = null,
        ?LoggerInterface $logger = null
    ): NotificationService {
        return new NotificationService(
            new MailQueueService(),
            Twig::create(dirname(__DIR__, 2) . '/templates'),
            $logger ?? new NullLogger(),
            ['tasks' => true, 'sponsoring' => true],
            null,
            $config ?? new PushConfig('public', 'private', 'mailto:chor@example.test'),
            $queue
        );
    }

    private function inApp(): InAppMessage
    {
        return new InAppMessage('Neuer Termin: Probe', 'Mittwoch 19:00', '/events/7', 'event', 7);
    }

    /**
     * @return array<string, mixed>
     */
    private function context(): array
    {
        return [
            'project' => (object) [
                'id' => 42,
                'name' => 'Testprojekt',
                'description' => 'Beschreibung',
                'start_date' => null,
                'end_date' => null,
            ],
            'link' => 'https://chor.example/projects/42/members',
            'profile_url' => 'https://chor.example/profile',
        ];
    }

    private function device(User $user, string $suffix): PushSubscription
    {
        $endpoint = 'https://push.example.test/' . $suffix . '-' . bin2hex(random_bytes(4));

        return PushSubscription::create([
            'user_id' => $user->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            'public_key' => 'BPublicKeyPlaceholder',
            'auth_token' => 'AuthPlaceholder',
        ]);
    }

    private function createUser(string $firstName): User
    {
        return User::create([
            'first_name' => $firstName,
            'last_name' => 'Push',
            'email' => strtolower($firstName) . '.queue.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('test123'),
            'is_active' => 1,
        ]);
    }
}
