<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\CalendarFeedService;
use App\Services\EventAudienceService;
use App\Services\NameFormatterService;
use App\Util\PasswordHasher;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Das Kalender-Abo trägt auch die vergangenen Termine.
 *
 * Ein Kalenderprogramm lebt von der Rückschau: Wer im Abo zurückblättert, will
 * die Proben des letzten Halbjahres sehen. Vorher endete der Feed am heutigen
 * Tag, davor stand im Kalender nichts.
 */
final class CalendarFeedPastEventsFeatureTest extends TestCase
{
    use AudienceFixtures;

    private const BASE_URL = 'https://chor.example';

    private CalendarFeedService $service;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->service = new CalendarFeedService(new NameFormatterService());
        $this->user = User::create([
            'email' => 'kalender.' . bin2hex(random_bytes(6)) . '@example.test',
            'password' => PasswordHasher::hash('irrelevant'),
            'first_name' => 'Rita',
            'last_name' => 'Rückblick',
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

    public function testThePastIsPartOfTheSubscription(): void
    {
        $lastWeek = $this->createEvent('Probe letzte Woche', -7);
        $lastYear = $this->createEvent('Konzert im Vorjahr', -400);
        $nextWeek = $this->createEvent('Probe nächste Woche', 7);

        $ics = $this->service->buildEventCalendar($this->user, self::BASE_URL);

        $this->assertStringContainsString('UID:event-' . $lastWeek->id . '@', $ics);
        $this->assertStringContainsString('UID:event-' . $lastYear->id . '@', $ics);
        $this->assertStringContainsString('UID:event-' . $nextWeek->id . '@', $ics);
    }

    /**
     * Die Rückschau hat eine Grenze - Antwort 2A aus Review-Lauf 78.
     *
     * Ohne sie trägt das Abo nach Jahren jeden Termin seit dem ersten Tag, und
     * zwar bei jedem Abruf: Ein Kalenderprogramm holt die Datei mehrmals pro
     * Stunde, je Mitglied. Zwei Jahre decken jedes Zurückblättern ab, das
     * jemand tatsächlich macht.
     */
    public function testTheFeedReachesBackTwoYearsAndNoFurther(): void
    {
        $inside = $this->createEvent('Konzert vor 23 Monaten', -700);
        $outside = $this->createEvent('Probe vor 25 Monaten', -760);

        $ics = $this->service->buildEventCalendar($this->user, self::BASE_URL);

        $this->assertStringContainsString('UID:event-' . $inside->id . '@', $ics);
        $this->assertStringNotContainsString('UID:event-' . $outside->id . '@', $ics);
    }

    /**
     * Die Grenze zählt nach vorn nicht - ein Termin in fünf Jahren gehört in
     * das Abo, sonst fehlte die Jubiläumsplanung darin.
     */
    public function testTheFutureStaysUnbounded(): void
    {
        $farAhead = $this->createEvent('Jubiläum in fünf Jahren', 1825);

        $ics = $this->service->buildEventCalendar($this->user, self::BASE_URL);

        $this->assertStringContainsString('UID:event-' . $farAhead->id . '@', $ics);
    }

    /**
     * Sortiert bleibt nach Beginn, damit der Feed in der Reihenfolge steht, in
     * der die Termine stattgefunden haben beziehungsweise stattfinden werden.
     */
    public function testTheFeedStaysOrderedByStart(): void
    {
        $middle = $this->createEvent('Mitte', -3);
        $oldest = $this->createEvent('Ältester', -30);
        $newest = $this->createEvent('Jüngster', 30);

        $ics = $this->service->buildEventCalendar($this->user, self::BASE_URL);

        $positions = [
            (int) strpos($ics, 'event-' . $oldest->id . '@'),
            (int) strpos($ics, 'event-' . $middle->id . '@'),
            (int) strpos($ics, 'event-' . $newest->id . '@'),
        ];

        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
    }

    /**
     * Aufgaben bleiben davon unberührt: Eine abgeschlossene Aufgabe hat im
     * Kalender nichts verloren, egal wie weit ihr Enddatum zurückliegt.
     */
    public function testCompletedTasksStayOutOfTheFeed(): void
    {
        $this->user->calendar_task_feed = User::CALENDAR_TASK_FEED_COMBINED;
        $this->user->save();

        $project = Project::create([
            'name' => 'Aufgaben im Abo ' . bin2hex(random_bytes(4)),
            'description' => 'Projekt für den Kalender-Test',
        ]);

        $done = Task::create([
            'project_id' => $project->id,
            'name' => 'Längst erledigt',
            'status' => Task::STATUS_DONE,
            'priority' => Task::PRIORITY_MEDIUM,
            'end_date' => Carbon::now()->subDays(20)->toDateString(),
            'created_by' => $this->user->id,
        ]);
        $done->assignees()->sync([$this->user->id]);

        $open = Task::create([
            'project_id' => $project->id,
            'name' => 'Noch offen',
            'status' => Task::STATUS_OPEN,
            'priority' => Task::PRIORITY_MEDIUM,
            'end_date' => Carbon::now()->subDays(20)->toDateString(),
            'created_by' => $this->user->id,
        ]);
        $open->assignees()->sync([$this->user->id]);

        $ics = $this->service->buildEventCalendar($this->user, self::BASE_URL);

        $this->assertStringNotContainsString('task-' . $done->id . '@', $ics);
        $this->assertStringContainsString('task-' . $open->id . '@', $ics);
    }

    private function createEvent(string $title, int $dayOffset): Event
    {
        $day = Carbon::now()->addDays($dayOffset);

        $event = Event::create([
            'title' => $title,
            'starts_at' => $day->copy()->setTime(19, 0),
            'ends_at' => $day->copy()->setTime(21, 0),
        ]);

        $this->giveAudience('event_id', (int) $event->id, ['user' => [(int) $this->user->id]]);

        return $event->fresh();
    }
}
