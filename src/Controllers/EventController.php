<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\AccessDenial;
use App\Controllers\Concerns\ActorName;
use App\Controllers\Concerns\FlashMessages;
use Carbon\Carbon;
use Exception;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use App\Models\AudienceFilterCondition;
use App\Models\Comment;
use App\Models\Event;
use App\Models\EventSeries;
use App\Models\EventType;
use App\Models\Project;
use App\Models\User;
use App\Queries\ProgramQuery;
use App\Queries\ProjectQuery;
use App\Services\Audience\AudienceDescriber;
use App\Services\Audience\AudienceFormInput;
use App\Services\Audience\InvalidAudienceFilterException;
use App\Services\CalendarSubscriptionService;
use App\Services\CalendarFeedService;
use App\Policies\EventPolicy;
use App\Services\EventAudienceNotifier;
use App\Services\EventAudienceService;
use App\Services\EventScheduleFormatter;
use App\Services\EventWriteService;
use App\Services\Notifications\InAppNotificationStore;
use App\Services\ModalFormService;
use App\Services\NameFormatterService;
use App\Services\EntityCleanupService;
use App\Util\AppUrlResolver;
use App\Util\NotificationType;
use App\Util\EventSeriesInput;
use App\Util\EventTimeInput;
use App\Util\EventTimeWindow;
use App\Util\InvalidEventTimeException;
use App\Util\InputValidator;
use App\Util\SafeRedirect;
use App\Util\SessionConfig;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;

class EventController
{
    use AccessDenial;
    use ActorName;
    use FlashMessages;

    /**
     * Schlüssel, unter dem die frisch erzeugte Abo-Adresse genau einen
     * Seitenaufruf lang in der Sitzung liegt.
     */
    private const SUBSCRIPTION_FLASH_KEY = 'calendar_subscription_token';

    /**
     * Wie weit die Terminliste ohne gesetzten Haken zurückreicht. Ein gerade
     * vergangener Termin soll nicht sofort aus der Liste fallen - an ihm hängen
     * noch die Anwesenheiten.
     */
    private const RECENT_EVENT_DAYS = 14;

    /** Merkt die zuletzt gewählte Ansicht der Terminseite (Liste, Plan, Kalender) pro Gerät. */
    private const VIEW_COOKIE = 'events_view';

    private const VIEW_COOKIE_MAX_AGE = 365 * 86400;

    /**
     * Meldung für einen Anmeldeschluss nach dem Terminbeginn.
     *
     * Anlegen und Ändern formulieren sie nicht je selbst: Sie steht für
     * dieselbe Regel, und zwei Fassungen desselben Satzes laufen auseinander.
     */
    private const DEADLINE_AFTER_START_ERROR = 'Der Anmeldeschluss darf nicht nach dem Terminbeginn liegen.';
    private const DEADLINE_UNREADABLE_ERROR = 'Der Anmeldeschluss ist kein lesbares Datum.';
    private const SERIES_MULTI_DAY_ERROR = 'Serientermine liegen immer an einem einzigen Tag. '
        . 'Für mehrere Tage bitte einen Einzeltermin anlegen.';

    private Twig $view;
    private NameFormatterService $nameFormatter;
    private LoggerInterface $logger;
    private ProjectQuery $projectQuery;
    private ProgramQuery $programQuery;

    private EventWriteService $eventWriter;
    private EventAudienceService $audienceService;
    private EventAudienceNotifier $notifier;
    private EventPolicy $policy;
    private CalendarSubscriptionService $subscriptions;
    private CalendarFeedService $calendarFeed;
    private EntityCleanupService $cleanup;

    /**
     * Der Versand an die Zielgruppe läuft über den EventAudienceNotifier; den
     * NotificationService kennt dieser Controller seit dem 17.11.2026 nicht mehr
     * selbst. Die Tests bauen den Controller über
     * `Tests\Feature\BuildsControllers`, nicht mit Positionsargumenten.
     */
    public function __construct(
        Twig $view,
        NameFormatterService $nameFormatter,
        LoggerInterface $logger,
        ProjectQuery $projectQuery,
        EventWriteService $eventWriter,
        EventAudienceService $audienceService,
        CalendarSubscriptionService $subscriptions,
        CalendarFeedService $calendarFeed,
        EventAudienceNotifier $notifier,
        EventPolicy $policy,
        ?EntityCleanupService $cleanup = null,
        ?ProgramQuery $programQuery = null
    ) {
        $this->view = $view;
        $this->nameFormatter = $nameFormatter;
        $this->logger = $logger;
        $this->projectQuery = $projectQuery;
        $this->eventWriter = $eventWriter;
        $this->audienceService = $audienceService;
        $this->subscriptions = $subscriptions;
        $this->calendarFeed = $calendarFeed;
        $this->notifier = $notifier;
        $this->policy = $policy;
        $this->cleanup = $cleanup ?? new EntityCleanupService();
        $this->programQuery = $programQuery ?? new ProgramQuery();
    }

    /**
     * Ob dieser Vorgang die Zielgruppe benachrichtigen soll.
     *
     * Vorbelegt ist das Häkchen im Formular; fehlt das Feld ganz - etwa weil
     * ein älteres Formular oder ein Skript sendet -, wird benachrichtigt. Die
     * stille Variante wäre die falsche Vorgabe: Ein neuer Termin, von dem
     * niemand erfährt, ist schlimmer als eine Mail zu viel.
     *
     * @param array<string, mixed> $data
     */
    private function shouldNotifyMembers(array $data): bool
    {
        if (!array_key_exists('notify_members_present', $data)) {
            return true;
        }

        return !empty($data['notify_members']);
    }

    /**
     * Was sich an Zeit und Ort geändert hat, als Vorher/Nachher-Paare.
     *
     * Nur diese drei Angaben melden sich: Wegen einer verschobenen Uhrzeit oder
     * eines anderen Saals muss jemand anders planen, wegen einer korrigierten
     * Beschreibung nicht. Eine Mail für jede Kleinigkeit gewöhnt die Leute ab,
     * hinzusehen - und dann geht die verschobene Probe mit unter.
     *
     * @return list<array{label: string, before: string, after: string}>
     */
    private function describeScheduleChanges(
        Event $event,
        string $newStartsAt,
        string $newEndsAt,
        bool $newAllDay,
        ?string $newLocation
    ): array {
        $changes = [];

        // Bei ganztägigen Terminen zählt nur der Tag; "00:00 Uhr" meinte niemand.
        $formatMoment = static fn (?string $value, bool $allDay): string => match (true) {
            $value === null || $value === '' => '-',
            $allDay => Carbon::parse($value)->format('d.m.Y') . ' (ganztägig)',
            default => Carbon::parse($value)->format('d.m.Y H:i') . ' Uhr',
        };

        $oldAllDay = (bool) $event->is_all_day;
        $oldStartsAt = $event->starts_at ? $event->starts_at->format('Y-m-d H:i:s') : null;
        $oldEndsAt = $event->ends_at ? $event->ends_at->format('Y-m-d H:i:s') : null;
        $allDayChanged = $oldAllDay !== $newAllDay;

        if ($oldStartsAt !== $newStartsAt || $allDayChanged) {
            $changes[] = [
                'label' => 'Beginn',
                'before' => $formatMoment($oldStartsAt, $oldAllDay),
                'after' => $formatMoment($newStartsAt, $newAllDay),
            ];
        }

        if ($oldEndsAt !== $newEndsAt || $allDayChanged) {
            $changes[] = [
                'label' => 'Ende',
                'before' => $formatMoment($oldEndsAt, $oldAllDay),
                'after' => $formatMoment($newEndsAt, $newAllDay),
            ];
        }

        $locationChange = self::describeLocationChange($event->location, $newLocation);
        if ($locationChange !== null) {
            $changes[] = $locationChange;
        }

        return $changes;
    }

    /**
     * Was sich bei einer Serienänderung an Zeit und Ort ändert.
     *
     * Zwei Unterschiede zum Einzeltermin. Erstens steht hier nur die Tageszeit,
     * kein Datum: Die Serienänderung überträgt die Uhrzeit auf jeden Folgetermin,
     * jeder behält aber seinen eigenen Tag - das Datum des bearbeiteten Termins
     * wäre für die übrigen neununddreißig falsch. Zweitens zählt nur, was die
     * gewählten Feldgruppen überhaupt übertragen: Eine Uhrzeit, die
     * EventWriteService::updateSeries() ausspart, hat sich für die Zielgruppe
     * nicht geändert, und eine Mail darüber wäre eine Behauptung.
     *
     * Verglichen wird mit dem bearbeiteten Termin - er ist der, den die Person
     * vor sich hatte. Die übrigen der Serie können abweichende Zeiten tragen;
     * genau dafür gibt es die Feldgruppen.
     *
     * @param list<string> $seriesFields
     * @return list<array{label: string, before: string, after: string}>
     */
    private function describeSeriesChanges(
        Event $event,
        array $seriesFields,
        string $newStartsAt,
        string $newEndsAt,
        bool $newAllDay,
        ?string $newLocation
    ): array {
        $changes = [];

        $timeOfDay = static fn (?string $value, bool $allDay): string => match (true) {
            $value === null || $value === '' => '-',
            $allDay => 'ganztägig',
            default => $value . ' Uhr',
        };

        if (in_array('time', $seriesFields, true)) {
            $oldAllDay = (bool) $event->is_all_day;
            $moments = [
                ['Beginn', $event->starts_at?->format('H:i'), Carbon::parse($newStartsAt)->format('H:i')],
                ['Ende', $event->ends_at?->format('H:i'), Carbon::parse($newEndsAt)->format('H:i')],
            ];
            foreach ($moments as [$label, $before, $after]) {
                if ($before !== $after || $oldAllDay !== $newAllDay) {
                    $changes[] = [
                        'label' => $label,
                        'before' => $timeOfDay($before, $oldAllDay),
                        'after' => $timeOfDay($after, $newAllDay),
                    ];
                }
            }
        }

        $locationChange = in_array('location', $seriesFields, true)
            ? self::describeLocationChange($event->location, $newLocation)
            : null;
        if ($locationChange !== null) {
            $changes[] = $locationChange;
        }

        return $changes;
    }

    /**
     * Weist das Anlegen-Formular zurück: Meldung und eingegebene Werte gehen in
     * den Formularspeicher, die Terminliste öffnet das Fenster damit erneut.
     *
     * Dieselben drei Zeilen - Dienst bauen, `setError`, zurück auf `/events` -
     * standen siebenmal in create() und, mit dem Bearbeiten-Ziel, sechsmal in
     * update(). Jede Eingabeprüfung, die dazukam, schrieb sie ein weiteres Mal
     * ab; eine davon ließ den `return` weg und verließ sich darauf, dass der
     * Rumpf unten ohnehin dorthin leitet. Als Methode ist das Ziel einer
     * Abweisung eine Entscheidung an einer Stelle.
     *
     * @param array<string, mixed> $formData
     */
    private function rejectCreate(Response $response, string $message, array $formData): Response
    {
        (new ModalFormService('event_create'))->setError($message, $formData);

        return $response->withHeader('Location', '/events')->withStatus(302);
    }

    /**
     * Dasselbe für das Bearbeiten-Formular. Das Ziel ist die Bearbeiten-Seite
     * des Termins, nicht die Liste - nur dort geht das Fenster wieder auf.
     *
     * @param array<string, mixed> $formData
     */
    private function rejectUpdate(Response $response, int $eventId, string $message, array $formData): Response
    {
        (new ModalFormService('event_edit'))->setError($message, $formData);

        return $response->withHeader('Location', '/events/' . $eventId . '/edit')->withStatus(302);
    }

    /**
     * Der Anmeldeschluss aus dem Formular, oder null, wenn keiner gilt.
     *
     * Ohne freigeschaltete Anmeldung und bei leerem Feld gilt keiner - der Wert
     * wird dann verworfen, ohne etwas zu beanstanden. Ein Feld, das gar keine
     * Wirkung hat, soll die Maske nicht festhalten.
     *
     * Steht dagegen etwas da, das kein Zeitpunkt ist, wird es beanstandet statt
     * verworfen. Vorher fing der Rumpf den Lesefehler ab und setzte null: Der
     * Termin wurde gespeichert, nur eben ohne Frist, und wer den Schluss
     * eingetragen hatte, erfuhr nirgends warum er fehlt. Über die Maske ist das
     * kaum zu erreichen - das Feld ist ein `datetime-local` -, aber es ist
     * dieselbe lautlose Korrektur, die in Lauf 86 beim Kürzen des Schlusses
     * schon abgelehnt wurde (siehe deadlineIsAfterStart()). Entscheidung aus
     * Review-Lauf 105, Antwort 2A.
     *
     * Dass `Carbon::parse()` großzügig liest und den 30.02. still zum 2. März
     * macht, bleibt wie es ist: Das Feld der Maske liefert diese Form nicht,
     * und eine strenge Prüfung wie in EventTimeInput würde auch Schreibweisen
     * abweisen, die heute gespeicherte Fristen tragen.
     *
     * @throws InvalidEventTimeException wenn ein Wert dasteht, der kein Zeitpunkt ist
     */
    private static function readRegistrationDeadline(bool $registrationEnabled, string $raw): ?string
    {
        if (!$registrationEnabled || $raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw)->format('Y-m-d H:i:s');
        } catch (Exception) {
            throw new InvalidEventTimeException(self::DEADLINE_UNREADABLE_ERROR);
        }
    }

    /**
     * Beginn und Ende aus dem Formular - eintägig, mehrtägig oder ganztägig.
     *
     * @param array<string, mixed> $data
     * @throws InvalidEventTimeException
     */
    private static function readTimeWindow(array $data): EventTimeWindow
    {
        return EventTimeInput::parse(
            InputValidator::asString($data['starts_at'] ?? null),
            InputValidator::asString($data['ends_on'] ?? null),
            InputValidator::asString($data['start_time'] ?? null),
            InputValidator::asString($data['end_time'] ?? null),
            !empty($data['is_all_day'])
        );
    }

    /**
     * Liegt der eingegebene Anmeldeschluss nach dem Terminbeginn?
     *
     * `Event::isRegistrationOpen()` schließt die Anmeldung in jedem Fall mit
     * dem Terminbeginn - ein späterer Schluss gilt also nicht, wurde aber
     * gespeichert und in Terminplan und Startseite als "Anmeldung bis ..."
     * angezeigt. Wer ihn eintrug, sah damit eine Frist in der Zukunft und kam
     * trotzdem nicht mehr an die Antwortknöpfe, ohne dass irgendwo stand warum.
     *
     * Die Entscheidung aus Review-Lauf 86 lautet: Der Terminbeginn gewinnt wie
     * bisher, und die Eingabe wird abgewiesen. Der naheliegende Weg, den Schluss
     * stattdessen stillschweigend auf den Beginn zu kürzen, wurde verworfen - er
     * speichert etwas anderes als das Eingetragene, und genau diese Sorte
     * lautloser Korrektur war der Grund für die Verwirrung.
     *
     * Gleich zum Beginn bleibt erlaubt: Das ist die Vorgabe, die ein leeres Feld
     * ohnehin bedeutet ("optional, sonst Terminbeginn").
     *
     * Für eine Serie reicht dieselbe Prüfung am bearbeiteten Termin:
     * EventWriteService rechnet den Schluss in einen Vorlauf zum jeweiligen
     * Beginn um, und ein Vorlauf, der hier nicht in die Zukunft zeigt, zeigt es
     * bei keinem Termin der Serie.
     *
     * @param string|null $deadline Anmeldeschluss als `Y-m-d H:i:s`, oder null,
     *                              wenn keiner gilt - auch ohne freigeschaltete
     *                              Anmeldung ist das Feld wirkungslos.
     */
    private static function deadlineIsAfterStart(?string $deadline, Carbon $start): bool
    {
        return $deadline !== null && Carbon::parse($deadline)->greaterThan($start);
    }

    /**
     * Der Ortswechsel als Vorher/Nachher-Paar, oder null, wenn der Ort derselbe
     * geblieben ist. Einzeltermin und Serie melden ihn gleich - ein Saal hat
     * keine Tageszeit, an der sich die beiden Wege unterscheiden könnten.
     *
     * @return array{label: string, before: string, after: string}|null
     */
    private static function describeLocationChange(?string $oldLocation, ?string $newLocation): ?array
    {
        $before = trim((string) $oldLocation);
        $after = trim((string) $newLocation);

        if ($before === $after) {
            return null;
        }

        return [
            'label' => 'Ort',
            'before' => $before === '' ? 'ohne Ortsangabe' : $before,
            'after' => $after === '' ? 'ohne Ortsangabe' : $after,
        ];
    }

    /**
     * Die Zielgruppe mehrerer Termine als Mitglieder, ohne Dopplungen.
     *
     * Eigener Schritt, weil die Absage sie **vor** dem Löschen braucht: Danach
     * gibt es die Zielgruppen-Zeilen nicht mehr.
     *
     * @param list<Event> $events
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function audienceUsersFor(array $events): \Illuminate\Support\Collection
    {
        return $this->notifier->recipientsFor($events);
    }

    /**
     * Die Zeile einer Bemerkung in der Glocke - beim Anlegen und beim Ändern
     * dieselbe Form.
     */
    private function noteBellText(?string $actorName, string $content): string
    {
        return $actorName === null ? $content : $actorName . ': ' . $content;
    }

    /**
     * Wann - für die Zeile in der Glocke. Eine Serie nennt Anzahl und Beginn,
     * sonst stünde dort nur der erste von vierzig Terminen.
     *
     * @param list<Event> $events
     */
    private function describeWhen(array $events): string
    {
        return $this->notifier->describeWhen($events);
    }

    /**
     * Versand an eine bereits aufgelöste Empfängerliste - für die Absage, deren
     * Zielgruppe zum Zeitpunkt des Versands nicht mehr ermittelbar ist.
     *
     * @param \Illuminate\Support\Collection<int, User> $recipients
     * @param list<Event> $events
     * @param array<string, mixed> $extraContext
     */
    private function notifyResolvedAudience(
        Request $request,
        string $type,
        \Illuminate\Support\Collection $recipients,
        array $events,
        string $subject,
        string $template,
        string $inAppBody,
        array $extraContext = []
    ): void {
        $this->notifier->notifyResolvedAudience(
            $type,
            $recipients,
            $events,
            $subject,
            $template,
            $inAppBody,
            AppUrlResolver::resolveBaseUrl($request),
            $this->actorId(),
            $extraContext
        );
    }

    /**
     * Meldet der Zielgruppe einen oder mehrere Termine.
     *
     * Die Termine kommen als Liste, auch wenn es nur einer ist: Eine Serie
     * ergibt so **eine** Mail statt vierzig - wer ein Halbjahr Montagsproben
     * anlegt, füllt sonst jedem das Postfach.
     *
     * @param list<\App\Models\Event> $events
     * @param array<string, mixed> $extraContext
     */
    private function notifyAudience(
        Request $request,
        string $type,
        array $events,
        string $subject,
        string $template,
        string $inAppBody,
        array $extraContext = [],
        ?int $inAppCommentId = null
    ): void {
        $this->notifier->notifyAudience(
            $type,
            $events,
            $subject,
            $template,
            $inAppBody,
            AppUrlResolver::resolveBaseUrl($request),
            $this->actorId(),
            $extraContext,
            $inAppCommentId
        );
    }

    /** Die handelnde Person für Mail und Glocke, oder null ohne Anmeldung. */
    private function actorId(): ?int
    {
        return $this->policy->currentUserId() ?: null;
    }

    /**
     * Mitglieder lesen die Seite als Terminplan; die Tabelle mit Suche,
     * Sortierung und Verwaltungsaktionen gibt es nur für die, die Termine
     * verwalten - und für sie ist sie auch der Einstieg.
     */
    private function resolveViewMode(string $requested, bool $canUseTable): string
    {
        $allowed = $canUseTable ? ['list', 'plan', 'calendar'] : ['plan', 'calendar'];
        if (in_array($requested, $allowed, true)) {
            return $requested;
        }

        return $canUseTable ? 'list' : 'plan';
    }

    /**
     * Pro Gerät, nicht pro Person: Am Handy liegt der Plan nahe, am Rechner die Liste.
     * Der Server braucht den Wert schon beim Rendern - im Browser gemerkt, sprang die
     * Seite erst nach dem Laden in die richtige Ansicht.
     */
    private function viewCookieHeader(string $viewMode, Request $request): string
    {
        $header = self::VIEW_COOKIE . '=' . $viewMode
            . '; Max-Age=' . self::VIEW_COOKIE_MAX_AGE
            . '; Path=/events; HttpOnly; SameSite=Lax';

        return SessionConfig::shouldUseSecureCookie($request->getServerParams()) ? $header . '; Secure' : $header;
    }

    public function index(Request $request, Response $response): Response
    {
        $queryParams = $request->getQueryParams();
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $seesAllEvents = $this->canManageEvents();
        $accessibleProjects = $this->getAccessibleProjects($userId, $seesAllEvents);
        $accessibleProjectIds = $accessibleProjects->pluck('id')->map(static fn($id) => (int) $id)->all();

        $projectId = !empty($queryParams['project_id']) ? (int)$queryParams['project_id'] : null;
        $eventTypeId = !empty($queryParams['event_type_id']) ? (int)$queryParams['event_type_id'] : null;
        $sort = $queryParams['sort'] ?? 'starts_at';
        $direction = strtolower(InputValidator::asString($queryParams['direction'] ?? 'asc'));
        if (!in_array($direction, ['asc', 'desc'], true)) {
            $direction = 'asc';
        }
        $showOldEvents = !empty($queryParams['show_old_events']) ? (int)$queryParams['show_old_events'] : 0;
        // Eine Ansicht in der Adresse ist eine bewusste Wahl und wird für das Gerät gemerkt;
        // ohne sie öffnet die Seite die zuletzt gewählte. Ein gemerkter Wert zählt nur,
        // wenn die Person diese Ansicht überhaupt hat.
        $requestedView = InputValidator::asString($queryParams['view'] ?? null);
        $rememberedView = InputValidator::asString($request->getCookieParams()[self::VIEW_COOKIE] ?? null);
        $viewMode = $this->resolveViewMode($requestedView !== '' ? $requestedView : $rememberedView, $seesAllEvents);
        $rememberView = $requestedView === $viewMode;

        if ($projectId !== null && $projectId > 0 && !$seesAllEvents && !in_array($projectId, $accessibleProjectIds, true)) {
            return $this->denyEventAccess(
                $response,
                'Du gehörst nicht zu diesem Projekt.',
                'event.index.project_forbidden'
            );
        }

        // Allowed sort columns
        $allowedSorts = ['starts_at', 'title', 'type', 'location'];
        if (!in_array($sort, $allowedSorts, true)) {
            $sort = 'starts_at';
        }

        // Die Abfrage des Dienstes ist schon die eingeschränkte - sie grenzt
        // intern auf die sichtbaren Kennungen ein. Hier stand stattdessen ein
        // `pluck('id')` darauf, dessen Ergebnis anschließend als `whereIn` an
        // eine frische `Event::query()` ging: eine zweite Rundreise, die
        // genau die Kennungen zurückholte, mit denen die erste gebaut war.
        // Die übrigen fünf Aufrufer (Anmeldungen, Auswertungen, Startseite,
        // Kalender-Feed, Anmelde-Erinnerung) hängen ihre Filter direkt an die
        // Abfrage; diese Stelle war die einzige Ausnahme.
        $query = $seesAllEvents
            ? Event::query()
            : $this->audienceService->visibleEventsQuery($userId);

        if ($projectId) {
            $query->forProject((int) $projectId);
        }
        if ($eventTypeId) {
            $query->where('event_type_id', $eventTypeId);
        }

        // Die Liste kennt keinen Seitenumbruch: Was die Abfrage liefert, geht
        // vollständig in die Antwort. Zwei Wochen zurück im Regelfall, ein Jahr mit
        // gesetztem Haken - unbegrenzt war das Fenster vorher, und damit wuchs die
        // Seite mit jedem Chorjahr weiter, bis irgendwann jeder Aufruf alle
        // Termine seit der Erstinstallation lud. Ein Jahr deckt den Zweck des
        // Hakens ab, nämlich den Blick auf die vergangene Saison; wer weiter
        // zurückschauen will, findet die Zahlen in den Auswertungen.
        $query->whereDate(
            'starts_at',
            '>=',
            $showOldEvents ? Carbon::now()->subYear() : Carbon::now()->subDays(self::RECENT_EVENT_DAYS)
        );

        if ($sort === 'type') {
            $query->leftJoin('event_types', 'events.event_type_id', '=', 'event_types.id')
                ->orderBy('event_types.name', $direction)
                ->select('events.*');
        } else {
            $query->orderBy($sort, $direction);
        }

        $events = $query->get();

        // Manual eager loading to avoid PHP 8.4 deprecation in Eloquent
        $eventTypeIds = $events->pluck('event_type_id')->filter()->unique()->toArray();
        $seriesIds = $events->pluck('series_id')->filter()->unique()->toArray();

        $eventTypesMap = EventType::whereIn('id', $eventTypeIds)->get()->keyBy('id');
        $seriesMap = EventSeries::whereIn('id', $seriesIds)->get()->keyBy('id');

        // Die Spalte "Zielgruppe" fasst jede Zeile zusammen; vorladen, sonst fragt
        // jeder Termin seine Filter einzeln ab.
        $events->load('audienceFilters.conditions');
        $audienceDescriber = new AudienceDescriber($this->nameFormatter);

        $events->map(function ($event) use ($eventTypesMap, $seriesMap, $audienceDescriber) {
            $eventType = !is_null($event->event_type_id) ? $eventTypesMap->get($event->event_type_id) : null;
            $series = !is_null($event->series_id) ? $seriesMap->get($event->series_id) : null;

            $event->setRelation('eventType', $eventType);
            $event->setRelation('series', $series);

            // For template compatibility
            $event->setAttribute('type_name', $event->typeName());
            $event->setAttribute('type_color', $eventType ? $eventType->color : 'info');
            $event->setAttribute('is_highlighted', $eventType !== null && (bool) $eventType->is_highlighted);
            $event->setAttribute('audience_label', $audienceDescriber->summarizeSets($event->audienceConditionSets()));

            return $event;
        });

        $now = Carbon::now();
        $scheduleFormatter = new EventScheduleFormatter();
        foreach ($events as $event) {
            $event->setAttribute('weekday', $scheduleFormatter->weekday($event->starts_at));
            $event->setAttribute('relative_label', $scheduleFormatter->relativeLabel($event->starts_at, $now));
            $event->setAttribute('is_past', $event->ends_at < $now);
        }
        // Der nächste Termin richtet sich nach der Zeit, nicht nach der gewählten
        // Sortierung der Tabelle.
        $nextEvent = $events
            ->filter(static fn (Event $event): bool => !$event->getAttribute('is_past'))
            ->sortBy(static fn ($event) => $event->starts_at->getTimestamp())
            ->first();
        $eventMonths = $scheduleFormatter->groupByMonth(
            $events->sortBy(static fn ($event) => $event->starts_at->getTimestamp())->values()
        );

        $this->hydrateVisibleComments($events, $userId);

        $bootstrapColorMap = [
            'primary'   => '#0d6efd',
            'secondary' => '#6c757d',
            'success'   => '#198754',
            'danger'    => '#dc3545',
            'warning'   => '#ffc107',
            'info'      => '#0dcaf0',
            'light'     => '#f8f9fa',
            'dark'      => '#212529',
        ];
        $calendarEvents = $events->map(static function ($event) use ($bootstrapColorMap): array {
            $colorName = (string) ($event->getAttribute('type_color') ?? 'secondary');
            // Ganztägige Termine als reine Tage; FullCalendar liest das Ende
            // exklusiv, also als den Tag nach dem letzten Termintag.
            if ($event->is_all_day) {
                return [
                    'id'     => $event->id,
                    'title'  => htmlspecialchars((string) $event->title, ENT_QUOTES, 'UTF-8'),
                    'start'  => Carbon::parse($event->starts_at)->format('Y-m-d'),
                    'end'    => Carbon::parse($event->ends_at)->addDay()->format('Y-m-d'),
                    'allDay' => true,
                    'color'  => $bootstrapColorMap[$colorName] ?? '#6c757d',
                    'url'    => '/events/' . $event->id,
                ];
            }

            return [
                'id'    => $event->id,
                'title' => htmlspecialchars((string) $event->title, ENT_QUOTES, 'UTF-8'),
                'start' => $event->starts_at instanceof \DateTimeInterface
                    ? $event->starts_at->format('Y-m-d\TH:i:s')
                    : (string) $event->starts_at,
                'end'   => $event->ends_at instanceof \DateTimeInterface
                    ? $event->ends_at->format('Y-m-d\TH:i:s')
                    : (string) $event->ends_at,
                'color' => $bootstrapColorMap[$colorName] ?? '#6c757d',
                'url'   => '/events/' . $event->id,
            ];
        })->values()->all();
        $calendarEventsJson = json_encode($calendarEvents, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);

        $projects = $accessibleProjects;
        $eventTypes = EventType::orderBy('name')->get();
        ['success' => $success, 'error' => $error] = $this->takeFlash();
        $createService = new ModalFormService('event_create');
        $createState = $createService->getState();
        $createService->clear();
        // Ein neuer Termin startet mit einer Zeile "Alle Mitglieder"; nach einem
        // Fehler stehen die eingegebenen Zeilen wieder da.
        $createAudience = $this->audienceView($createState['form']['audience'] ?? null, [[]]);

        $calendarSubscription = $this->calendarSubscriptionState($request, $userId);

        if ($rememberView) {
            $response = $response->withAddedHeader('Set-Cookie', $this->viewCookieHeader($viewMode, $request));
        }

        return $this->view->render($response, 'events/index.twig', [
            'events' => $events,
            'projects' => $projects,
            'event_types' => $eventTypes,
            'filters' => [
                'project_id' => $projectId,
                'event_type_id' => $eventTypeId,
                'show_old_events' => $showOldEvents,
                'sort' => $sort,
                'direction' => $direction
            ],
            'success' => $success,
            'error' => $error,
            'create_form' => $createState,
            // Die Takte der Terminserie samt Beschriftung: Das Auswahlfeld
            // trug sie als vier ausgeschriebene Optionen, ein per Migration
            // ergänzter Takt wäre dort nicht aufgetaucht.
            'frequencies' => EventSeries::FREQUENCY_LABELS,
            'weekly_frequency' => EventSeries::FREQUENCY_WEEKLY,
            'view_mode' => $viewMode,
            'can_use_table' => $seesAllEvents,
            // Dieselbe Antwort wie 'can_use_table', unter dem Namen, den die
            // Vorlage für die Terminverwaltung braucht: Sie las dafür zuvor
            // `session.can_manage_events` und damit eine zweite Abschrift der
            // Regel, die EventPolicy::canManageEvents() schon beantwortet.
            'can_manage_events' => $seesAllEvents,
            'has_active_filter' => $projectId !== null || $eventTypeId !== null || $showOldEvents !== 0,
            'next_event' => $nextEvent,
            'event_months' => $eventMonths,
            'calendar_events' => $calendarEventsJson,
            'calendar_subscription' => $calendarSubscription,
            'audience_rows' => $createAudience['rows'],
            'audience_options' => $createAudience['options'],
        ]);
    }

    public function detail(Request $request, Response $response, array $args): Response
    {
        $event = Event::find((int) $args['id']);
        if (!$event) {
            $_SESSION['error'] = 'Termin nicht gefunden.';
            return $response->withHeader('Location', '/events')->withStatus(302);
        }

        if (!$this->canAccessEvent($event)) {
            return $this->denyEventAccess(
                $response,
                'Du gehörst nicht zur Zielgruppe dieses Termins.',
                'event.detail.forbidden',
                (int) $event->id
            );
        }

        $userId = (int) ($_SESSION['user_id'] ?? 0);
        (new InAppNotificationStore())->markEntityReadQuietly($userId, 'event', (int) $event->id, $this->logger);
        $event->setRelation('comments', $this->getVisibleEventComments($event->id, $userId));

        ['success' => $success, 'error' => $error] = $this->takeFlash();

        return $this->view->render($response, 'events/detail.twig', [
            'event' => $event,
            // Die Frage je Termin, nicht der Sitzungsschlüssel: Die Vorlage
            // schaltet daran den Bearbeiten-Knopf und das Moderieren fremder
            // Bemerkungen - beides endet in canManageEventNote() bzw. in den
            // Terminwegen auf genau dieser Prüfung.
            'can_edit_event' => $this->canEditEvent($event),
            // Der Knopf "Programm" führt zum Programm des Termins oder zum Anlegen.
            'program_id' => $this->programQuery->programIdForEvent((int) $event->id),
            'success' => $success,
            'error' => $error,
            'calendar_subscription' => $this->calendarSubscriptionState($request, $userId),
        ]);
    }

    /**
     * Erzeugt ein Kalender-Abo und verwirft ein vorhandenes.
     *
     * Die Adresse wird nur hier ausgegeben - gespeichert ist ab Migration
     * 20260825120300 nur noch ihr Hash. Sie liegt deshalb genau einen
     * Seitenaufruf lang in der Sitzung und wird von der Zielseite geleert.
     */
    public function createSubscription(Request $request, Response $response): Response
    {
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return $this->denyEventAccess(
                $response,
                'Für ein Kalender-Abo musst du angemeldet sein.',
                'event.subscription.no_session'
            );
        }

        $data = (array) $request->getParsedBody();
        $target = $this->subscriptionRedirectTarget($data['redirect_to'] ?? null);

        $rotated = $this->subscriptions->hasTokenForUser($userId);
        $token = $this->subscriptions->rotateTokenForUser($userId);

        // Der Token statt der fertigen Adresse: Aus ihm entstehen beide Links,
        // und ob der zweite gebraucht wird, entscheidet erst die Anzeige.
        $_SESSION[self::SUBSCRIPTION_FLASH_KEY] = $token;

        // Bewusst ohne Token im Kontext: Die Adresse ist das Geheimnis selbst und
        // hat in keinem Log etwas verloren.
        $this->logger->info('Calendar subscription token issued.', [
            'event' => 'calendar_subscription.token.issued',
            'user_id' => $userId,
            'replaced_existing' => $rotated,
        ]);

        $_SESSION['success'] = $rotated
            ? 'Neue Abo-Adresse erzeugt. Die bisherige ist ab sofort ungültig.'
            : 'Abo-Adresse erzeugt.';

        return $response->withHeader('Location', $target)->withStatus(302);
    }

    /**
     * Anzeigezustand des Kalender-Abos.
     *
     * `url` ist nur gesetzt, wenn die Adresse überhaupt zeigbar ist: direkt nach
     * dem Erzeugen, oder bei einem Altbestand-Abo, das noch im Klartext vorliegt.
     * Sonst steht nur fest, ob ein Abo aktiv ist. `autoshow` ist nur beim frischen
     * Erzeugen wahr - ein zeigbares Altbestand-Abo würde sonst bei jedem Aufruf der
     * Seite erneut das Fenster öffnen.
     *
     * `task_url` steht nur da, wenn die Person im Profil ein eigenes Aufgaben-Abo
     * gewählt hat. Bei `combined` liefert schon `url` die Aufgaben mit, ein
     * zweiter Link würde dann dieselben Einträge ein zweites Mal einspielen.
     *
     * @return array{exists: bool, url: string|null, task_url: string|null, autoshow: bool}|null
     */
    private function calendarSubscriptionState(Request $request, int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $freshToken = $_SESSION[self::SUBSCRIPTION_FLASH_KEY] ?? null;
        unset($_SESSION[self::SUBSCRIPTION_FLASH_KEY]);

        if (is_string($freshToken) && $freshToken !== '') {
            return $this->subscriptionStateForToken($request, $userId, $freshToken);
        }

        // Ohne frisch erzeugten Token gibt es keine Adresse zu zeigen: Gespeichert
        // ist nur der Hash. Die Oberfläche meldet das Abo als vorhanden und bietet
        // das Neuerzeugen an.
        return [
            'exists' => $this->subscriptions->hasTokenForUser($userId),
            'url' => null,
            'task_url' => null,
            'autoshow' => false,
        ];
    }

    /**
     * Der Zustand mit sichtbarer Adresse. Den gibt es nur noch direkt nach dem
     * Erzeugen - deshalb öffnet sich das Fenster hier immer von selbst.
     *
     * @return array{exists: bool, url: string|null, task_url: string|null, autoshow: bool}
     */
    private function subscriptionStateForToken(Request $request, int $userId, string $token): array
    {
        $wantsOwnTaskFeed = User::where('id', $userId)
            ->where('calendar_task_feed', User::CALENDAR_TASK_FEED_SEPARATE)
            ->exists();

        return [
            'exists' => true,
            'url' => $this->subscriptionUrl($request, $token),
            'task_url' => $wantsOwnTaskFeed ? $this->taskSubscriptionUrl($request, $token) : null,
            'autoshow' => true,
        ];
    }

    private function subscriptionUrl(Request $request, string $token): string
    {
        return AppUrlResolver::resolveBaseUrl($request) . '/events/export/' . $token . '.ics';
    }

    private function taskSubscriptionUrl(Request $request, string $token): string
    {
        return AppUrlResolver::resolveBaseUrl($request) . '/tasks/export/' . $token . '.ics';
    }

    /**
     * Rücksprungziel nach dem Erzeugen. Zugelassen sind nur Termin-Seiten dieser
     * Anwendung - SafeRedirect wehrt fremde Ziele ab, die Präfixprüfung hält den
     * Knopf auf den Seiten, die das Abo-Fenster überhaupt kennen.
     */
    private function subscriptionRedirectTarget(mixed $candidate): string
    {
        $target = SafeRedirect::sanitize(is_string($candidate) ? $candidate : null);

        if ($target === null || !str_starts_with($target, '/events')) {
            return '/events';
        }

        return $target;
    }

    public function exportCalendar(Request $request, Response $response, array $args): Response
    {
        $subscription = $this->subscriptions->findByToken((string) $args['token']);
        if (!$subscription) {
            return $response->withStatus(404);
        }

        // Archivierte Mitglieder verlieren jeden Zugang - die Anmeldung über
        // UserQuery::findByEmail() ebenso wie die Angemeldet-bleiben-Kennung.
        // Der Abo-Token darf da nicht die Ausnahme sein: Er kommt ohne Anmeldung
        // aus und lieferte sonst auf unbestimmte Zeit den ganzen Chorkalender.
        $user = User::find((int) $subscription->user_id);
        if (!$user || !(bool) $user->is_active) {
            return $response->withStatus(404);
        }

        return $this->calendarFeed
            ->eventCalendarResponse($response, $user, AppUrlResolver::resolveBaseUrl($request));
    }

    /**
     * Zeilen und Auswahllisten für das Zielgruppen-Formular. Nach einem Fehler
     * kommen die eingegebenen Zeilen ungeprüft zurück, sonst die gespeicherten.
     *
     * @param mixed $submittedRows Zeilen aus ModalFormService oder null
     * @param list<array<string, list<int>>> $storedSets
     * @return array{rows: list<array<string, mixed>>, options: array<string, mixed>}
     */
    private function audienceView(mixed $submittedRows, array $storedSets): array
    {
        $describer = new AudienceDescriber($this->nameFormatter);
        $rows = is_array($submittedRows)
            ? $this->rowsForRedisplay(AudienceFormInput::rows($submittedRows), $describer)
            : $describer->describeSets($storedSets);
        $sets = array_map(static fn (array $row): array => $row['conditions'], $rows);

        return [
            'rows' => $rows,
            'options' => $describer->options(
                AudienceDescriber::selectedIds($sets, 'project'),
                AudienceDescriber::selectedIds($sets, 'user')
            ),
        ];
    }

    /**
     * Formularzeilen nach einem Fehler wieder anzeigen, ohne sie zu prüfen.
     *
     * @param list<array{level: int, all: bool, conditions: array<string, list<string>>}> $rows
     * @return list<array<string, mixed>>
     */
    private function rowsForRedisplay(array $rows, AudienceDescriber $describer): array
    {
        return array_map(static function (array $row) use ($describer): array {
            $conditions = [];
            foreach ($row['conditions'] as $category => $ids) {
                $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
                if ($ids !== [] && in_array($category, AudienceFilterCondition::CATEGORIES, true)) {
                    $conditions[$category] = $ids;
                }
            }
            $label = $conditions === [] ? 'Neue Zielgruppe' : $describer->summarize($conditions);

            return [
                'label' => $row['all'] ? 'Alle Mitglieder' : $label,
                'conditions' => $conditions,
                'all' => $row['all'],
                'missing' => [],
            ];
        }, $rows);
    }

    public function addNote(Request $request, Response $response, array $args): Response
    {
        $event = $this->noteEvent($response, $args);
        if ($event instanceof Response) {
            return $event;
        }

        $data = (array) $request->getParsedBody();
        $content = trim(InputValidator::asString($data['content'] ?? null));
        if ($content === '') {
            $_SESSION['error'] = 'Bemerkung darf nicht leer sein.';
            return $response->withHeader('Location', '/events/' . $event->id)->withStatus(302);
        }

        $isPrivate = !empty($data['is_private']);

        $note = Comment::create([
            'entity_type' => 'event',
            'entity_id' => $event->id,
            'user_id' => (int) ($_SESSION['user_id'] ?? 0),
            'comment' => $content,
            'is_private' => $isPrivate,
        ]);

        // Eine private Bemerkung sieht nur, wer sie geschrieben hat - sie per
        // Mail an die ganze Zielgruppe zu tragen, kehrte ihren Zweck um.
        if (!$isPrivate) {
            $actorName = $this->actorName((int) ($_SESSION['user_id'] ?? 0));
            $this->notifyAudience(
                $request,
                NotificationType::EVENT_NOTE,
                [$event],
                'Bemerkung zu: ' . $event->title,
                'emails/notification_event_note.twig',
                $this->noteBellText($actorName, $content),
                [
                    'note_text' => $content,
                    'actor_name' => $actorName,
                ],
                (int) $note->id
            );
        }

        $_SESSION['success'] = 'Bemerkung hinzugefügt.';
        return $response->withHeader('Location', '/events/' . $event->id)->withStatus(302);
    }

    public function updateNote(Request $request, Response $response, array $args): Response
    {
        $event = $this->noteEvent($response, $args);
        if ($event instanceof Response) {
            return $event;
        }

        $note = $this->manageableNote($response, $event, $args);
        if ($note instanceof Response) {
            return $note;
        }

        $data = (array) $request->getParsedBody();
        $content = trim(InputValidator::asString($data['content'] ?? null));
        if ($content === '') {
            $_SESSION['error'] = 'Bemerkung darf nicht leer sein.';
            return $response->withHeader('Location', '/events/' . $event->id)->withStatus(302);
        }

        $note->update(['comment' => $content]);

        // Wer bereits eine Glocke dazu hat, liest künftig den neuen Text.
        (new InAppNotificationStore())->rewriteForComment(
            (int) $note->id,
            $this->noteBellText($this->actorName((int) $note->user_id), $content)
        );

        $_SESSION['success'] = 'Bemerkung aktualisiert.';
        return $response->withHeader('Location', '/events/' . $event->id)->withStatus(302);
    }

    public function deleteNote(Request $request, Response $response, array $args): Response
    {
        $event = $this->noteEvent($response, $args);
        if ($event instanceof Response) {
            return $event;
        }

        $note = $this->manageableNote($response, $event, $args);
        if ($note instanceof Response) {
            return $note;
        }

        $noteId = (int) $note->id;
        $note->delete();
        (new InAppNotificationStore())->deleteForComment($noteId);

        $_SESSION['success'] = 'Bemerkung gelöscht.';
        return $response->withHeader('Location', '/events/' . $event->id)->withStatus(302);
    }

    /**
     * Dieselbe Auswahl wie in den Auswertungen, deshalb liegt sie in ProjectQuery.
     *
     * Die Abfrage kam hier lange aus einem `new ProjectQuery(...)` im Rumpf - mit
     * der Begründung, ein weiterer Konstruktor-Parameter hätte den Container und
     * sechs Testdateien angefasst. Der Aufwand war einmalig, der Sonderweg blieb:
     * Jeder Aufruf baute sich seine eigene Instanz, während der Container
     * dieselbe Klasse längst fertig bereithält und jeder andere Controller sie
     * sich reichen lässt.
     *
     * @return Collection<int, Project>
     */
    private function getAccessibleProjects(int $userId, bool $seesAllEvents): Collection
    {
        return $this->projectQuery->getAccessibleProjects($userId, $seesAllEvents);
    }

    public function create(Request $request, Response $response): Response
    {
        $data = (array)$request->getParsedBody();
        $title = trim(InputValidator::asString($data['title'] ?? null));
        // Über InputValidator::asString() wie jedes andere Feld dieser Maske:
        // `starts_at[]=x` kam zuvor als Array durch, galt als ausgefüllt, löste
        // beim Zusammensetzen der Zeitangabe eine "Array to string"-Warnung aus
        // und landete als Array in $formData - von wo das Formular es wieder
        // ausgeben sollte. Jetzt ist es leer und die Pflichtfeldprüfung greift.
        $startsAtDate = InputValidator::asString($data['starts_at'] ?? null);
        $startTime = InputValidator::asString($data['start_time'] ?? null);
        $endTime = InputValidator::asString($data['end_time'] ?? null);
        $eventTypeId = !empty($data['event_type_id']) ? (int)$data['event_type_id'] : null;
        $repeat = !empty($data['repeat']);
        $registrationEnabled = !empty($data['registration_enabled']);
        $attendanceRequired = !empty($data['attendance_required']);
        $registrationDeadlineRaw = trim(InputValidator::asString($data['registration_deadline'] ?? null));

        $formData = [
            'title' => $title,
            'starts_at' => $startsAtDate,
            'ends_on' => trim(InputValidator::asString($data['ends_on'] ?? null)),
            'start_time' => $startTime,
            'end_time' => $endTime,
            'is_all_day' => !empty($data['is_all_day']),
            'event_type_id' => $eventTypeId ?? '',
            'location' => trim(InputValidator::asString($data['location'] ?? null)),
            'repeat' => $repeat,
            'recurrence_interval' => trim(InputValidator::asString($data['recurrence_interval'] ?? '1')),
            'frequency' => trim(InputValidator::asString($data['frequency'] ?? EventSeries::FREQUENCY_WEEKLY)),
            'weekdays' => array_values(array_map('intval', (array) ($data['weekdays'] ?? [1]))),
            'series_end_date' => trim(InputValidator::asString($data['series_end_date'] ?? null)),
            'registration_enabled' => $registrationEnabled,
            'registration_deadline' => $registrationDeadlineRaw,
            'attendance_required' => $attendanceRequired,
        ];

        $formData['audience'] = AudienceFormInput::rows($data['audience'] ?? []);
        try {
            $audienceSets = $this->audienceService->readRows($data);
        } catch (InvalidAudienceFilterException $exception) {
            return $this->rejectCreate($response, $exception->getMessage(), $formData);
        }

        try {
            $registrationDeadline = self::readRegistrationDeadline($registrationEnabled, $registrationDeadlineRaw);
        } catch (InvalidEventTimeException $exception) {
            return $this->rejectCreate($response, $exception->getMessage(), $formData);
        }

        try {
            $window = self::readTimeWindow($data);
        } catch (InvalidEventTimeException $exception) {
            return $this->rejectCreate($response, $exception->getMessage(), $formData);
        }
        if ($repeat && $window->isMultiDay()) {
            return $this->rejectCreate($response, self::SERIES_MULTI_DAY_ERROR, $formData);
        }
        if (self::deadlineIsAfterStart($registrationDeadline, Carbon::instance($window->start))) {
            return $this->rejectCreate($response, self::DEADLINE_AFTER_START_ERROR, $formData);
        }
        $startsAt = $window->startsAt();
        $endsAt   = $window->endsAt();

        // Takt und Intervall auch serverseitig prüfen: Das Formular bietet nur die
        // vier Takte und `min="1"` an, ein manipulierter Beitrag käme sonst aber bis
        // in die Erzeugungsschleife - mit unbekanntem Takt endlos, mit Intervall 0
        // oder weniger mit 501 Terminen auf demselben Tag.
        $frequency = EventSeries::FREQUENCY_WEEKLY;
        $interval = 1;
        $weekdays = [];
        if ($repeat) {
            $frequency = EventSeriesInput::frequency($data['frequency'] ?? null);
            $interval = EventSeriesInput::interval($data['recurrence_interval'] ?? null);

            // Wie bei den Zielgruppen-Quellen: Bleibt von angegebenen Wochentagen
            // nichts Gültiges übrig, wäre die Serie stillschweigend eine tägliche -
            // dann lieber gar nicht anlegen.
            $rawWeekdays = is_array($data['weekdays'] ?? null) ? $data['weekdays'] : [];
            $weekdays = EventSeriesInput::weekdays($rawWeekdays);
            $weekdaysDropped = $rawWeekdays !== [] && $weekdays === [];

            if ($frequency === null || $interval === null || $weekdaysDropped) {
                return $this->rejectCreate(
                    $response,
                    'Ungültige Wiederholung. Bitte Takt und Intervall prüfen.',
                    $formData
                );
            }

            // Wochentage gehören zum Wochentakt. Bei täglich, monatlich und jährlich
            // wertet sie niemand aus; gespeichert würden sie eine Regel behaupten,
            // die die Serie nicht befolgt.
            if ($frequency !== EventSeries::FREQUENCY_WEEKLY) {
                $weekdays = [];
            }

            // Das Enddatum wurde bisher erst unten im try-Block geprüft und der
            // Hinweis als Exception geworfen, damit ihn derselbe catch anzeigt wie
            // einen Datenbankfehler. Das war der Grund, warum dort überhaupt ein
            // Ausnahmetext auf den Bildschirm musste. Als das, was es ist - eine
            // Eingabeprüfung - steht es hier bei den übrigen und der catch darf
            // schweigen.
            $seriesEnd = EventSeriesInput::endDate($data['series_end_date'] ?? null);
            if ($seriesEnd === null) {
                return $this->rejectCreate(
                    $response,
                    'Enddatum der Serie fehlt oder ist kein lesbares Datum.',
                    $formData
                );
            }
        }

        try {
            $eventType = null;
            if ($eventTypeId) {
                $eventType = EventType::find($eventTypeId);
            }
            // Leerer Titel übernimmt den Namen der Terminart; ohne gewählte
            // Terminart bleibt "Probe" der Vorgabetitel. Als Titel ist das eine
            // Vorgabe, die jemand ändern kann - in `events.type` war derselbe
            // Wert eine Behauptung über die Terminart, die niemand gewählt hatte.
            if (empty($title)) {
                $title = $eventType ? $eventType->name : 'Probe';
            }

            if (!$repeat) {
                // Single event
                $event = $this->eventWriter->createSingle([
                    'title' => $title,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'is_all_day' => $window->allDay,
                    'event_type_id' => $eventTypeId,
                    'location' => trim(InputValidator::asString($data['location'] ?? null)),
                    'registration_enabled' => $registrationEnabled,
                    'registration_deadline' => $registrationDeadline,
                    'attendance_required' => $attendanceRequired,
                ], $audienceSets);

                if ($this->shouldNotifyMembers($data)) {
                    $this->notifyAudience(
                        $request,
                        NotificationType::EVENT_CREATED,
                        [$event],
                        'Neuer Termin: ' . $title,
                        'emails/notification_event_created.twig',
                        $this->describeWhen([$event]),
                        ['series_title' => $title]
                    );
                }

                $_SESSION['success'] = 'Event erfolgreich angelegt.';
            } else {
                // Series - $frequency, $interval, $weekdays (1 = Mo bis 7 = So) und
                // $seriesEnd sind oben bereits geprüft.
                $createdEvents = $this->eventWriter->createSeries(
                    [
                        'title' => $title,
                        'event_type_id' => $eventTypeId,
                        'location' => trim(InputValidator::asString($data['location'] ?? null)),
                        'registration_enabled' => $registrationEnabled,
                        'attendance_required' => $attendanceRequired,
                        'is_all_day' => $window->allDay,
                    ],
                    $window->start->format('Y-m-d'),
                    $window->start->format('H:i:s'),
                    $window->end->format('H:i:s'),
                    $registrationDeadline,
                    [
                        'frequency' => $frequency,
                        'interval' => $interval,
                        'weekdays' => $weekdays,
                        'end' => $seriesEnd,
                    ],
                    $audienceSets
                );
                $count = count($createdEvents);

                if ($this->shouldNotifyMembers($data)) {
                    $this->notifyAudience(
                        $request,
                        NotificationType::EVENT_CREATED,
                        $createdEvents,
                        'Neue Termine: ' . $title,
                        'emails/notification_event_created.twig',
                        $this->describeWhen($createdEvents),
                        ['series_title' => $title]
                    );
                }

                $_SESSION['success'] = "Serie erfolgreich angelegt ($count Termine).";
            }
        } catch (Exception $e) {
            $this->logger->error('Creating an event failed.', [
                'event' => 'event.create.failed',
                'exception' => $e,
            ]);
            return $this->rejectCreate(
                $response,
                'Der Termin konnte nicht angelegt werden. Bitte erneut versuchen.',
                $formData
            );
        }

        return $response->withHeader('Location', '/events')->withStatus(302);
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $id = (int)$args['id'];
        $event = Event::find($id);
        if (!$event) {
            return $response->withHeader('Location', '/events')->withStatus(302);
        }

        if (!$this->canEditEvent($event)) {
            return $this->denyEventAccess(
                $response,
                'Du darfst diesen Termin nicht bearbeiten.',
                'event.edit.forbidden',
                (int) $event->id
            );
        }

        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $seesAllEvents = $this->canManageEvents();
        $projects = $this->getAccessibleProjects($userId, $seesAllEvents);
        $eventTypes = EventType::orderBy('name')->get();

        // Get error and form data from ModalFormService
        $editService = new ModalFormService('event_edit');
        $state = $editService->getState();
        $error = $state['open_modal'] ? ($_SESSION['error'] ?? null) : null;
        unset($_SESSION['error']);
        $editForm = $state['form'] ?? [];
        $editService->clear();
        $audience = $this->audienceView($editForm['audience'] ?? null, $event->audienceConditionSets());

        // If no form data from service, build from event
        if (empty($editForm)) {
            $editForm = [
                'title' => (string) $event->title,
                'starts_at' => Carbon::parse($event->starts_at)->format('Y-m-d'),
                'ends_on' => Carbon::parse($event->ends_at)->format('Y-m-d'),
                // Ein Blocker hat keine Uhrzeit; 00:00 und 23:59 stünden sonst
                // vorbelegt im Feld, sobald jemand "ganztägig" abwählt.
                'start_time' => $event->is_all_day ? '' : Carbon::parse($event->starts_at)->format('H:i'),
                'end_time' => $event->is_all_day ? '' : Carbon::parse($event->ends_at)->format('H:i'),
                'is_all_day' => (bool) $event->is_all_day,
                'event_type_id' => $event->event_type_id !== null ? (string) $event->event_type_id : '',
                'location' => (string) ($event->location ?? ''),
                'update_series' => false,
                'registration_enabled' => (bool) $event->registration_enabled,
                'registration_deadline' => $event->registration_deadline
                    ? Carbon::parse($event->registration_deadline)->format('Y-m-d\TH:i')
                    : '',
                'attendance_required' => (bool) $event->attendance_required,
            ];
        }

        return $this->view->render($response, 'events/edit.twig', [
            'event' => $event,
            'projects' => $projects,
            'event_types' => $eventTypes,
            'audience_rows' => $audience['rows'],
            'audience_options' => $audience['options'],
            'error' => $error,
            'edit_form' => $editForm,
            'series_field_groups' => EventSeriesInput::fieldGroupOptions(),
        ]);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (int)$args['id'];
        $event = Event::find($id);
        if (!$event) {
            $_SESSION['error'] = 'Event nicht gefunden.';
            return $response->withHeader('Location', '/events')->withStatus(302);
        }

        if (!$this->canEditEvent($event)) {
            return $this->denyEventAccess(
                $response,
                'Du darfst diesen Termin nicht bearbeiten.',
                'event.update.forbidden',
                (int) $event->id
            );
        }

        $data = (array)$request->getParsedBody();
        $title = trim(InputValidator::asString($data['title'] ?? null));
        $startsAtDate = InputValidator::asString($data['starts_at'] ?? null);
        $startTime = InputValidator::asString($data['start_time'] ?? null);
        $endTime = InputValidator::asString($data['end_time'] ?? null);
        $eventTypeId = !empty($data['event_type_id']) ? (int)$data['event_type_id'] : null;
        $updateSeries = !empty($data['update_series']);
        $seriesFields = EventSeriesInput::fieldGroups($data['series_fields'] ?? null);
        $registrationEnabled = !empty($data['registration_enabled']);
        $attendanceRequired = !empty($data['attendance_required']);
        $registrationDeadlineRaw = trim(InputValidator::asString($data['registration_deadline'] ?? null));

        $formData = [
            'title' => $title,
            'starts_at' => $startsAtDate,
            'ends_on' => trim(InputValidator::asString($data['ends_on'] ?? null)),
            'start_time' => $startTime,
            'end_time' => $endTime,
            'is_all_day' => !empty($data['is_all_day']),
            'event_type_id' => $eventTypeId ?? '',
            'location' => trim(InputValidator::asString($data['location'] ?? null)),
            'update_series' => $updateSeries,
            'series_fields' => $seriesFields,
            // Der Haken ist beim Bearbeiten nicht vorbelegt; nach einem
            // Eingabefehler soll er so stehen, wie ihn die Person gesetzt hatte.
            'notify_members' => !empty($data['notify_members']),
            'registration_enabled' => $registrationEnabled,
            'registration_deadline' => $registrationDeadlineRaw,
            'attendance_required' => $attendanceRequired,
        ];

        $formData['audience'] = AudienceFormInput::rows($data['audience'] ?? []);
        try {
            $audienceSets = $this->audienceService->readRows($data);
        } catch (InvalidAudienceFilterException $exception) {
            return $this->rejectUpdate($response, $id, $exception->getMessage(), $formData);
        }

        try {
            $registrationDeadline = self::readRegistrationDeadline($registrationEnabled, $registrationDeadlineRaw);
        } catch (InvalidEventTimeException $exception) {
            return $this->rejectUpdate($response, $id, $exception->getMessage(), $formData);
        }

        try {
            $window = self::readTimeWindow($data);
        } catch (InvalidEventTimeException $exception) {
            return $this->rejectUpdate($response, $id, $exception->getMessage(), $formData);
        }
        if ($updateSeries && $event->series_id && $window->isMultiDay()) {
            return $this->rejectUpdate($response, $id, self::SERIES_MULTI_DAY_ERROR, $formData);
        }
        if (self::deadlineIsAfterStart($registrationDeadline, Carbon::instance($window->start))) {
            return $this->rejectUpdate($response, $id, self::DEADLINE_AFTER_START_ERROR, $formData);
        }
        $startsAt = $window->startsAt();
        $endsAt   = $window->endsAt();

        try {
            $eventType = null;
            if ($eventTypeId) {
                $eventType = EventType::find($eventTypeId);
            }
            // Leerer Titel übernimmt den Namen der Terminart. Ohne gewählte
            // Terminart bleibt der bisherige Titel stehen - früher stand hier
            // `$event->type`, und das war mit `events.type` derselbe Name.
            if (empty($title)) {
                $title = $eventType ? $eventType->name : $event->title;
            }

            $updateData = [
                'title' => $title,
                'event_type_id' => $eventTypeId,
                'location' => trim(InputValidator::asString($data['location'] ?? null)),
                'registration_enabled' => $registrationEnabled,
                'attendance_required' => $attendanceRequired,
                'is_all_day' => $window->allDay,
            ];

            if ($updateSeries && $event->series_id) {
                if (Carbon::parse($event->starts_at)->format('Y-m-d') !== Carbon::parse($startsAt)->format('Y-m-d')) {
                    return $this->rejectUpdate(
                        $response,
                        $id,
                        'Bei einer Serienänderung kann nur die Uhrzeit geändert werden, nicht das Datum.',
                        $formData
                    );
                }

                $eventsToUpdate = Event::where('series_id', $event->series_id)
                    ->where('starts_at', '>=', $event->starts_at)
                    ->get();

                $hasUnauthorizedSeriesEvent = $eventsToUpdate->contains(function ($seriesEvent) {
                    return !$this->canEditEvent($seriesEvent);
                });

                if ($hasUnauthorizedSeriesEvent) {
                    return $this->denyEventAccess(
                        $response,
                        'Die Serie enthält Termine, die du nicht bearbeiten darfst. '
                        . 'Es wurde nichts geändert.',
                        'event.update.series_forbidden',
                        (int) $event->id
                    );
                }

                // Der Vergleich braucht die alten Werte, also vor dem Speichern -
                // wie beim Einzeltermin.
                $changes = $this->describeSeriesChanges(
                    $event,
                    $seriesFields,
                    $startsAt,
                    $endsAt,
                    $window->allDay,
                    $updateData['location']
                );

                $this->eventWriter->updateSeries(
                    $eventsToUpdate,
                    $seriesFields,
                    $updateData,
                    $startsAt,
                    $endsAt,
                    $registrationDeadline,
                    $audienceSets
                );

                if ($changes !== [] && $this->shouldNotifyMembers($data)) {
                    // Eine Mail für die ganze Serie, nicht eine je Termin - dieselbe
                    // Regel wie beim Anlegen. Die Zielgruppen-Zeilen werden nachgeladen,
                    // weil der Schreibweg sie gerade neu gesetzt haben kann; ohne das
                    // ginge die Mail an die Zielgruppe von vorher und fragte sie
                    // außerdem je Termin einzeln ab.
                    $eventsToUpdate->load('audienceFilters.conditions');
                    $updatedEvents = $eventsToUpdate->values()->all();

                    // Der Titel, der nachher wirklich dasteht: Ohne die Feldgruppe
                    // "Titel" überträgt updateSeries() ihn nicht, die Termine behalten
                    // also ihren alten Namen. Der Betreff nahm trotzdem den aus dem
                    // Formular und kündigte damit eine Umbenennung an, die nicht
                    // stattgefunden hat - dieselbe Regel, die describeSeriesChanges()
                    // für Uhrzeit und Ort schon befolgt.
                    $seriesTitle = in_array('title', $seriesFields, true)
                        ? $title
                        : (string) $event->title;

                    $this->notifyAudience(
                        $request,
                        NotificationType::EVENT_CHANGED,
                        $updatedEvents,
                        'Termine geändert: ' . $seriesTitle,
                        'emails/notification_event_changed.twig',
                        $this->describeWhen($updatedEvents) . ' · ' . implode(' · ', array_map(
                            static fn (array $change): string => $change['label'] . ': ' . $change['after'],
                            $changes
                        )),
                        ['changes' => $changes, 'series_title' => $seriesTitle]
                    );
                }

                $_SESSION['success'] = 'Event-Serie (' . count($eventsToUpdate) . ' Termine) erfolgreich aktualisiert.';
            } else {
                $updateData['starts_at'] = $startsAt;
                $updateData['ends_at'] = $endsAt;
                $updateData['registration_deadline'] = $registrationDeadline;

                // Der Vergleich braucht die alten Werte, also vor dem Speichern.
                $changes = $this->describeScheduleChanges(
                    $event,
                    $startsAt,
                    $endsAt,
                    $window->allDay,
                    $updateData['location']
                );

                $this->eventWriter->updateSingle($event, $updateData, $audienceSets);

                if ($changes !== [] && $this->shouldNotifyMembers($data)) {
                    $this->notifyAudience(
                        $request,
                        NotificationType::EVENT_CHANGED,
                        [$event->refresh()],
                        'Termin geändert: ' . $event->title,
                        'emails/notification_event_changed.twig',
                        implode(' · ', array_map(
                            static fn (array $change): string => $change['label'] . ': ' . $change['after'],
                            $changes
                        )),
                        ['changes' => $changes]
                    );
                }

                $_SESSION['success'] = 'Event erfolgreich aktualisiert.';
            }
        } catch (Exception $e) {
            $this->logger->error('Updating an event failed.', [
                'event' => 'event.update.failed',
                'event_id' => (int) $id,
                'exception' => $e,
            ]);
            return $this->rejectUpdate(
                $response,
                $id,
                'Der Termin konnte nicht gespeichert werden. Bitte erneut versuchen.',
                $formData
            );
        }

        return $response->withHeader('Location', '/events')->withStatus(302);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $event = Event::find($id);
        if ($event && $this->canEditEvent($event)) {
            // Empfänger und Eckdaten stehen fest, bevor gelöscht wird: Die
            // Zielgruppen-Zeilen hängen am Termin und gehen mit ihm (CASCADE) -
            // danach wüsste niemand mehr, wer die Absage bekommen müsste.
            $cancelled = $event->replicate();
            $cancelled->id = $event->id;
            $recipients = $this->audienceUsersFor([$event]);

            // Die Notizen am Termin hängen über entity_type/entity_id und
            // tragen keinen Fremdschlüssel - die Kaskade nimmt sie nicht mit.
            $this->cleanup->purgeForEntity('event', (int) $event->id);
            $event->delete();

            $this->notifyResolvedAudience(
                $request,
                NotificationType::EVENT_CANCELLED,
                $recipients,
                [$cancelled],
                'Abgesagt: ' . $cancelled->title,
                'emails/notification_event_cancelled.twig',
                $this->describeWhen([$cancelled])
            );

            $_SESSION['success'] = 'Termin gelöscht.';
        } elseif ($event) {
            return $this->denyEventAccess(
                $response,
                'Du darfst diesen Termin nicht löschen.',
                'event.delete.forbidden',
                (int) $event->id
            );
        }
        return $response->withHeader('Location', '/events')->withStatus(302);
    }

    /**
     * Die Begründung steht an EventPolicy; hier bleibt nur der kurze Weg dorthin,
     * damit die zwei Dutzend Aufrufstellen unverändert lesen.
     */
    private function canAccessEvent(Event $event): bool
    {
        return $this->policy->canAccessEvent($event);
    }

    /**
     * @param EloquentCollection<int, Event> $events
     */
    private function hydrateVisibleComments(EloquentCollection $events, int $userId): void
    {
        $eventIds = $events->pluck('id')->map(static fn($id) => (int) $id)->all();
        if ($eventIds === []) {
            return;
        }

        $comments = Comment::with('user')
            ->where('entity_type', 'event')
            ->whereIn('entity_id', $eventIds)
            ->visibleTo($userId)
            ->orderBy('created_at', 'desc')
            ->get()
            ->groupBy('entity_id');

        foreach ($events as $event) {
            $event->setRelation('comments', $comments->get($event->id) ?? collect());
        }
    }

    /** @return Collection<int, Comment> */
    private function getVisibleEventComments(int $eventId, int $userId): Collection
    {
        return Comment::with('user')
            ->where('entity_type', 'event')
            ->where('entity_id', $eventId)
            ->visibleTo($userId)
            ->orderBy('created_at', 'desc')
            ->get()
            ->values();
    }

    private function findEventNote(int $eventId, int $noteId): ?Comment
    {
        return Comment::query()
            ->where('id', $noteId)
            ->where('entity_type', 'event')
            ->where('entity_id', $eventId)
            ->first();
    }

    /**
     * Der Termin einer Bemerkungs-Route - oder die fertige Abweisung.
     *
     * Die drei Wege addNote(), updateNote() und deleteNote() trugen diesen
     * Vorspann Wort für Wort dreimal, updateNote() und deleteNote() zusätzlich
     * den von manageableNote() (Antwort 2A aus Review-Lauf 112). Die
     * Rückgabe als Vereinigungstyp statt eines zweiten Rückgabewerts hält die
     * Aufrufstelle bei zwei Zeilen und folgt GrantProjectController::masterData()
     * - entweder das Ergebnis oder das, was stattdessen hinausgeht.
     *
     * @param array<string, mixed> $args
     */
    private function noteEvent(Response $response, array $args): Event|Response
    {
        $event = Event::find((int) $args['id']);
        if (!$event) {
            $_SESSION['error'] = 'Termin nicht gefunden.';

            return $response->withHeader('Location', '/events')->withStatus(302);
        }

        if (!$this->canAccessEvent($event)) {
            return $this->denyEventAccess(
                $response,
                'Du gehörst nicht zur Zielgruppe dieses Termins.',
                'event.note.event_forbidden',
                (int) $event->id
            );
        }

        return $event;
    }

    /**
     * Die Bemerkung dieses Termins, wenn die Sitzung sie anfassen darf - sonst
     * die fertige Abweisung. Eine Bemerkung, die es nicht gibt oder die zu einem
     * anderen Termin gehört, führt auf dieselbe Meldung (findEventNote() grenzt
     * auf `entity_id` ein).
     *
     * @param array<string, mixed> $args
     */
    private function manageableNote(Response $response, Event $event, array $args): Comment|Response
    {
        $note = $this->findEventNote((int) $event->id, (int) $args['note_id']);
        if (!$note) {
            $_SESSION['error'] = 'Bemerkung nicht gefunden.';

            return $response->withHeader('Location', '/events/' . $event->id)->withStatus(302);
        }

        if (!$this->canManageEventNote($note, $event)) {
            return $this->denyEventAccess(
                $response,
                'Diese Bemerkung darfst du nicht bearbeiten.',
                'event.note.note_forbidden',
                (int) $event->id
            );
        }

        return $note;
    }

    /**
     * Die eigene Bemerkung gehört ihrem Verfasser - öffentlich wie privat.
     *
     * Zuvor galt das nur für die private: Eine öffentliche war nach dem
     * Absenden allein der Terminverwaltung überlassen, und wer sich vertippte,
     * konnte seine eigene Zeile nur noch von jemand anderem richten lassen.
     * Die Reihenfolge der drei Prüfungen trägt die ganze Regel: Das eigene
     * Verfasserrecht steht vor allem anderen, danach verschließt `is_private`
     * eine fremde Bemerkung auch der Verwaltung, und erst dann entscheidet bei
     * einer fremden öffentlichen das Recht zur Terminverwaltung.
     */
    private function canManageEventNote(Comment $note, Event $event): bool
    {
        if ($note->entity_type !== 'event') {
            return false;
        }

        if ((int) $note->user_id === (int) ($_SESSION['user_id'] ?? 0)) {
            return true;
        }

        if ((bool) $note->is_private) {
            return false;
        }

        return $this->canEditEvent($event);
    }

    /**
     * Der Weg für alles, was einen Termin ändert - bearbeiten, speichern,
     * löschen - und für das Moderieren einer fremden Bemerkung
     * (canManageEventNote()).
     *
     * Die drei Terminwege prüften bis Antwort 3A aus Review-Lauf 101 nur
     * canAccessEvent(), also die Sichtbarkeit; das Recht can_manage_events kam
     * allein aus der Route (RoleMiddleware mit requiresEventManagement).
     * Dieselbe Regel lag damit auf zwei Schultern, und canEditEvent() - gebaut
     * genau dafür, beides zu verknüpfen - wurde auf keinem der drei benutzt. Am
     * Verhalten ändert der Wechsel nichts, solange die Route davor steht: Wer
     * das Recht hält, sieht laut canAccessEvent() jeden Termin. Er hält aber
     * auch dann, wenn die Routen einmal anders gruppiert werden.
     */
    private function canEditEvent(Event $event): bool
    {
        return $this->policy->canEditEvent($event);
    }

    private function canManageEvents(): bool
    {
        return $this->policy->canManageEvents();
    }

    /** Abweisung mit sichtbarer Begründung; die Form steht im Concern AccessDenial. */
    private function denyEventAccess(
        Response $response,
        string $message,
        string $reason,
        ?int $eventId = null
    ): Response {
        return $this->denyAccess($response, $message, ['reason' => $reason, 'event_id' => $eventId]);
    }
}
