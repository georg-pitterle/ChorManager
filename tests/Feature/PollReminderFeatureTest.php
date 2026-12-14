<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MailQueue;
use App\Models\NotificationDispatchLog;
use App\Models\Poll;
use App\Models\Task;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\UserNotificationSetting;
use App\Services\MailQueueService;
use App\Services\NotificationReminderService;
use App\Services\NotificationService;
use App\Util\NotificationType;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Wer bei einer offenen Umfrage noch nicht abgestimmt hat, wird die eingestellte
 * Zahl an Tagen vor der Frist einmal erinnert - nur die Zielgruppe, nie wer
 * schon abgestimmt hat.
 *
 * Wie bei den Aufgaben ist das Nicht-Wiederholen der heikle Teil: Der Worker
 * läuft stündlich.
 */
final class PollReminderFeatureTest extends TestCase
{
    use PollFixtures;

    private const BASE_URL = 'https://chor.example';
    private const NOW = '2026-12-14 10:00:00';

    private User $anna;
    private User $bernd;
    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        Carbon::setTestNow(Carbon::parse(self::NOW));

        // Der Dienst durchsucht alle Umfragen und Aufgaben; mit den Seed-Daten
        // im Rücken wäre jede Zählung eine andere. Zurückgenommen wird das mit
        // der Transaktion.
        Poll::query()->delete();
        Task::query()->delete();
        NotificationDispatchLog::query()->delete();

        $this->anna = $this->makePollMember('Amsel');
        $this->bernd = $this->makePollMember('Buchfink');
        $this->outsider = $this->makePollMember('Dohle');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testEveryoneInTheAudienceWhoHasNotVotedIsReminded(): void
    {
        $poll = $this->duePoll();
        $this->markVoted($poll, $this->bernd);

        $this->assertSame(1, $this->service()->processDue(self::BASE_URL));
        $this->assertSame([$this->anna->email], $this->queuedRecipients());

        $entry = UserNotification::where('user_id', $this->anna->id)->firstOrFail();
        $this->assertSame('Umfrage endet bald: Ausflug im Mai: wohin?', $entry->title);
        $this->assertSame('/polls/' . $poll->id, $entry->link);
        $this->assertSame('poll', $entry->entity_type);
    }

    public function testASecondRunEnqueuesNothing(): void
    {
        $this->duePoll();

        $service = $this->service();
        $this->assertSame(2, $service->processDue(self::BASE_URL));
        $this->assertSame(0, $service->processDue(self::BASE_URL));
        $this->assertCount(2, $this->queuedRecipients());
    }

    /** Frist 18.12., drei Tage vorher ist der 15.12. - heute, am 14., noch nicht. */
    public function testAPollIsNotRemindedBeforeItsWindow(): void
    {
        $this->duePoll(closesOn: '2026-12-18');

        $this->assertSame(0, $this->service()->processDue(self::BASE_URL));
    }

    public function testTheWindowFollowsTheDaysSetOnThePoll(): void
    {
        $this->duePoll(closesOn: '2026-12-18', daysBefore: 4);

        $this->assertSame(2, $this->service()->processDue(self::BASE_URL));
    }

    /** Am letzten Tag läuft die Umfrage bis 23:59:59 - die Erinnerung kommt noch. */
    public function testAPollEndingTodayIsStillReminded(): void
    {
        $this->duePoll(closesOn: '2026-12-14', daysBefore: 1);

        $this->assertSame(2, $this->service()->processDue(self::BASE_URL));
    }

    public function testAnInactiveMemberOfTheAudienceIsNotReminded(): void
    {
        $this->duePoll();
        $this->bernd->update(['is_active' => 0]);

        $this->service()->processDue(self::BASE_URL);

        $this->assertSame([$this->anna->email], $this->queuedRecipients());
    }

    public function testZeroDaysSwitchesTheReminderOff(): void
    {
        $this->duePoll(closesOn: '2026-12-14', daysBefore: 0);

        $this->assertSame(0, $this->service()->processDue(self::BASE_URL));
    }

    public function testAClosedPollIsNotReminded(): void
    {
        $poll = $this->duePoll();
        $poll->update(['closes_at' => Carbon::now()->subMinute()]);

        $this->assertSame(0, $this->service()->processDue(self::BASE_URL));
    }

    /**
     * Eine Umfrage, die erst im Erinnerungsfenster gestartet wird, hat ihre
     * Zielgruppe gerade erst angeschrieben - am selben Tag eine zweite Mail
     * wäre Lärm.
     */
    public function testAPollStartedTodayIsNotRemindedTheSameDay(): void
    {
        $this->duePoll(createdAt: Carbon::now()->subHour());

        $this->assertSame(0, $this->service()->processDue(self::BASE_URL));
    }

    /** Wer die Frist verlängert, gibt der Umfrage eine neue Erinnerung. */
    public function testAnExtendedDeadlineRemindsAgain(): void
    {
        $poll = $this->duePoll();
        $service = $this->service();
        $this->assertSame(2, $service->processDue(self::BASE_URL));

        $poll->update(['closes_at' => Carbon::parse('2026-12-17 23:59:59')]);
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00'));

        $this->assertSame(2, $service->processDue(self::BASE_URL));
    }

    public function testWithThePollsModuleOffNobodyIsReminded(): void
    {
        $this->duePoll();

        $this->assertSame(0, $this->service(false)->processDue(self::BASE_URL));
    }

    public function testAnOptedOutMemberDoesNotBlockTheOther(): void
    {
        UserNotificationSetting::create([
            'user_id' => $this->anna->id,
            'notification_type' => NotificationType::POLL_CLOSING_SOON,
            'enabled' => false,
        ]);
        $this->duePoll();

        $this->service()->processDue(self::BASE_URL);

        $this->assertSame([$this->bernd->email], $this->queuedRecipients());
    }

    /**
     * Umfrage mit Anna und Bernd als Zielgruppe, Frist um 23:59:59 am
     * angegebenen Tag, gestartet vor einer Woche.
     */
    private function duePoll(string $closesOn = '2026-12-16', int $daysBefore = 3, ?Carbon $createdAt = null): Poll
    {
        $poll = $this->makePoll(
            closesAt: Carbon::parse($closesOn . ' 23:59:59'),
            audience: ['user' => [(int) $this->anna->id, (int) $this->bernd->id]]
        );
        $poll->forceFill([
            'reminder_days_before' => $daysBefore,
            'created_at' => $createdAt ?? Carbon::now()->subWeek(),
        ])->save();

        return $poll->fresh();
    }

    private function markVoted(Poll $poll, User $user): void
    {
        Capsule::table('poll_participants')->insert(['poll_id' => $poll->id, 'user_id' => $user->id]);
    }

    private function service(bool $moduleOn = true): NotificationReminderService
    {
        $notificationService = new NotificationService(
            new MailQueueService(),
            Twig::create(dirname(__DIR__, 2) . '/templates'),
            new NullLogger(),
            ['polls' => $moduleOn]
        );

        return new NotificationReminderService($notificationService, new NullLogger());
    }

    /** @return list<string> */
    private function queuedRecipients(): array
    {
        return MailQueue::whereIn('recipient_email', [$this->anna->email, $this->bernd->email, $this->outsider->email])
            ->orderBy('id')
            ->pluck('recipient_email')
            ->all();
    }
}
