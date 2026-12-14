<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\MailQueue;
use App\Models\Project;
use App\Models\User;
use App\Models\PushQueueEntry;
use App\Models\PushSubscription;
use App\Models\UserNotification;
use App\Models\UserNotificationSetting;
use App\Services\MailQueueService;
use App\Services\NotificationService;
use App\Services\Notifications\InAppMessage;
use App\Services\Notifications\InAppNotificationStore;
use App\Services\RegistrationReminderService;
use App\Util\NotificationChannel;
use App\Util\NotificationType;
use App\Util\PasswordHasher;
use App\Util\PushConfig;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

class RegistrationReminderServiceFeatureTest extends TestCase
{
    use AudienceFixtures;

    private Event $event;
    private User $attendee;

    protected function setUp(): void
    {
        Bootstrap::setupTestDatabase();
        Bootstrap::getCapsule()?->connection()->beginTransaction();

        AppSetting::updateOrCreate(
            ['setting_key' => 'registration_reminder_days_before'],
            ['setting_value' => '3', 'binary_content' => '', 'mime_type' => 'text/plain']
        );

        $this->event = Event::create([
            'title' => 'Probe Erinnerungstest',
            'starts_at' => Carbon::now()->addDays(2)->setTime(19, 0),
            'ends_at' => Carbon::now()->addDays(2)->setTime(21, 0),
            'registration_enabled' => true,
        ]);
        $this->openToEveryone($this->event);

        // Mindestens eine aktive, unregistrierte Person, damit processDue() in
        // jedem Testfall tatsächlich jemanden anzuschreiben hat - sonst würden
        // Tests wie "vor dem ersten Enqueue markiert" oder "bleibt bei Fehlern
        // unmarkiert" mangels Empfänger nichts prüfen.
        $this->attendee = $this->createUser('Erinnerung', 'Empfaenger');
    }

    protected function tearDown(): void
    {
        $connection = Bootstrap::getCapsule()?->connection();
        if ($connection !== null && $connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $_SESSION = [];
    }

    private function createUser(string $firstName, string $lastName): User
    {
        $suffix = bin2hex(random_bytes(6));

        return User::create([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => "reminder_{$suffix}@example.test",
            'password' => PasswordHasher::hash('test123'),
            'is_active' => true,
        ]);
    }

    private function service(?PushConfig $pushConfig = null): RegistrationReminderService
    {
        return $this->serviceWith(new MailQueueService(), $pushConfig);
    }

    private function notifications(
        MailQueueService $mailQueueService,
        ?PushConfig $pushConfig = null,
        ?InAppNotificationStore $bell = null
    ): NotificationService {
        return new NotificationService(
            $mailQueueService,
            Twig::create(dirname(__DIR__) . '/../templates'),
            new NullLogger(),
            ['registration' => true],
            $bell,
            $pushConfig
        );
    }

    /** Eine Glocke, die nie etwas schreibt - für "kein Kanal hat jemanden erreicht". */
    private function brokenBell(): InAppNotificationStore
    {
        return new class extends InAppNotificationStore {
            public function createMany(string $type, InAppMessage $message, array $userIds, ?int $actorUserId): int
            {
                throw new \RuntimeException('Glocke nicht erreichbar');
            }
        };
    }

    /**
     * Scoped to this test's event so pre-existing dev-seed registration_reminder
     * rows for unrelated events (from concurrently due seed events) cannot mask
     * a failure or make an assertion pass on the neighbouring dataset.
     *
     * @return Collection<int, MailQueue>
     */
    private function reminderMailsForThisEvent(): Collection
    {
        return MailQueue::where('mail_type', MailQueue::MAIL_TYPE_NOTIFICATION)
            ->get()
            ->filter(fn (MailQueue $mail) => ($mail->payload_json['notification_type'] ?? null)
                === NotificationType::EVENT_REGISTRATION_DUE
                && ($mail->payload_json['entity_id'] ?? null) === $this->event->id);
    }

    /**
     * Ein Fehler ausserhalb der Exception-Hierarchie darf den Anspruch auf den
     * Termin nicht festhalten.
     *
     * processDue() markiert den Termin, bevor die erste Mail eingereiht wird,
     * damit zwei gleichzeitige Läufe ihn nicht doppelt anschreiben. Ein
     * TypeError aus einer Vorlage ist ein Error und lief am Auffangblock je
     * Empfänger vorbei: Die Markierung blieb stehen, und die Erinnerung zu
     * diesem Termin ging danach nie mehr raus - ohne Wächter, der das je
     * bemerkt hätte.
     */
    public function testAnErrorDuringEnqueueReleasesTheClaim(): void
    {
        $failingQueue = new class extends MailQueueService {
            public function enqueueNotificationMail(
                string $recipientEmail,
                string $subject,
                string $bodyHtml,
                string $notificationType,
                int $userId,
                ?array $entity = null
            ): MailQueue {
                throw new \Error('Fehler ausserhalb der Exception-Hierarchie.');
            }
        };

        $service = $this->serviceWith($failingQueue, null, $this->brokenBell());

        $enqueued = $service->processDue('https://chor.example');

        $this->assertSame(0, $enqueued);
        $this->assertSame(0, $this->reminderMailsForThisEvent()->count());

        $this->event->refresh();
        $this->assertNull(
            $this->event->registration_reminder_sent_at,
            'Ging keine einzige Mail raus, muss der nächste Lauf es erneut versuchen dürfen.'
        );
    }

    public function testRemindsOnlyUnregisteredUsersAndMarksEvent(): void
    {
        $registered = $this->createUser('Erinnerung', 'Angemeldet');
        EventRegistration::create([
            'event_id' => $this->event->id,
            'user_id' => $registered->id,
            'status' => EventRegistration::STATUS_YES,
            'updated_by' => $registered->id,
        ]);

        $count = $this->service()->processDue('https://chor.example');

        $this->assertGreaterThan(0, $count);

        $reminderMailsForEvent = $this->reminderMailsForThisEvent();

        $this->assertSame(0, $reminderMailsForEvent
            ->filter(fn (MailQueue $mail) => $mail->recipient_email === $registered->email)
            ->count());

        $mail = $reminderMailsForEvent->first();
        $this->assertNotNull($mail);
        $this->assertStringContainsString(
            'https://chor.example/registrations/' . $this->event->id,
            $mail->body_html
        );

        $this->event->refresh();
        $this->assertNotNull($this->event->registration_reminder_sent_at);
    }

    public function testProjectBoundEventOnlyRemindsProjectMembers(): void
    {
        $project = Project::create([
            'name' => 'Erinnerungstest-Projekt ' . bin2hex(random_bytes(4)),
            'description' => 'Fixture project for RegistrationReminderService test',
        ]);

        $member = $this->createUser('Reminder', 'Projektmitglied');
        $nonMember = $this->createUser('Reminder', 'Nichtmitglied');

        $project->users()->attach($member->id);
        // $nonMember is deliberately NOT attached to the project: only
        // project members may be reminded for a project-bound event.

        // Die Bindung an das Projekt läuft allein über die Zielgruppen-Quelle unten.
        // `events.project_id` ist mit 20260722130000 entfallen.
        (new \App\Services\EventAudienceService())->setAudience($this->event, [['project' => [(int) $project->id]]]);

        $this->service()->processDue('https://chor.example');

        $reminderMailsForEvent = $this->reminderMailsForThisEvent();

        $this->assertSame(
            1,
            $reminderMailsForEvent->filter(fn (MailQueue $mail) => $mail->recipient_email === $member->email)->count(),
            'Project member should receive the registration reminder.'
        );
        $this->assertSame(
            0,
            $reminderMailsForEvent->filter(fn (MailQueue $mail) => $mail->recipient_email === $nonMember->email)->count(),
            'Non-member must not receive the registration reminder for a project-bound event.'
        );
    }

    public function testSecondRunSendsNothing(): void
    {
        $this->service()->processDue('https://chor.example');
        $firstCount = $this->reminderMailsForThisEvent()->count();

        $second = $this->service()->processDue('https://chor.example');

        $this->assertSame(0, $second);
        $this->assertSame($firstCount, $this->reminderMailsForThisEvent()->count());
    }

    public function testEventOutsideWindowIsSkipped(): void
    {
        $this->event->update([
            'starts_at' => Carbon::now()->addDays(30),
            'ends_at' => Carbon::now()->addDays(30)->addHours(2),
        ]);

        // Der Rueckgabewert von processDue() zaehlt system-weit alle faelligen
        // Termine, nicht nur diesen - mit echten Seed-Daten waeren auch andere,
        // tatsaechlich faellige Termine faellig. Geprueft wird daher gezielt an
        // diesem Termin: weder Markierung noch Erinnerungsmail.
        $this->service()->processDue('https://chor.example');

        $this->event->refresh();
        $this->assertNull($this->event->registration_reminder_sent_at);
        $this->assertCount(0, $this->reminderMailsForThisEvent());
    }

    public function testDisabledSettingSendsNothing(): void
    {
        AppSetting::where('setting_key', 'registration_reminder_days_before')
            ->update(['setting_value' => '0']);

        $this->assertSame(0, $this->service()->processDue('https://chor.example'));
    }

    private function serviceWith(
        MailQueueService $mailQueueService,
        ?PushConfig $pushConfig = null,
        ?InAppNotificationStore $bell = null
    ): RegistrationReminderService {
        return new RegistrationReminderService($this->notifications($mailQueueService, $pushConfig, $bell), new NullLogger());
    }

    /**
     * Frueher wurde registration_reminder_sent_at unbedingt nach der Empfaengerschleife gesetzt.
     * Scheiterte das Einreihen fuer alle Empfaenger, galt das Event trotzdem als erledigt und
     * niemand bekam je eine Erinnerung.
     */
    public function testEventStaysUnmarkedWhenEveryEnqueueFails(): void
    {
        $mailQueueService = $this->createStub(MailQueueService::class);
        $mailQueueService->method('enqueueNotificationMail')
            ->willThrowException(new \RuntimeException('SMTP-Warteschlange nicht erreichbar'));

        $count = $this->serviceWith($mailQueueService, null, $this->brokenBell())->processDue('https://chor.example');

        $this->assertSame(0, $count);
        $this->event->refresh();
        $this->assertNull($this->event->registration_reminder_sent_at);
    }

    /**
     * Scheitern nur die Mails, hat die Glocke die Mitglieder aber erreicht,
     * bleibt der Termin markiert. Sonst schriebe der stündliche Lauf bis zum
     * Anmeldeschluss jedes Mal einen neuen Glocken-Eintrag und eine neue
     * Push-Nachricht.
     */
    public function testClaimStaysWhenOnlyMailFailsButBellReached(): void
    {
        $mailQueueService = $this->createStub(MailQueueService::class);
        $mailQueueService->method('enqueueNotificationMail')
            ->willThrowException(new \RuntimeException('SMTP-Warteschlange nicht erreichbar'));

        $this->serviceWith($mailQueueService)->processDue('https://chor.example');

        $this->event->refresh();
        $this->assertNotNull($this->event->registration_reminder_sent_at);
    }

    /**
     * Der Marker muss vor dem Versand gesetzt werden, sonst arbeiten zwei parallele Worker
     * dasselbe Event gleichzeitig ab und jeder Empfaenger bekommt die Erinnerung doppelt.
     */
    public function testEventIsClaimedBeforeTheFirstMailIsEnqueued(): void
    {
        $markedDuringSend = null;
        $eventId = (int) $this->event->id;

        $mailQueueService = $this->createStub(MailQueueService::class);
        $mailQueueService->method('enqueueNotificationMail')
            ->willReturnCallback(function () use (&$markedDuringSend, $eventId) {
                $markedDuringSend ??= Event::query()
                    ->whereKey($eventId)
                    ->value('registration_reminder_sent_at');

                return new MailQueue();
            });

        $this->serviceWith($mailQueueService)->processDue('https://chor.example');

        $this->assertNotNull(
            $markedDuringSend,
            'Das Event muss bereits beim ersten Enqueue als beansprucht markiert sein.'
        );
    }

    public function testAlreadyClaimedEventIsSkipped(): void
    {
        $claimedAt = Carbon::now();
        $this->event->update(['registration_reminder_sent_at' => $claimedAt]);

        // Wie bei testEventOutsideWindowIsSkipped(): der Rueckgabewert von
        // processDue() ist system-weit, daher gezielt an diesem Termin geprueft.
        $this->service()->processDue('https://chor.example');

        $this->assertCount(0, $this->reminderMailsForThisEvent());
        $this->event->refresh();
        $this->assertSame(
            $claimedAt->format('Y-m-d H:i:s'),
            $this->event->registration_reminder_sent_at->format('Y-m-d H:i:s')
        );
    }

    /**
     * Seit die Erinnerung ein Anlass ist, lässt sie sich im Profil abbestellen -
     * wer sie abwählt, bekommt keine Mail, die anderen schon.
     */
    public function testOptedOutMemberGetsNoMail(): void
    {
        $other = $this->createUser('Erinnerung', 'Andere');
        UserNotificationSetting::create([
            'user_id' => $this->attendee->id,
            'notification_type' => NotificationType::EVENT_REGISTRATION_DUE,
            'channel' => NotificationChannel::MAIL,
            'enabled' => false,
        ]);

        $this->service()->processDue('https://chor.example');

        $recipients = $this->reminderMailsForThisEvent()->pluck('recipient_email')->all();
        $this->assertNotContains($this->attendee->email, $recipients);
        $this->assertContains($other->email, $recipients);
    }

    public function testBellEntryIsCreated(): void
    {
        $this->service()->processDue('https://chor.example');

        $entry = UserNotification::query()
            ->where('user_id', $this->attendee->id)
            ->where('notification_type', NotificationType::EVENT_REGISTRATION_DUE)
            ->first();
        $this->assertNotNull($entry, 'Die Erinnerung gehört auch in die Glocke.');
        $this->assertSame('/registrations/' . $this->event->id, (string) $entry->link);
    }

    public function testPushIsEnqueued(): void
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/reminder-' . bin2hex(random_bytes(4));
        $device = PushSubscription::create([
            'user_id' => $this->attendee->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            'public_key' => 'k',
            'auth_token' => 'a',
        ]);

        $this->service(new PushConfig('pub', 'priv', 'mailto:chor@example.test'))->processDue('https://chor.example');

        $this->assertSame(1, PushQueueEntry::where('push_subscription_id', $device->id)->count());
    }

    public function testAdminSwitchOffSendsNothing(): void
    {
        AppSetting::updateOrCreate(
            ['setting_key' => NotificationType::settingKey(NotificationType::EVENT_REGISTRATION_DUE)],
            ['setting_value' => '0', 'binary_content' => '', 'mime_type' => 'text/plain']
        );

        $this->service()->processDue('https://chor.example');

        $this->assertCount(0, $this->reminderMailsForThisEvent());
        $this->event->refresh();
        $this->assertNull(
            $this->event->registration_reminder_sent_at,
            'Ein abgeschalteter Anlass darf den Termin nicht als erinnert markieren.'
        );
    }

    public function testTriggerWiringExists(): void
    {
        $middlewarePipeline = file_get_contents(dirname(__DIR__) . '/../src/Middleware.php');
        $this->assertIsString($middlewarePipeline);
        $this->assertStringContainsString('RegistrationReminderMiddleware', $middlewarePipeline);

        $this->assertFileExists(dirname(__DIR__) . '/../bin/send_registration_reminders.php');
        $this->assertFileExists(dirname(__DIR__) . '/../src/Commands/SendRegistrationRemindersCommand.php');

        $appSettings = file_get_contents(dirname(__DIR__) . '/../src/Controllers/AppSettingController.php');
        $this->assertIsString($appSettings);
        $this->assertStringContainsString('registration_reminder_days_before', $appSettings);
    }
}
