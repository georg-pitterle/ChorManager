<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Event;
use App\Models\Task;
use App\Models\User;
use App\Services\Audience\AudienceDescriber;
use App\Util\DownloadFileName;
use App\Util\MailBranding;
use App\Util\Timezone;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * Baut die abonnierbaren Kalender.
 *
 * Der Aufbau stand vorher im EventController. Seit Aufgaben mit im Kalender
 * landen können, hätte der Controller etwas über Aufgaben wissen müssen - und
 * der zweite Feed hätte den halben Controller ein zweites Mal gebraucht.
 */
class CalendarFeedService
{
    /**
     * Aufgaben, die als erledigt gelten - die gehören in keinen Kalender mehr.
     */
    private const COMPLETED_STATUS = Task::STATUS_DONE;

    /**
     * VTODO kennt nur 1 (hoch) bis 9 (niedrig); dazwischen liegt die Skala
     * dieser Anwendung mit drei Stufen.
     */
    private const TODO_PRIORITIES = [
        Task::PRIORITY_HIGH => 1,
        Task::PRIORITY_MEDIUM => 5,
        Task::PRIORITY_LOW => 9,
    ];

    /**
     * RFC 5545 begrenzt eine Inhaltszeile auf 75 Oktette (ohne den Umbruch).
     * Was darüber hinausgeht, wird gefaltet.
     */
    private const MAX_LINE_OCTETS = 75;

    /**
     * Wie weit das Termin-Abo zurückreicht. Zwei Jahre, siehe visibleEvents().
     */
    public const PAST_WINDOW_MONTHS = 24;

    private EventAudienceService $audienceService;

    /**
     * Beschriftet die Zielgruppen; schlägt Namen je Feed nur einmal nach. Eine
     * Serie teilt sich ihre Zielgruppe, ohne den Zwischenspeicher fragte jeder
     * Termin dieselben Projekte, Rollen und Stimmgruppen erneut ab.
     */
    private AudienceDescriber $describer;

    public function __construct(
        NameFormatterService $nameFormatter,
        ?EventAudienceService $audienceService = null
    ) {
        $this->audienceService = $audienceService ?? new EventAudienceService();
        $this->describer = new AudienceDescriber($nameFormatter);
    }

    /**
     * Der bestehende Termin-Feed. Bei der Einstellung `combined` hängen die
     * Aufgaben mit drin - so bleibt es bei einem Abo, das man einmal einrichtet.
     */
    public function buildEventCalendar(User $user, string $baseUrl): string
    {
        $timezone = Timezone::resolveAppTimezone();
        $includesTasks = (string) $user->calendar_task_feed === User::CALENDAR_TASK_FEED_COMBINED;

        $lines = [];
        foreach ($this->visibleEvents((int) $user->id) as $event) {
            $lines = array_merge($lines, $this->buildIcsEventLines($event, $baseUrl, $timezone));
        }

        if ($includesTasks) {
            foreach ($this->openTasksFor($user) as $task) {
                $lines = array_merge($lines, $this->buildIcsTaskLines($task, $user, $baseUrl));
            }
        }

        return $this->wrapCalendar($lines, $this->eventCalendarTitle($user), $timezone);
    }

    public function eventCalendarResponse(Response $response, User $user, string $baseUrl): Response
    {
        return $this->respond(
            $response,
            $this->buildEventCalendar($user, $baseUrl),
            $this->eventCalendarTitle($user)
        );
    }

    public function taskCalendarResponse(Response $response, User $user, string $baseUrl): Response
    {
        return $this->respond($response, $this->buildTaskCalendar($user, $baseUrl), $this->taskCalendarTitle());
    }

    /**
     * Der Kalendername steht auch im Dateinamen: Outlook und Thunderbird
     * schlagen ihn beim Abonnieren als Namen vor. Er stammt aus den
     * App-Einstellungen und geht deshalb durch dieselbe Bereinigung wie jeder
     * andere Dateiname aus Daten.
     */
    private function respond(Response $response, string $calendar, string $title): Response
    {
        $fileName = DownloadFileName::sanitize($title) . '.ics';

        $response->getBody()->write($calendar);

        return $response
            ->withHeader('Content-Type', 'text/calendar; charset=utf-8')
            ->withHeader(
                'Content-Disposition',
                'inline; filename="' . $fileName . '"; filename*=UTF-8\'\'' . rawurlencode($fileName)
            );
    }

    /**
     * Name des Termin-Kalenders. Er beginnt mit dem Namen aus den
     * App-Einstellungen: Wer mehrere Chöre mit dieser Anwendung abonniert hat,
     * hält die Kalender nur daran auseinander.
     */
    private function eventCalendarTitle(User $user): string
    {
        $includesTasks = (string) $user->calendar_task_feed === User::CALENDAR_TASK_FEED_COMBINED;

        return $this->appName() . ($includesTasks ? ' Termine und Aufgaben' : ' Termine');
    }

    private function taskCalendarTitle(): string
    {
        return $this->appName() . ' Aufgaben';
    }

    /**
     * Der eigene Aufgaben-Feed, nur bei der Einstellung `separate` gefüllt.
     *
     * Bei jeder anderen Einstellung kommt ein leerer Kalender zurück statt eines
     * Fehlers: Wer von `separate` auf `combined` wechselt, hat den Link meist
     * noch im Kalenderprogramm stehen. Dort leert sich das Abo dann still,
     * während ein 404 dauerhaft eine Fehlermeldung stehen ließe.
     */
    public function buildTaskCalendar(User $user, string $baseUrl): string
    {
        $lines = [];

        if ((string) $user->calendar_task_feed === User::CALENDAR_TASK_FEED_SEPARATE) {
            foreach ($this->openTasksFor($user) as $task) {
                $lines = array_merge($lines, $this->buildIcsTaskLines($task, $user, $baseUrl));
            }
        }

        return $this->wrapCalendar($lines, $this->taskCalendarTitle(), Timezone::resolveAppTimezone());
    }

    /**
     * @return Collection<int, Event>
     */
    private function visibleEvents(int $userId): Collection
    {
        // Rückschau ja, aber nicht grenzenlos: Ein Kalenderprogramm lebt davon,
        // dass man zurückblättern kann - vorher endete der Feed am heutigen
        // Tag, davor stand im Kalender nichts. Ganz ohne Schranke trägt das Abo
        // nach Jahren jeden Termin seit dem ersten Tag, und zwar bei jedem
        // Abruf: Die Datei wird mehrmals pro Stunde geholt, je Mitglied.
        // PAST_WINDOW_MONTHS deckt jedes Zurückblättern ab, das jemand
        // tatsächlich macht, und hält die Datei dauerhaft gleich groß
        // (Antwort 2A aus Review-Lauf 78).
        //
        // Nach vorn bleibt es offen: Ein Jubiläum in fünf Jahren gehört in den
        // Kalender, und anders als die Vergangenheit wächst die Zukunft nicht
        // von selbst.
        return $this->audienceService
            ->visibleEventsQuery($userId)
            ->where('starts_at', '>=', Carbon::now()->subMonths(self::PAST_WINDOW_MONTHS)->startOfDay())
            // Die Zielgruppe steht in der Beschreibung jedes Termins. Ohne das
            // Vorabladen stellt sie je Termin eine eigene Abfrage.
            ->with('audienceFilters.conditions')
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * Die offenen Aufgaben der Person mit Enddatum.
     *
     * Ohne Enddatum lässt sich nichts einplanen - solche Aufgaben hätten im
     * Kalender keinen Platz, an den sie gehören, und blieben deshalb außen vor.
     *
     * @return Collection<int, Task>
     */
    private function openTasksFor(User $user): Collection
    {
        return Task::query()
            ->whereHas('assignees', static function ($query) use ($user): void {
                $query->where('users.id', $user->id);
            })
            ->whereNotNull('end_date')
            ->where('status', '!=', self::COMPLETED_STATUS)
            ->with('project')
            ->orderBy('end_date')
            ->get();
    }

    /**
     * @param list<string> $lines
     */
    private function wrapCalendar(array $lines, string $calendarTitle, string $timezone): string
    {
        $title = $this->escapeIcsText($calendarTitle);

        $header = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Chor-Manager//Calendar Subscription//DE',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            // X-WR-CALNAME lesen Apple und Google, NAME (RFC 7986) die Programme,
            // die sich an die Norm halten.
            'X-WR-CALNAME:' . $title,
            'NAME:' . $title,
            'X-WR-TIMEZONE:' . $timezone,
        ];

        $all = array_merge($header, $lines, ['END:VCALENDAR']);

        return implode("\r\n", array_map([$this, 'foldLine'], $all)) . "\r\n";
    }

    private function appName(): string
    {
        $name = trim((string) AppSetting::text(AppSetting::KEY_APP_NAME, ''));

        return $name !== '' ? $name : MailBranding::DEFAULT_APP_NAME;
    }

    /**
     * Rechter Teil der UID. RFC 5545 verlangt weltweit eindeutige UIDs; mit
     * einem festen Anhang trug Termin 5 in jeder Installation dieselbe UID, und
     * wer zwei Chöre abonniert hat, sah von zwei gleich nummerierten Terminen
     * nur einen. Der Host unterscheidet die Installationen.
     */
    private function uidDomain(string $baseUrl): string
    {
        $host = parse_url($baseUrl, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : 'chor-manager';
    }

    /**
     * Faltet eine zu lange Inhaltszeile nach RFC 5545 §3.1: Umbruch, dann ein
     * Leerzeichen als Fortsetzungszeichen. Ohne die Faltung lehnen strenge
     * Kalenderprogramme die Datei ab, sobald eine Beschreibung länger wird.
     *
     * Gefaltet wird zwischen zwei Zeichen, nie innerhalb eines UTF-8-Zeichens -
     * eine auf halber Strecke zerschnittene Mehrbyte-Folge macht die Datei
     * unlesbar. Gezählt werden deshalb Oktette, umgebrochen wird an Zeichen.
     */
    private function foldLine(string $line): string
    {
        if (strlen($line) <= self::MAX_LINE_OCTETS) {
            return $line;
        }

        $characters = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY);
        if ($characters === false) {
            // Kein gültiges UTF-8: dann bleibt nur die byteweise Aufteilung.
            $characters = str_split($line);
        }

        $folded = '';
        $current = '';
        // Die erste Zeile hat 75 Oktette, jede Fortsetzung trägt das führende
        // Leerzeichen mit und hat deshalb nur 74 für den Inhalt.
        $limit = self::MAX_LINE_OCTETS;

        foreach ($characters as $character) {
            if (strlen($current) + strlen($character) > $limit) {
                $folded .= $current . "\r\n ";
                $current = '';
                $limit = self::MAX_LINE_OCTETS - 1;
            }

            $current .= $character;
        }

        return $folded . $current;
    }

    /**
     * Beginn und Ende eines Termins. Ganztägige Termine als reine Tage wie die
     * Aufgaben-Fristen: `DTEND` ist dabei der erste Tag *nach* dem Termin.
     *
     * @return list<string>
     */
    private function eventTimeLines(Event $event, string $timezone): array
    {
        if ($event->is_all_day) {
            return [
                'DTSTART;VALUE=DATE:' . $event->starts_at->format('Ymd'),
                'DTEND;VALUE=DATE:' . $event->ends_at->copy()->addDay()->format('Ymd'),
            ];
        }

        return [
            'DTSTART;TZID=' . $timezone . ':' . $event->starts_at->format('Ymd\THis'),
            'DTEND;TZID=' . $timezone . ':' . $event->ends_at->format('Ymd\THis'),
        ];
    }

    /**
     * @return list<string>
     */
    private function buildIcsEventLines(Event $event, string $baseUrl, string $timezone): array
    {
        $lines = [
            'BEGIN:VEVENT',
            'UID:event-' . $event->id . '@' . $this->uidDomain($baseUrl),
            'DTSTAMP:' . Carbon::now('UTC')->format('Ymd\THis\Z'),
            ...$this->eventTimeLines($event, $timezone),
            'SUMMARY:' . $this->escapeIcsText((string) $event->title),
            'DESCRIPTION:' . $this->escapeIcsText($this->buildEventDescription($event, $baseUrl)),
            'URL:' . self::icsUri($baseUrl . '/events/' . $event->id),
        ];

        if (!empty($event->location)) {
            $lines[] = 'LOCATION:' . $this->escapeIcsText((string) $event->location);
        }

        $lines[] = 'END:VEVENT';

        return $lines;
    }

    /**
     * Eine Aufgabe wird entweder ein ganztägiger Termin oder eine echte Aufgabe -
     * je nach Einstellung im Profil.
     *
     * @return list<string>
     */
    private function buildIcsTaskLines(Task $task, User $user, string $baseUrl): array
    {
        $due = Carbon::parse((string) $task->end_date);
        $stamp = Carbon::now('UTC')->format('Ymd\THis\Z');
        $url = $baseUrl . '/tasks/' . $task->id;
        $description = $this->buildTaskDescription($task, $baseUrl);

        if ((string) $user->calendar_task_format === User::CALENDAR_TASK_FORMAT_TODO) {
            return [
                'BEGIN:VTODO',
                'UID:task-' . $task->id . '@' . $this->uidDomain($baseUrl),
                'DTSTAMP:' . $stamp,
                'DUE;VALUE=DATE:' . $due->format('Ymd'),
                'SUMMARY:' . $this->escapeIcsText((string) $task->name),
                'DESCRIPTION:' . $this->escapeIcsText($description),
                'URL:' . self::icsUri($url),
                'STATUS:' . ((string) $task->status === Task::STATUS_IN_PROGRESS ? 'IN-PROCESS' : 'NEEDS-ACTION'),
                'PRIORITY:' . (self::TODO_PRIORITIES[(string) $task->priority] ?? 5),
                'END:VTODO',
            ];
        }

        return [
            'BEGIN:VEVENT',
            'UID:task-' . $task->id . '@' . $this->uidDomain($baseUrl),
            'DTSTAMP:' . $stamp,
            'DTSTART;VALUE=DATE:' . $due->format('Ymd'),
            // DTEND ist bei ganztägigen Terminen der erste Tag *danach*; ohne den
            // zusätzlichen Tag zeigen Kalender einen Termin ohne Länge.
            'DTEND;VALUE=DATE:' . $due->copy()->addDay()->format('Ymd'),
            'SUMMARY:' . $this->escapeIcsText('Aufgabe: ' . (string) $task->name),
            'DESCRIPTION:' . $this->escapeIcsText($description),
            'URL:' . self::icsUri($url),
            'END:VEVENT',
        ];
    }

    /**
     * Der Text trägt echte Zeilenumbrüche; in die Fluchtform `\n` bringt sie
     * escapeIcsText(), gemeinsam mit allem anderen, was ausgezeichnet werden
     * muss. Stünde die Fluchtform schon hier, käme sie dort ein zweites Mal an
     * die Reihe und der Backslash würde verdoppelt.
     */
    private function buildEventDescription(Event $event, string $baseUrl): string
    {
        $description = 'Termin: ' . $event->title;
        $audienceLabel = $this->buildAudienceLabel($event);
        if ($audienceLabel !== '') {
            $description .= "\nZielgruppe: " . $audienceLabel;
        }
        if (!empty($event->location)) {
            $description .= "\nOrt: " . $event->location;
        }
        $description .= "\nDetails: " . $baseUrl . '/events/' . $event->id;

        return $description;
    }

    private function buildTaskDescription(Task $task, string $baseUrl): string
    {
        $description = 'Aufgabe: ' . $task->name;
        if ($task->project) {
            $description .= "\nProjekt: " . $task->project->name;
        }
        $description .= "\nStatus: " . $task->status;
        if (!empty($task->priority)) {
            $description .= "\nPriorität: " . $task->priority;
        }
        $description .= "\nDetails: " . $baseUrl . '/tasks/' . $task->id;

        return $description;
    }

    private function buildAudienceLabel(Event $event): string
    {
        return $this->describer->summarizeSets($event->audienceConditionSets());
    }

    /**
     * Eine Adresse als URI-Wert nach RFC 5545 §3.8.4.6.
     *
     * Ausgezeichnet wird hier nichts: `URL` trägt einen URI, und für den sieht
     * §3.3.13 keine Fluchtzeichen vor. Komma und Semikolon kamen über
     * escapeIcsText() mit einem Backslash davor in die Zeile - in einem Text
     * richtig, in einer Adresse eine kaputte Verlinkung. Entfernt werden nur
     * Steuerzeichen: Ein Umbruch darin beendete die Inhaltszeile mitten im
     * Wert, und das Kalenderprogramm läse den Rest als eigene Eigenschaft.
     */
    private static function icsUri(string $uri): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]/', '', $uri);
    }

    /**
     * Steuerzeichen, die ein TEXT-Wert nicht tragen darf.
     *
     * RFC 5545 §3.3.11 lässt im Text nur TAB und druckbare Zeichen zu. Der
     * Wagenrücklauf und der Zeilenvorschub stehen bewusst nicht in dieser
     * Liste: Sie werden nicht entfernt, sondern zu `\n` ausgezeichnet.
     *
     * Bewusst ohne `/u`, wie bei icsUri(): Alle gesuchten Zeichen liegen unter
     * \x80, die Folgebytes eines UTF-8-Zeichens darüber - byteweise trifft das
     * Muster also genau dieselben Stellen. Mit `/u` gäbe preg_replace() bei
     * einem ungültigen Byte null zurück und machte aus einem beschädigten
     * Titel einen leeren.
     */
    private const FORBIDDEN_TEXT_CONTROLS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    /**
     * Auszeichnung eines TEXT-Werts nach RFC 5545 §3.3.11.
     *
     * Der Backslash ist selbst das Fluchtzeichen und wird deshalb zuerst
     * verdoppelt - danach lässt sich kein weiteres Fluchtzeichen mehr
     * versehentlich mitverdoppeln. Jede Form des Zeilenumbruchs wird zu `\n`:
     * Ein roher Umbruch beendete die Inhaltszeile mitten im Wert, und alles
     * dahinter läse das Kalenderprogramm als eigene, unbekannte Eigenschaft.
     *
     * Alle übrigen Steuerzeichen fallen weg. Sie kommen über das Formular
     * herein - ein aus einem PDF eingefügter Titel trägt schnell ein
     * \x0B oder \x7F -, und ein strenges Kalenderprogramm verwirft daran nicht
     * den einen Termin, sondern die ganze Datei. Für die Adresse in `URL` tut
     * icsUri() dasselbe seit jeher; im Text liefen sie unverändert durch.
     * Entfernt statt ersetzt, wie bei icsUri(): Ein Platzhalter stünde als
     * Fremdkörper im Titel, den so niemand eingegeben hat.
     */
    private function escapeIcsText(string $text): string
    {
        $cleaned = (string) preg_replace(self::FORBIDDEN_TEXT_CONTROLS, '', $text);

        $escaped = str_replace('\\', '\\\\', $cleaned);
        $escaped = str_replace([';', ','], ['\;', '\,'], $escaped);

        // Die Reihenfolge zählt: Der Wagenrücklauf mit Zeilenvorschub ergibt
        // einen Umbruch, nicht zwei.
        return str_replace(["\r\n", "\r", "\n"], '\n', $escaped);
    }
}
