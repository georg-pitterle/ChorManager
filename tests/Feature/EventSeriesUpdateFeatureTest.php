<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\EventController;
use App\Models\Event;
use App\Models\EventSeries;
use App\Services\EventAudienceNotifier;
use App\Services\EventAudienceService;
use App\Services\NameFormatterService;
use App\Queries\UserQuery;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Serienbearbeitung in EventController::update().
 *
 * Beim Anwenden auf die Serie wurde bisher nur die Uhrzeit übernommen; ein
 * geändertes Datum und der Anmeldeschluss fielen kommentarlos unter den Tisch,
 * während die Erfolgsmeldung erschien.
 */
final class EventSeriesUpdateFeatureTest extends TestCase
{
    use AudienceFixtures;
    use TestHttpHelpers;
    use BuildsControllers;

    private EventController $controller;
    private EventSeries $series;
    /** @var array<int, Event> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $twig = $this->createStub(Twig::class);
        $twig->method('render')->willReturnCallback(
            static fn(ResponseInterface $response): ResponseInterface => $response
        );

        // Die Sitzung steht vor dem Bau des Controllers: Seine EventPolicy liest
        // sie beim Bauen, wie jede Policy des Projekts.
        $_SESSION = ['user_id' => 1, 'can_manage_events' => true];
        $this->controller = $this->eventController(['view' => $twig]);

        $this->series = EventSeries::create([
            'frequency' => 'weekly',
            'recurrence_interval' => 1,
            'weekdays' => '1',
            'end_date' => Carbon::now()->addDays(30)->format('Y-m-d'),
        ]);

        // Drei wöchentliche Termine, jeweils 19:00-21:00.
        $this->events = [];
        foreach ([7, 14, 21] as $index => $daysAhead) {
            $start = Carbon::now()->addDays($daysAhead)->setTime(19, 0);
            $this->events[$index] = Event::create([
                'title' => 'Wochenprobe',
                'starts_at' => $start,
                'ends_at' => (clone $start)->setTime(21, 0),
                'series_id' => $this->series->id,
                'registration_enabled' => true,
                'attendance_required' => true,
            ]);
        }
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

    /** @param array<string, mixed> $overrides */
    private function update(Event $event, array $overrides = []): ResponseInterface
    {
        $body = array_merge([
            'title' => 'Wochenprobe',
            'starts_at' => Carbon::parse($event->starts_at)->format('Y-m-d'),
            'start_time' => '19:00',
            'audience' => [['all' => '1']],
            'end_time' => '21:00',
            'location' => '',
            'registration_enabled' => '1',
            'attendance_required' => '1',
            'update_series' => '1',
        ], $overrides);

        return $this->controller->update(
            $this->makeRequest('POST', '/events/' . $event->id, $body),
            $this->makeResponse(),
            ['id' => (string) $event->id]
        );
    }

    public function testChangingTheDateOfASeriesIsRejectedInsteadOfSilentlyIgnored(): void
    {
        $first = $this->events[0];
        $originalDate = Carbon::parse($first->starts_at)->format('Y-m-d');

        $this->update($first, [
            'starts_at' => Carbon::parse($first->starts_at)->addDay()->format('Y-m-d'),
        ]);

        $first->refresh();

        $this->assertSame(
            $originalDate,
            Carbon::parse($first->starts_at)->format('Y-m-d'),
            'Das Datum darf sich bei einer Serienänderung nicht ändern.'
        );
        $this->assertStringContainsString('nur die Uhrzeit', (string) $_SESSION['error']);
        $this->assertArrayNotHasKey('success', $_SESSION, 'Es darf keine Erfolgsmeldung erscheinen.');
    }

    public function testChangingOnlyTheTimeStillUpdatesTheWholeSeries(): void
    {
        $this->update($this->events[0], ['start_time' => '18:30', 'end_time' => '20:30']);

        foreach ($this->events as $event) {
            $event->refresh();
            $this->assertSame('18:30', Carbon::parse($event->starts_at)->format('H:i'));
            $this->assertSame('20:30', Carbon::parse($event->ends_at)->format('H:i'));
        }

        $this->assertStringContainsString('Serie', (string) $_SESSION['success']);
    }

    public function testRegistrationDeadlineIsAppliedAsALeadTimePerEvent(): void
    {
        $first = $this->events[0];
        // Anmeldeschluss zwei Tage vor dem ersten Termin.
        $deadline = Carbon::parse($first->starts_at)->subDays(2);

        $this->update($first, [
            'registration_deadline' => $deadline->format('Y-m-d\TH:i'),
        ]);

        foreach ($this->events as $event) {
            $event->refresh();

            $this->assertNotNull(
                $event->registration_deadline,
                'Der Anmeldeschluss darf bei einer Serienänderung nicht verworfen werden.'
            );
            $this->assertSame(
                Carbon::parse($event->starts_at)->subDays(2)->format('Y-m-d H:i'),
                Carbon::parse($event->registration_deadline)->format('Y-m-d H:i'),
                'Jeder Termin bekommt denselben Vorlauf, nicht denselben absoluten Zeitpunkt.'
            );
        }

        // Der entscheidende Unterschied: die Termine schließen nicht alle gleichzeitig.
        $this->assertNotSame(
            Carbon::parse($this->events[0]->registration_deadline)->format('Y-m-d H:i'),
            Carbon::parse($this->events[1]->registration_deadline)->format('Y-m-d H:i')
        );
    }

    public function testDeadlineLeadTimeKeepsTheTimeOfDayAcrossTheClockChange(): void
    {
        // Feste Daten um die Umstellung am 27.10.2030, damit der Test nicht nur
        // zweimal im Jahr anschlägt.
        $series = EventSeries::create([
            'frequency' => 'weekly',
            'recurrence_interval' => 1,
            'weekdays' => '1',
            'end_date' => '2030-11-04',
        ]);
        $events = [];
        foreach (['2030-10-21', '2030-10-28', '2030-11-04'] as $day) {
            $events[] = Event::create([
                'title' => 'Wochenprobe',
                'starts_at' => $day . ' 19:00:00',
                'ends_at' => $day . ' 21:00:00',
                'series_id' => $series->id,
                'registration_enabled' => true,
                'attendance_required' => true,
            ]);
        }

        $this->update($events[0], ['registration_deadline' => '2030-10-19T19:00']);

        $this->assertSame(
            ['2030-10-19 19:00', '2030-10-26 19:00', '2030-11-02 19:00'],
            array_map(
                static fn (Event $event): string => Carbon::parse($event->refresh()->registration_deadline)
                    ->format('Y-m-d H:i'),
                $events
            ),
            'Zwei Tage vorher, 19:00 - auch für den Termin nach der Zeitumstellung.'
        );
    }

    public function testClearingTheDeadlineClearsItForTheWholeSeries(): void
    {
        $first = $this->events[0];
        $this->update($first, [
            'registration_deadline' => Carbon::parse($first->starts_at)->subDay()->format('Y-m-d\TH:i'),
        ]);
        $this->assertNotNull($this->events[1]->refresh()->registration_deadline);

        $_SESSION = ['user_id' => 1, 'can_manage_events' => true];
        $this->update($first, ['registration_deadline' => '']);

        foreach ($this->events as $event) {
            $this->assertNull(
                $event->refresh()->registration_deadline,
                'Ein geleerter Anmeldeschluss muss auch in der Serie verschwinden.'
            );
        }
    }

    public function testSingleEventUpdateStillMovesTheDate(): void
    {
        $single = Event::create([
            'title' => 'Einzeltermin',
            'starts_at' => Carbon::now()->addDays(5)->setTime(19, 0),
            'ends_at' => Carbon::now()->addDays(5)->setTime(21, 0),
            'registration_enabled' => false,
            'attendance_required' => false,
        ]);
        $this->openToEveryone($single);
        $newDate = Carbon::now()->addDays(6)->format('Y-m-d');

        $this->controller->update(
            $this->makeRequest('POST', '/events/' . $single->id, [
                'title' => 'Einzeltermin',
                'starts_at' => $newDate,
                'start_time' => '19:00',
                'audience' => [['all' => '1']],
                'end_time' => '21:00',
                'location' => '',
            ]),
            $this->makeResponse(),
            ['id' => (string) $single->id]
        );

        $this->assertSame($newDate, Carbon::parse($single->refresh()->starts_at)->format('Y-m-d'));
    }

    /**
     * Die Mail zur Serienänderung nennt den Titel, der auch gilt.
     *
     * Die Feldgruppen entscheiden, was übertragen wird. Wird "Titel" nicht
     * angehakt, behalten die Termine ihren alten Titel - der Betreff nahm
     * trotzdem den aus dem Formular und kündigte damit eine Umbenennung an, die
     * nicht stattgefunden hat. Dieselbe Regel, die describeSeriesChanges() für
     * Uhrzeit und Ort schon befolgt: Was die Feldgruppen aussparen, hat sich
     * für die Zielgruppe nicht geändert.
     */
    public function testSeriesMailNamesTheTitleThatActuallyApplies(): void
    {
        $notifier = $this->recordingNotifier();
        $first = $this->events[0];
        $this->openToEveryone($first);

        $this->controller = $this->eventController([
            'view' => $this->stubView(),
            'notifier' => $notifier,
        ]);

        $this->update($first, [
            'title' => 'Umbenannte Probe',
            'series_fields' => ['time'],
            'start_time' => '18:30',
            'end_time' => '20:30',
        ]);

        $this->assertSame('Wochenprobe', $first->refresh()->title, 'Der Titel bleibt ungeändert.');
        $this->assertNotSame([], $notifier->calls, 'Die Zeitänderung löst eine Mail aus.');
        $this->assertSame('Termine geändert: Wochenprobe', $notifier->calls[0]['subject']);
        $this->assertSame('Wochenprobe', $notifier->calls[0]['context']['series_title'] ?? null);
    }

    /**
     * Die Gegenprobe: Mit angehakter Feldgruppe "Titel" gilt der neue Name, und
     * dann nennt ihn auch die Mail.
     */
    public function testSeriesMailNamesTheNewTitleWhenItIsApplied(): void
    {
        $notifier = $this->recordingNotifier();
        $first = $this->events[0];
        $this->openToEveryone($first);

        $this->controller = $this->eventController([
            'view' => $this->stubView(),
            'notifier' => $notifier,
        ]);

        $this->update($first, [
            'title' => 'Umbenannte Probe',
            'series_fields' => ['title', 'time'],
            'start_time' => '18:30',
            'end_time' => '20:30',
        ]);

        $this->assertSame('Umbenannte Probe', $first->refresh()->title);
        $this->assertNotSame([], $notifier->calls);
        $this->assertSame('Termine geändert: Umbenannte Probe', $notifier->calls[0]['subject']);
        $this->assertSame('Umbenannte Probe', $notifier->calls[0]['context']['series_title'] ?? null);
    }

    private function stubView(): Twig
    {
        $twig = $this->createStub(Twig::class);
        $twig->method('render')->willReturnCallback(
            static fn(ResponseInterface $response): ResponseInterface => $response
        );

        return $twig;
    }

    /** Hält fest, womit der Controller den Versand beauftragt, ohne etwas zu versenden. */
    private function recordingNotifier(): EventAudienceNotifier
    {
        return new class (new EventAudienceService(), new UserQuery(new NameFormatterService())) extends
            EventAudienceNotifier {
            /** @var list<array{subject: string, context: array<string, mixed>}> */
            public array $calls = [];

            public function notifyAudience(
                string $type,
                array $events,
                string $subject,
                string $template,
                string $inAppBody,
                string $baseUrl,
                ?int $actorId,
                array $extraContext = [],
                ?int $inAppCommentId = null
            ): void {
                $this->calls[] = ['subject' => $subject, 'context' => $extraContext];
            }
        };
    }
}
