<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Event;
use App\Models\User;
use App\Util\PasswordHasher;
use Dotenv\Dotenv;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

/**
 * Ganztägige Termine ("Blocker", Uhrzeit folgt) und mehrtägige Termine
 * (Probenwochenende, Konzertreise) über Anlegen und Bearbeiten.
 */
final class EventAllDayMultiDayFeatureTest extends TestCase
{
    use AudienceFixtures;
    use TestHttpHelpers;
    use TwigViewStubs;
    use BuildsControllers;

    private const SERIES_ERROR = 'Serientermine liegen immer an einem einzigen Tag. '
        . 'Für mehrere Tage bitte einen Einzeltermin anlegen.';

    private static ?Capsule $capsule = null;
    private User $sessionUser;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (self::$capsule !== null) {
            return;
        }

        $envPath = dirname(__DIR__, 2) . '/.env';
        if (file_exists($envPath)) {
            Dotenv::createImmutable(dirname(__DIR__, 2))->safeLoad();
        }

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'mysql',
            'host' => $_ENV['DB_HOST'] ?? $_SERVER['DB_HOST'] ?? 'db',
            'database' => $_ENV['DB_DATABASE'] ?? $_SERVER['DB_DATABASE'] ?? 'db',
            'username' => $_ENV['DB_USERNAME'] ?? $_SERVER['DB_USERNAME'] ?? 'db',
            'password' => $_ENV['DB_PASSWORD'] ?? $_SERVER['DB_PASSWORD'] ?? 'db',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        self::$capsule = $capsule;
    }

    protected function setUp(): void
    {
        parent::setUp();

        self::$capsule?->connection()->beginTransaction();

        $this->sessionUser = User::create([
            'email' => 'allday_' . bin2hex(random_bytes(6)) . '@example.test',
            'password' => PasswordHasher::hash('secret'),
            'first_name' => 'Gert',
            'last_name' => 'Ganztag',
            'is_active' => 1,
        ]);

        $_SESSION = [
            'user_id' => (int) $this->sessionUser->id,
            'can_manage_users' => true,
            'can_manage_events' => true,
        ];
        unset($_SESSION['error']);
    }

    protected function tearDown(): void
    {
        $connection = self::$capsule?->connection();
        if ($connection !== null && $connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testCreateAllDayBlockerWithoutTimes(): void
    {
        $this->create(['title' => 'Konzert (Uhrzeit folgt)', 'starts_at' => '2027-03-14', 'is_all_day' => '1']);

        $event = Event::where('title', 'Konzert (Uhrzeit folgt)')->firstOrFail();
        $this->assertTrue($event->is_all_day);
        $this->assertSame('2027-03-14 00:00:00', $event->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-03-14 23:59:59', $event->ends_at->format('Y-m-d H:i:s'));
    }

    public function testCreateMultiDayRehearsalWeekend(): void
    {
        $this->create([
            'title' => 'Probenwochenende',
            'starts_at' => '2027-03-12',
            'ends_on' => '2027-03-14',
            'start_time' => '18:00',
            'end_time' => '14:00',
        ]);

        $event = Event::where('title', 'Probenwochenende')->firstOrFail();
        $this->assertFalse($event->is_all_day);
        $this->assertSame('2027-03-12 18:00:00', $event->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-03-14 14:00:00', $event->ends_at->format('Y-m-d H:i:s'));
    }

    public function testCreateRejectsEndDateBeforeStartDate(): void
    {
        $this->create([
            'title' => 'Vertippt',
            'starts_at' => '2027-03-14',
            'ends_on' => '2027-03-13',
            'start_time' => '18:00',
            'end_time' => '21:00',
        ]);

        $this->assertSame('Das Enddatum darf nicht vor dem Startdatum liegen.', $_SESSION['error'] ?? null);
        $this->assertNull(Event::where('title', 'Vertippt')->first());
    }

    public function testCreateSeriesRejectsMultiDay(): void
    {
        $before = Event::count();

        $this->create(array_merge($this->weeklySeries('Mehrtägige Serie'), ['ends_on' => '2027-03-02']));

        $this->assertSame(self::SERIES_ERROR, $_SESSION['error'] ?? null);
        $this->assertSame($before, Event::count());
    }

    public function testCreateAllDaySeriesStoresWholeDays(): void
    {
        $this->create(array_merge($this->weeklySeries('Ganztägige Serie'), ['is_all_day' => '1']));

        $events = Event::where('title', 'Ganztägige Serie')->orderBy('starts_at')->get();
        $this->assertCount(3, $events);
        foreach ($events as $event) {
            $this->assertTrue($event->is_all_day);
            $this->assertSame('00:00:00', $event->starts_at->format('H:i:s'));
            $this->assertSame($event->starts_at->format('Y-m-d') . ' 23:59:59', $event->ends_at->format('Y-m-d H:i:s'));
        }
    }

    public function testBlockerGetsTimesLaterAndKeepsAttendance(): void
    {
        $event = $this->openToEveryone(Event::create([
            'title' => 'Blocker',
            'starts_at' => '2027-03-14 00:00:00',
            'ends_at' => '2027-03-14 23:59:59',
            'is_all_day' => true,
        ]));
        Attendance::create(['event_id' => $event->id, 'user_id' => $this->sessionUser->id, 'status' => 'present']);

        $this->update($event, ['starts_at' => '2027-03-14', 'start_time' => '18:00', 'end_time' => '21:00']);

        $event->refresh();
        $this->assertFalse($event->is_all_day);
        $this->assertSame('2027-03-14 18:00:00', $event->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-03-14 21:00:00', $event->ends_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, Attendance::where('event_id', $event->id)->where('status', 'present')->count());
    }

    public function testUpdateSeriesRejectsMultiDay(): void
    {
        $anchor = $this->createWeeklySeries('Montagsprobe');

        $this->update($anchor, [
            'starts_at' => $anchor->starts_at->format('Y-m-d'),
            'ends_on' => $anchor->starts_at->copy()->addDay()->format('Y-m-d'),
            'start_time' => '19:00',
            'end_time' => '21:00',
            'update_series' => '1',
            'series_fields' => ['time'],
        ]);

        $this->assertSame(self::SERIES_ERROR, $_SESSION['error'] ?? null);
        foreach (Event::where('series_id', $anchor->series_id)->get() as $event) {
            $this->assertSame($event->starts_at->format('Y-m-d'), $event->ends_at->format('Y-m-d'));
        }
    }

    public function testUpdateSeriesTransfersAllDayFlag(): void
    {
        $anchor = $this->createWeeklySeries('Montagsprobe');

        $this->update($anchor, [
            'starts_at' => $anchor->starts_at->format('Y-m-d'),
            'is_all_day' => '1',
            'update_series' => '1',
            'series_fields' => ['time'],
        ]);

        $events = Event::where('series_id', $anchor->series_id)->get();
        $this->assertCount(3, $events);
        foreach ($events as $event) {
            $this->assertTrue($event->is_all_day);
            $this->assertSame('00:00:00', $event->starts_at->format('H:i:s'));
            $this->assertSame($event->starts_at->format('Y-m-d') . ' 23:59:59', $event->ends_at->format('Y-m-d H:i:s'));
        }
    }

    public function testEditFormDoesNotPreselectNotification(): void
    {
        $event = $this->openToEveryone(Event::create([
            'title' => 'Korrektur',
            'starts_at' => '2027-03-14 19:00:00',
            'ends_at' => '2027-03-14 21:00:00',
        ]));

        $_SERVER['REQUEST_URI'] = '/events/' . $event->id . '/edit';
        $body = (string) $this->eventController(['view' => $this->createAppTwig('/events')])
            ->edit($this->makeRequest('GET', '/events/' . $event->id . '/edit'), $this->makeResponse(), [
                'id' => (string) $event->id,
            ])
            ->getBody();

        $this->assertMatchesRegularExpression('/id="notify-members-edit"(?:(?!>).)*>/s', $body);
        $this->assertDoesNotMatchRegularExpression('/id="notify-members-edit"(?:(?!>).)*checked/s', $body);
        $this->assertMatchesRegularExpression('/id="notify-members-create"(?:(?!>).)*checked/s', $this->renderIndex());
    }

    public function testCalendarJsonMarksAllDayEventsWithExclusiveEnd(): void
    {
        $event = $this->openToEveryone(Event::create([
            'title' => 'Konzertreise',
            'starts_at' => '2027-03-14 00:00:00',
            'ends_at' => '2027-03-16 23:59:59',
            'is_all_day' => true,
        ]));

        preg_match('/data-calendar-events="([^"]*)"/', $this->renderIndex(['view' => 'calendar']), $match);
        $entries = json_decode(html_entity_decode($match[1] ?? '[]', ENT_QUOTES), true);
        $entry = array_values(array_filter($entries, static fn (array $e): bool => $e['id'] === $event->id))[0] ?? null;

        $this->assertNotNull($entry);
        $this->assertTrue($entry['allDay'] ?? false);
        $this->assertSame('2027-03-14', $entry['start']);
        $this->assertSame('2027-03-17', $entry['end']);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function create(array $overrides): void
    {
        $this->eventController(['view' => $this->createAppTwig('/events')])->create(
            $this->makeRequest('POST', '/events', array_merge(['audience' => [['all' => '1']]], $overrides)),
            $this->makeResponse()
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function update(Event $event, array $overrides): void
    {
        $this->eventController(['view' => $this->createAppTwig('/events')])->update(
            $this->makeRequest('POST', '/events/' . $event->id . '/update', array_merge([
                'title' => (string) $event->title,
                'audience' => [['all' => '1']],
            ], $overrides)),
            $this->makeResponse(),
            ['id' => (string) $event->id]
        );
    }

    /**
     * Drei Montage ab dem 01.03.2027.
     *
     * @return array<string, mixed>
     */
    private function weeklySeries(string $title): array
    {
        return [
            'title' => $title,
            'starts_at' => '2027-03-01',
            'start_time' => '19:00',
            'end_time' => '21:00',
            'repeat' => '1',
            'frequency' => 'weekly',
            'recurrence_interval' => '1',
            'weekdays' => ['1'],
            'series_end_date' => '2027-03-15',
        ];
    }

    private function createWeeklySeries(string $title): Event
    {
        $this->create($this->weeklySeries($title));

        $anchor = Event::where('title', $title)->orderBy('starts_at')->firstOrFail();
        $this->assertNotNull($anchor->series_id);

        return $anchor;
    }

    /**
     * @param array<string, string> $query
     */
    private function renderIndex(array $query = []): string
    {
        $_SERVER['REQUEST_URI'] = '/events';

        return (string) $this->eventController(['view' => $this->createAppTwig('/events')])
            ->index($this->makeRequest('GET', '/events', [], $query), $this->makeResponse())
            ->getBody();
    }
}
