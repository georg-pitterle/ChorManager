<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\EventController;
use App\Models\Comment;
use App\Models\Event;
use App\Models\EventSeries;
use App\Models\MailQueue;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\EventAudienceService;
use App\Services\MailQueueService;
use App\Services\NotificationService;
use App\Util\NotificationType;
use App\Util\PasswordHasher;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Die Termin-Auslöser.
 *
 * Der wichtigste Fall ist die Serie: Wer ein Halbjahr Montagsproben anlegt,
 * darf nicht vierzig Mails je Mitglied auslösen. Genauso wichtig ist die
 * Gegenrichtung - eine Korrektur an der Beschreibung darf gar keine auslösen.
 */
final class NotificationEventTriggersFeatureTest extends TestCase
{
    use AudienceFixtures;
    use TestHttpHelpers;
    use BuildsControllers;

    private EventController $controller;
    private User $singer;
    private User $organiser;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->singer = $this->createUser('Sabine', 'Sopran');
        $this->organiser = $this->createUser('Otto', 'Organisator');

        // Stub statt Mock: Der Controller rendert hier nichts, was geprüft wird -
        // ein Mock ohne Erwartungen meldet das zu Recht als überflüssig.
        $twig = $this->createStub(Twig::class);
        $twig->method('render')->willReturnCallback(
            static fn (ResponseInterface $response): ResponseInterface => $response
        );

        // Die Sitzung steht vor dem Bau des Controllers: Seine EventPolicy liest
        // sie beim Bauen, wie jede Policy des Projekts.
        $_SESSION = ['user_id' => (int) $this->organiser->id, 'can_manage_events' => true];

        $this->controller = $this->eventController([
            'view' => $twig,
            'notificationService' => new NotificationService(
                new MailQueueService(),
                Twig::create(dirname(__DIR__, 2) . '/templates'),
                new NullLogger(),
                []
            ),
        ]);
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

    public function testANewSingleEventNotifiesItsAudienceOnce(): void
    {
        $this->createEventViaController();

        $this->assertSame(1, $this->queuedCount());
        $this->assertSame(
            NotificationType::EVENT_CREATED,
            $this->firstQueued()->payload_json['notification_type']
        );
    }

    /**
     * Zwanzig Termine, eine Mail. Der Punkt der ganzen Sammelmail.
     */
    public function testAWholeSeriesProducesExactlyOneMailPerRecipient(): void
    {
        $firstDay = Carbon::now()->addWeek()->next(Carbon::MONDAY)->format('Y-m-d');
        $before = EventSeries::max('id') ?? 0;

        $this->controller->create(
            $this->makeRequest('POST', '/events', $this->body([
                'starts_at' => $firstDay,
                'repeat' => '1',
                'frequency' => 'weekly',
                'recurrence_interval' => '1',
                'weekdays' => ['1'],
                'series_end_date' => Carbon::parse($firstDay)->addWeeks(19)->format('Y-m-d'),
            ])),
            $this->makeResponse()
        );

        $series = EventSeries::where('id', '>', $before)->orderBy('id', 'desc')->first();
        $this->assertNotNull($series);
        $this->assertGreaterThan(
            10,
            Event::where('series_id', $series->id)->count(),
            'Die Serie muss viele Termine haben, sonst prüft der Test nichts.'
        );

        $this->assertSame(1, $this->queuedCount(), 'Eine Serie ist eine Mail, nicht eine je Termin.');
    }

    /**
     * Das Häkchen ist die Notbremse für Korrekturen - ohne es ginge jede
     * Tippfehler-Behebung an den ganzen Chor.
     */
    public function testUncheckingTheNotifyBoxKeepsItQuiet(): void
    {
        $this->controller->create(
            $this->makeRequest('POST', '/events', $this->body([
                'notify_members_present' => '1',
                // 'notify_members' fehlt - genau das sendet ein Browser bei
                // einem leeren Kästchen.
            ])),
            $this->makeResponse()
        );

        $this->assertSame(0, $this->queuedCount());
    }

    public function testAMovedEventNotifiesItsAudience(): void
    {
        $event = $this->createEventViaController();
        $this->clearQueue();

        $this->updateEvent($event, ['start_time' => '20:30', 'end_time' => '22:00']);

        $this->assertSame(1, $this->queuedCount());
        $this->assertSame(
            NotificationType::EVENT_CHANGED,
            $this->firstQueued()->payload_json['notification_type']
        );
    }

    public function testAChangedLocationNotifiesItsAudience(): void
    {
        $event = $this->createEventViaController();
        $this->clearQueue();

        $this->updateEvent($event, ['location' => 'Aula der Musikschule']);

        $this->assertSame(1, $this->queuedCount());
    }

    /**
     * Ein anderer Titel ist kein Grund, den ganzen Chor anzuschreiben - wer
     * jede Kleinigkeit meldet, gewöhnt den Leuten das Hinsehen ab.
     */
    public function testARenamedEventStaysQuiet(): void
    {
        $event = $this->createEventViaController();
        $this->clearQueue();

        $this->updateEvent($event, ['title' => 'Hauptprobe (korrigiert)']);

        $this->assertSame(0, $this->queuedCount());
    }

    /**
     * Eine Serienänderung meldet sich - und zwar einmal.
     *
     * Das Häkchen "Mitglieder benachrichtigen" steht im Bearbeiten-Formular
     * unabhängig davon, ob die Änderung auf die Serie wirkt. Der Serien-Zweig hat
     * es lange nicht gelesen: Wer die Uhrzeit aller restlichen Montagsproben
     * verschob, verschob sie stumm, obwohl das gesetzte Häkchen das Gegenteil
     * versprach.
     */
    public function testAMovedSeriesNotifiesItsAudienceOnce(): void
    {
        $anchor = $this->createSeriesViaController();
        $this->clearQueue();

        $this->updateSeries($anchor, ['start_time' => '20:30', 'end_time' => '22:00']);

        $this->assertSame(1, $this->queuedCount(), 'Eine Serienänderung ist eine Mail, nicht eine je Termin.');
        $queued = $this->firstQueued();
        $this->assertSame(NotificationType::EVENT_CHANGED, $queued->payload_json['notification_type']);

        // Die Mail selbst, nicht nur die Warteschlangenzeile: Der Serien-Zweig der
        // Vorlage wird hier mit einem echten Versand gerendert.
        $body = (string) $queued->body_html;
        $this->assertStringContainsString('Termine haben sich geändert', $body);
        $this->assertStringContainsString('Beginn neu', $body);
        $this->assertStringContainsString('20:30 Uhr', $body);
    }

    /**
     * In der Glocke steht die Tageszeit ohne Datum: Die Serienänderung überträgt
     * die Uhrzeit auf jeden Folgetermin, jeder behält aber seinen eigenen Tag. Das
     * Datum des bearbeiteten Termins wäre für die übrigen falsch.
     */
    public function testAMovedSeriesRingsTheBellWithCountAndTimeOfDay(): void
    {
        $anchor = $this->createSeriesViaController();
        $count = Event::where('series_id', $anchor->series_id)->count();

        $this->updateSeries($anchor, ['start_time' => '20:30', 'end_time' => '22:00']);

        $entry = $this->bell(NotificationType::EVENT_CHANGED);
        $this->assertSame('Termine geändert: ' . $anchor->title, $entry->title);
        $body = (string) $entry->body;
        $this->assertStringContainsString($count . ' Termine ab ', $body);
        $this->assertStringContainsString('Beginn: 20:30 Uhr', $body);
        // Der Beginn der Serie darf dastehen ("6 Termine ab ..."), die geänderte
        // Uhrzeit aber kein Datum tragen: Sie gilt für jeden Tag der Serie.
        $this->assertStringNotContainsString(
            'Beginn: ' . Carbon::parse($anchor->starts_at)->format('d.m.Y'),
            $body,
            'Das Datum des bearbeiteten Termins gilt nicht für die übrigen.'
        );
    }

    /**
     * Gemeldet wird nur, was der Serien-Schreibweg tatsächlich überträgt. Ist die
     * Feldgruppe "Uhrzeit" abgewählt, bleibt jeder Termin bei seiner Zeit - dann
     * hat sich für die Zielgruppe nichts geändert.
     */
    public function testASeriesChangeOutsideTheChosenFieldGroupsStaysQuiet(): void
    {
        $anchor = $this->createSeriesViaController();
        $this->clearQueue();

        $this->updateSeries(
            $anchor,
            ['start_time' => '20:30', 'end_time' => '22:00'],
            ['title', 'location', 'registration', 'attendance', 'audience']
        );

        $this->assertSame(0, $this->queuedCount());
    }

    public function testARenamedSeriesStaysQuiet(): void
    {
        $anchor = $this->createSeriesViaController();
        $this->clearQueue();

        $this->updateSeries($anchor, ['title' => 'Montagsprobe (korrigiert)']);

        $this->assertSame(0, $this->queuedCount());
    }

    public function testASilencedSeriesChangeSendsNothing(): void
    {
        $anchor = $this->createSeriesViaController();
        $this->clearQueue();

        $this->updateSeries($anchor, [
            'start_time' => '20:30',
            'end_time' => '22:00',
            'notify_members_present' => '1',
            // 'notify_members' fehlt - das leere Kästchen des Browsers.
        ]);

        $this->assertSame(0, $this->queuedCount());
    }

    public function testADeletedEventNotifiesTheAudienceItStillHad(): void
    {
        $event = $this->createEventViaController();
        $this->clearQueue();

        $this->controller->delete(
            $this->makeRequest('POST', '/events/' . $event->id . '/delete'),
            $this->makeResponse(),
            ['id' => (string) $event->id]
        );

        $this->assertNull(Event::find($event->id));
        $this->assertSame(
            1,
            $this->queuedCount(),
            'Die Empfänger müssen vor dem Löschen ermittelt worden sein.'
        );
        $this->assertSame(
            NotificationType::EVENT_CANCELLED,
            $this->firstQueued()->payload_json['notification_type']
        );
    }

    /** Auch die Absage einer ganzen Serie ist eine Mail je Person, nicht eine je Termin. */
    public function testADeletedSeriesNotifiesItsAudienceOnce(): void
    {
        $anchor = $this->createSeriesViaController();
        $this->clearQueue();

        $this->eventSeriesController([
            'view' => $this->createStub(Twig::class),
            'notificationService' => new NotificationService(
                new MailQueueService(),
                Twig::create(dirname(__DIR__, 2) . '/templates'),
                new NullLogger(),
                []
            ),
        ])->delete(
            $this->makeRequest('POST', '/events/' . $anchor->id . '/delete-series'),
            $this->makeResponse(),
            ['id' => (string) $anchor->id]
        );

        $this->assertSame(0, Event::where('series_id', $anchor->series_id)->count());
        $this->assertSame(1, $this->queuedCount());
        $this->assertSame(
            NotificationType::EVENT_CANCELLED,
            $this->firstQueued()->payload_json['notification_type']
        );
        $this->assertSame('Abgesagt: ' . $anchor->title, $this->firstQueued()->subject);
    }

    public function testAPrivateNoteIsNotSentAround(): void
    {
        $event = $this->createEventViaController();
        $this->clearQueue();

        $this->controller->addNote(
            $this->makeRequest('POST', '/events/' . $event->id . '/notes', [
                'content' => 'Nur für mich.',
                'is_private' => '1',
            ]),
            $this->makeResponse(),
            ['id' => (string) $event->id]
        );

        $this->assertSame(0, $this->queuedCount());
    }

    public function testAPublicNoteReachesTheAudience(): void
    {
        $event = $this->createEventViaController();
        $this->clearQueue();

        $this->controller->addNote(
            $this->makeRequest('POST', '/events/' . $event->id . '/notes', [
                'content' => 'Bitte Notenmappen mitbringen.',
            ]),
            $this->makeResponse(),
            ['id' => (string) $event->id]
        );

        $this->assertSame(1, $this->queuedCount());
        $this->assertSame(
            NotificationType::EVENT_NOTE,
            $this->firstQueued()->payload_json['notification_type']
        );
    }

    public function testANewEventRingsTheBellWithDateAndLink(): void
    {
        $event = $this->createEventViaController();

        $entry = $this->bell(NotificationType::EVENT_CREATED);
        $this->assertSame('Neuer Termin: ' . $event->title, $entry->title);
        $this->assertSame($event->starts_at->format('d.m.Y, H:i') . ' Uhr', $entry->body);
        $this->assertSame('/events/' . $event->id, $entry->link);
        $this->assertSame('event', $entry->entity_type);
        $this->assertSame((int) $event->id, $entry->entity_id);
    }

    public function testANewAllDayEventRingsTheBellWithoutTime(): void
    {
        $day = Carbon::now()->addDays(10);
        $this->controller->create(
            $this->makeRequest('POST', '/events', $this->body([
                'starts_at' => $day->format('Y-m-d'),
                'ends_on' => $day->copy()->addDays(2)->format('Y-m-d'),
                'is_all_day' => '1',
            ])),
            $this->makeResponse()
        );

        $entry = $this->bell(NotificationType::EVENT_CREATED);
        $this->assertSame(
            $day->format('d.m.Y') . ' bis ' . $day->copy()->addDays(2)->format('d.m.Y') . ' (ganztägig)',
            $entry->body
        );
    }

    public function testASeriesRingsTheBellOnceWithCountAndStart(): void
    {
        $firstDay = Carbon::now()->addWeek()->next(Carbon::MONDAY);

        $this->controller->create(
            $this->makeRequest('POST', '/events', $this->body([
                'starts_at' => $firstDay->format('Y-m-d'),
                'repeat' => '1',
                'frequency' => 'weekly',
                'recurrence_interval' => '1',
                'weekdays' => ['1'],
                'series_end_date' => $firstDay->copy()->addWeeks(3)->format('Y-m-d'),
            ])),
            $this->makeResponse()
        );

        $entries = UserNotification::where('user_id', $this->singer->id)
            ->where('notification_type', NotificationType::EVENT_CREATED)
            ->get();
        $this->assertCount(1, $entries, 'Eine Serie ist ein Eintrag, nicht einer je Termin.');
        $this->assertSame('4 Termine ab ' . $firstDay->format('d.m.Y'), $entries->first()->body);
    }

    public function testAMovedEventRingsTheBellWithTheNewTime(): void
    {
        $event = $this->createEventViaController();

        $this->updateEvent($event, ['start_time' => '20:30', 'end_time' => '22:00']);

        $entry = $this->bell(NotificationType::EVENT_CHANGED);
        $this->assertSame('Termin geändert: ' . $event->title, $entry->title);
        $this->assertStringContainsString(
            'Beginn: ' . $event->starts_at->format('d.m.Y') . ' 20:30 Uhr',
            (string) $entry->body
        );
        $this->assertSame('/events/' . $event->id, $entry->link);
    }

    /**
     * Wird aus einem Termin mit Uhrzeit ein ganztägiger, muss das in der
     * Meldung stehen - "00:00 Uhr" wäre eine Behauptung, die niemand meinte.
     */
    public function testATermTurnedAllDayRingsTheBellWithAllDay(): void
    {
        $event = $this->createEventViaController();

        $this->updateEvent($event, ['is_all_day' => '1', 'start_time' => '', 'end_time' => '']);

        $entry = $this->bell(NotificationType::EVENT_CHANGED);
        $this->assertStringContainsString(
            'Beginn: ' . $event->starts_at->format('d.m.Y') . ' (ganztägig)',
            (string) $entry->body
        );
    }

    public function testACancelledEventLinksToTheOverview(): void
    {
        $event = $this->createEventViaController();

        $this->controller->delete(
            $this->makeRequest('POST', '/events/' . $event->id . '/delete'),
            $this->makeResponse(),
            ['id' => (string) $event->id]
        );

        $entry = $this->bell(NotificationType::EVENT_CANCELLED);
        $this->assertSame('Abgesagt: ' . $event->title, $entry->title);
        $this->assertSame($event->starts_at->format('d.m.Y, H:i') . ' Uhr', $entry->body);
        $this->assertSame('/events', $entry->link);
        $this->assertNull($entry->entity_type);
        $this->assertNull($entry->entity_id);
    }

    public function testAPublicNoteRingsTheBellWithTheNote(): void
    {
        $event = $this->createEventViaController();

        $this->controller->addNote(
            $this->makeRequest('POST', '/events/' . $event->id . '/notes', [
                'content' => 'Bitte Notenmappen mitbringen.',
            ]),
            $this->makeResponse(),
            ['id' => (string) $event->id]
        );

        $entry = $this->bell(NotificationType::EVENT_NOTE);
        $this->assertSame('Bemerkung zu: ' . $event->title, $entry->title);
        $this->assertStringEndsWith('Bitte Notenmappen mitbringen.', (string) $entry->body);
        $this->assertSame('/events/' . $event->id, $entry->link);
    }

    /**
     * Wer eine Bemerkung löscht, nimmt sie auch aus der Glocke aller anderen -
     * sonst bliebe ein versehentlich geposteter Text bis zu 180 Tage lesbar.
     */
    public function testDeletingANoteRemovesItFromTheBell(): void
    {
        $event = $this->createEventViaController();
        $note = $this->postNote($event, 'Meine Nummer: 0664 1234567');
        $this->assertSame(1, UserNotification::where('notification_type', NotificationType::EVENT_NOTE)->count());

        $this->controller->deleteNote(
            $this->makeRequest('POST', '/events/' . $event->id . '/notes/' . $note->id . '/delete'),
            $this->makeResponse(),
            ['id' => (string) $event->id, 'note_id' => (string) $note->id]
        );

        $this->assertSame(0, UserNotification::where('notification_type', NotificationType::EVENT_NOTE)->count());
    }

    public function testEditingANoteRewritesTheBellText(): void
    {
        $event = $this->createEventViaController();
        $note = $this->postNote($event, 'Meine Nummer: 0664 1234567');

        $this->controller->updateNote(
            $this->makeRequest('POST', '/events/' . $event->id . '/notes/' . $note->id . '/update', [
                'content' => 'Bitte Notenmappen mitbringen.',
            ]),
            $this->makeResponse(),
            ['id' => (string) $event->id, 'note_id' => (string) $note->id]
        );

        $body = (string) $this->bell(NotificationType::EVENT_NOTE)->body;
        $this->assertStringEndsWith('Bitte Notenmappen mitbringen.', $body);
        $this->assertStringNotContainsString('0664', $body);
    }

    public function testAPrivateNoteRingsNoBell(): void
    {
        $event = $this->createEventViaController();

        $this->controller->addNote(
            $this->makeRequest('POST', '/events/' . $event->id . '/notes', [
                'content' => 'Nur für mich.',
                'is_private' => '1',
            ]),
            $this->makeResponse(),
            ['id' => (string) $event->id]
        );

        $this->assertSame(0, UserNotification::where('notification_type', NotificationType::EVENT_NOTE)->count());
    }

    private function postNote(Event $event, string $content): Comment
    {
        $this->controller->addNote(
            $this->makeRequest('POST', '/events/' . $event->id . '/notes', ['content' => $content]),
            $this->makeResponse(),
            ['id' => (string) $event->id]
        );

        return Comment::where('entity_type', 'event')
            ->where('entity_id', $event->id)
            ->orderByDesc('id')
            ->firstOrFail();
    }

    private function bell(string $type): UserNotification
    {
        return UserNotification::where('user_id', $this->singer->id)
            ->where('notification_type', $type)
            ->orderByDesc('id')
            ->firstOrFail();
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function body(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Hauptprobe ' . bin2hex(random_bytes(3)),
            'starts_at' => Carbon::now()->addDays(10)->format('Y-m-d'),
            'start_time' => '19:00',
            'audience' => [['all' => '1']],
            'end_time' => '21:00',
            'location' => 'Pfarrsaal Zentrum',
            'audience' => [['conditions' => ['user' => [(string) $this->singer->id]]]],
        ], $overrides);
    }

    private function createEventViaController(): Event
    {
        $before = Event::max('id') ?? 0;

        $this->controller->create(
            $this->makeRequest('POST', '/events', $this->body()),
            $this->makeResponse()
        );

        $event = Event::where('id', '>', $before)->orderBy('id', 'desc')->first();
        $this->assertNotNull($event, 'Der Termin muss angelegt worden sein.');

        // Zielgruppe absichern: Ohne sie prüfte der Test nur, dass niemand
        // benachrichtigt wird.
        if ($event->audienceFilters()->count() === 0) {
            $this->giveAudience('event_id', (int) $event->id, ['user' => [(int) $this->singer->id]]);
        }

        return $event->fresh();
    }

    /**
     * Legt eine Wochenserie über den Controller an und liefert ihren ersten Termin.
     *
     * @return Event der bearbeitete Termin ("Anker" der Serienänderung)
     */
    private function createSeriesViaController(): Event
    {
        $firstDay = Carbon::now()->addWeek()->next(Carbon::MONDAY);
        $before = Event::max('id') ?? 0;

        $this->controller->create(
            $this->makeRequest('POST', '/events', $this->body([
                'starts_at' => $firstDay->format('Y-m-d'),
                'repeat' => '1',
                'frequency' => 'weekly',
                'recurrence_interval' => '1',
                'weekdays' => ['1'],
                'series_end_date' => $firstDay->copy()->addWeeks(5)->format('Y-m-d'),
            ])),
            $this->makeResponse()
        );

        $anchor = Event::where('id', '>', $before)->orderBy('starts_at', 'asc')->first();
        $this->assertNotNull($anchor, 'Die Serie muss angelegt worden sein.');
        $this->assertNotNull($anchor->series_id, 'Der Termin muss zu einer Serie gehören.');
        $this->assertGreaterThan(
            3,
            Event::where('series_id', $anchor->series_id)->count(),
            'Die Serie muss mehrere Termine haben, sonst prüft der Test nichts.'
        );

        return $anchor->fresh();
    }

    /**
     * Ändert die Serie ab dem übergebenen Termin. Das Datum bleibt, wie es ist -
     * eine Serienänderung lässt nur die Uhrzeit wandern.
     *
     * @param array<string, mixed> $overrides
     * @param list<string>|null $seriesFields
     */
    private function updateSeries(Event $anchor, array $overrides, ?array $seriesFields = null): void
    {
        $this->updateEvent($anchor, array_merge([
            'update_series' => '1',
            'series_fields' => $seriesFields ?? \App\Util\EventSeriesInput::FIELD_GROUPS,
        ], $overrides));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function updateEvent(Event $event, array $overrides): void
    {
        $body = $this->body(array_merge([
            'title' => $event->title,
            'starts_at' => Carbon::parse($event->starts_at)->format('Y-m-d'),
            'start_time' => Carbon::parse($event->starts_at)->format('H:i'),
            'audience' => [['all' => '1']],
            'end_time' => Carbon::parse($event->ends_at)->format('H:i'),
            'location' => (string) $event->location,
        ], $overrides));

        $this->controller->update(
            $this->makeRequest('POST', '/events/' . $event->id . '/update', $body),
            $this->makeResponse(),
            ['id' => (string) $event->id]
        );
    }

    private function queuedCount(): int
    {
        return MailQueue::where('recipient_email', $this->singer->email)->count();
    }

    private function firstQueued(): MailQueue
    {
        return MailQueue::where('recipient_email', $this->singer->email)->orderBy('id')->firstOrFail();
    }

    private function clearQueue(): void
    {
        MailQueue::where('recipient_email', $this->singer->email)->delete();
    }

    private function createUser(string $firstName, string $lastName): User
    {
        return User::create([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => 'event.notify.' . bin2hex(random_bytes(6)) . '@example.test',
            'password' => PasswordHasher::hash('irrelevant'),
            'is_active' => 1,
        ]);
    }
}
