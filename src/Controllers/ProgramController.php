<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\JsonResponses;
use App\Models\Event;
use App\Models\Program;
use App\Models\ProgramItem;
use App\Queries\ProgramQuery;
use App\Services\Programs\ProgramBookletFormatter;
use App\Services\Programs\ProgramPdfService;
use App\Services\Programs\ProgramService;
use App\Services\Programs\ProgramTimeline;
use App\Services\Programs\ProgramValidationException;
use App\Util\DownloadFileName;
use App\Util\DurationFormat;
use App\Util\InputValidator;
use App\Util\RequestFormat;
use App\Util\SessionRights;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * Konzertprogramme: Übersicht, Anlegen, Planungsansicht und ihre Schreibwege.
 *
 * Alle Wege liegen hinter dem Recht can_manage_programs (Routes.php). Ein
 * Programm oder Punkt, den es nicht gibt oder der zu einem anderen Programm
 * gehört, antwortet überall gleich mit 404.
 */
class ProgramController
{
    use JsonResponses;

    public const NOT_FOUND = 'Programm nicht gefunden.';

    public function __construct(
        private readonly Twig $view,
        private readonly ProgramService $programs,
        private readonly ProgramQuery $query,
        private readonly ProgramPdfService $pdf
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        $showPast = ($request->getQueryParams()['past'] ?? '') === '1';
        $programs = $this->query->forOverview($showPast);

        $rows = [];
        foreach ($programs as $program) {
            $timeline = $this->timeline($program);
            $rows[] = [
                'program' => $program,
                'event' => $program->event,
                'project' => $program->project,
                'item_count' => $program->items->count(),
                'total' => DurationFormat::total($timeline->totalSeconds()),
                'items_without_duration' => $timeline->itemsWithoutDuration(),
            ];
        }

        return $this->view->render($response, 'programs/index.twig', [
            'rows' => $rows,
            'show_past' => $showPast,
        ]);
    }

    public function createForm(Request $request, Response $response): Response
    {
        $event = Event::find((int) ($request->getQueryParams()['event_id'] ?? 0));
        if ($event === null) {
            return $this->notFound($response);
        }

        $existing = $this->query->programIdForEvent((int) $event->id);
        if ($existing !== null) {
            return $this->redirect($response, '/programs/' . $existing);
        }

        return $this->view->render($response, 'programs/create.twig', [
            'event' => $event,
            'projects' => $this->query->projectsForSelect(),
            'suggested_project_id' => $this->programs->suggestedProjectId($event),
            'copy_sources' => array_map(static fn(Program $source): array => [
                'id' => (int) $source->id,
                'event' => $source->event,
                'project' => $source->project,
            ], $this->query->copySources()->all()),
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $event = Event::find((int) InputValidator::asString($data['event_id'] ?? null));
        if ($event === null) {
            return $this->notFound($response);
        }

        $copyFrom = (int) InputValidator::asString($data['copy_from_program_id'] ?? null);

        try {
            $program = $this->programs->create(
                $event,
                (int) InputValidator::asString($data['project_id'] ?? null),
                InputValidator::asString($data['start'] ?? null),
                $copyFrom > 0 ? $copyFrom : null,
                (int) ($_SESSION['user_id'] ?? 0)
            );
        } catch (ProgramValidationException $exception) {
            $_SESSION['error'] = $exception->getMessage();

            return $this->redirect($response, '/programs/create?event_id=' . $event->id);
        }

        $_SESSION['success'] = 'Programm angelegt.';

        return $this->redirect($response, '/programs/' . $program->id);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $program = $this->findProgram($args);
        if ($program === null) {
            return $this->notFound($response);
        }

        [$timeline, $items, $parts] = $this->rows($program);
        $firstGap = $timeline->firstItemWithoutDuration();
        $event = $program->event;
        $showsTimes = $timeline->showsStartTimes();

        return $this->view->render($response, 'programs/show.twig', $this->rowContext($program, $timeline) + [
            'program' => $program,
            'event' => $program->event,
            'project' => $program->project,
            'items' => $items,
            'start_clock' => $showsTimes ? $event?->starts_at?->format('H:i') : null,
            'end_clock' => $timeline->endClock(),
            'event_end_clock' => $showsTimes ? $event?->ends_at?->format('H:i') : null,
            'overrun_minutes' => $timeline->overrunMinutes(),
            'final_part' => $parts['final'],
            'first_gap_item_id' => $firstGap === null ? null : $items[$firstGap]['id'],
            'total' => DurationFormat::total($timeline->totalSeconds()),
            'items_without_duration' => $timeline->itemsWithoutDuration(),
            'palette_songs' => $this->programs->projectSongsWithPlanned($program),
            'projects' => $this->query->projectsForSelect(),
            'booklet_text' => ProgramBookletFormatter::text($program),
        ]);
    }

    public function planningPdf(Request $request, Response $response, array $args): Response
    {
        return $this->pdfResponse($response, $args, ProgramPdfService::KIND_PLANNING);
    }

    public function bookletPdf(Request $request, Response $response, array $args): Response
    {
        return $this->pdfResponse($response, $args, ProgramPdfService::KIND_BOOKLET);
    }

    private function pdfResponse(Response $response, array $args, string $kind): Response
    {
        $program = $this->findProgram($args);
        if ($program === null) {
            return $this->notFound($response);
        }

        $bytes = $kind === ProgramPdfService::KIND_BOOKLET
            ? $this->pdf->booklet($program)
            : $this->pdf->planning($program);
        $filename = $this->pdf->filename($program, $kind);
        $response->getBody()->write($bytes);

        // Über DownloadFileName und mit der RFC-5987-Fassung daneben, wie jeder
        // andere Download der Anwendung. Der Name war hier von Hand in den Kopf
        // gesetzt - heute unbedenklich, weil ProgramPdfService::slug() nur a-z,
        // 0-9 und Bindestrich durchlässt. Genau darauf beruhte der Schutz aber:
        // auf der Form des Namens, nicht auf einer Grenze an der Stelle, die ihn
        // ausliefert (Antwort 3A aus Review-Lauf 112).
        $safeName = DownloadFileName::sanitize($filename);

        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader(
                'Content-Disposition',
                'attachment; filename="' . $safeName . '"'
                    . '; filename*=UTF-8\'\'' . rawurlencode($safeName)
            )
            ->withHeader('Cache-Control', 'no-store');
    }

    public function addItem(Request $request, Response $response, array $args): Response
    {
        $program = $this->findProgram($args);
        if ($program === null) {
            return $this->jsonAwareNotFound($request, $response, self::NOT_FOUND);
        }

        $input = (array) $request->getParsedBody();
        $position = InputValidator::asString($input['position'] ?? '');
        $add = fn(): ProgramItem => $this->programs->addItem(
            $program,
            $input,
            $this->mayEditSongDuration(),
            ctype_digit($position) ? (int) $position : null
        );

        if ($this->wantsJson($request)) {
            return $this->writeJson($response, $program, $add, 201);
        }

        return $this->write($response, $program, function () use ($add): void {
            $add();
            $_SESSION['success'] = 'Programmpunkt hinzugefügt.';
        });
    }

    public function updateItem(Request $request, Response $response, array $args): Response
    {
        [$program, $item] = $this->findItem($args);
        if ($program === null || $item === null) {
            return $this->jsonAwareNotFound($request, $response, 'Programmpunkt nicht gefunden.');
        }

        $update = fn(): ProgramItem => $this->programs->updateItem(
            $item,
            (array) $request->getParsedBody(),
            $this->mayEditSongDuration()
        );

        if ($this->wantsJson($request)) {
            return $this->writeJson($response, $program, $update, 200);
        }

        return $this->write($response, $program, function () use ($update): void {
            $update();
            $_SESSION['success'] = 'Programmpunkt gespeichert.';
        });
    }

    public function deleteItem(Request $request, Response $response, array $args): Response
    {
        [$program, $item] = $this->findItem($args);
        if ($program === null || $item === null) {
            return $this->jsonAwareNotFound($request, $response, 'Programmpunkt nicht gefunden.');
        }

        $restore = $this->restoreInput($item);
        $this->programs->deleteItem($item);

        if ($this->wantsJson($request)) {
            return $this->jsonResponse($response, [
                'restore' => $restore,
                'planned_song_ids' => $this->plannedSongIds($program),
            ]);
        }

        $_SESSION['success'] = 'Programmpunkt entfernt.';

        return $this->redirect($response, '/programs/' . $program->id);
    }

    public function reorder(Request $request, Response $response, array $args): Response
    {
        $program = $this->findProgram($args);
        if ($program === null) {
            return $this->notFound($response);
        }

        $ids = array_map(
            static fn(mixed $id): int => (int) InputValidator::asString($id),
            array_values((array) (((array) $request->getParsedBody())['item_ids'] ?? []))
        );

        try {
            $this->programs->reorder($program, $ids);
        } catch (ProgramValidationException $exception) {
            // Die Seite lädt danach neu; so erscheint der Grund dort als Meldung.
            $_SESSION['error'] = $exception->getMessage();
            $response->getBody()->write($exception->getMessage());

            return $response->withStatus(422);
        }

        return $response->withStatus(204);
    }

    public function appendSongs(Request $request, Response $response, array $args): Response
    {
        $program = $this->findProgram($args);
        if ($program === null) {
            return $this->notFound($response);
        }

        $ids = array_map(
            static fn(mixed $id): int => (int) InputValidator::asString($id),
            array_values((array) (((array) $request->getParsedBody())['song_ids'] ?? []))
        );
        $this->programs->appendSongs($program, $ids);
        $_SESSION['success'] = 'Lieder ans Ende angehängt.';

        return $this->redirect($response, '/programs/' . $program->id);
    }

    public function changeProject(Request $request, Response $response, array $args): Response
    {
        $program = $this->findProgram($args);
        if ($program === null) {
            return $this->notFound($response);
        }

        return $this->write($response, $program, function () use ($program, $request): void {
            $data = (array) $request->getParsedBody();
            $this->programs->changeProject($program, (int) InputValidator::asString($data['project_id'] ?? null));
            $_SESSION['success'] = 'Projekt geändert.';
        });
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $program = $this->findProgram($args);
        if ($program === null) {
            return $this->notFound($response);
        }

        $this->programs->delete($program);
        $_SESSION['success'] = 'Programm gelöscht.';

        return $this->redirect($response, '/programs');
    }

    public function notFound(Response $response): Response
    {
        $response->getBody()->write(self::NOT_FOUND);

        return $response->withStatus(404);
    }

    /** @param callable(): void $action */
    private function write(Response $response, Program $program, callable $action): Response
    {
        try {
            $action();
        } catch (ProgramValidationException $exception) {
            $_SESSION['error'] = $exception->getMessage();
        }

        return $this->redirect($response, '/programs/' . $program->id);
    }

    /**
     * Der Planer schickt Accept: application/json und bekommt die fertige Zeile
     * zurück; ein Formular ohne JavaScript bekommt weiter die Weiterleitung.
     */
    private function wantsJson(Request $request): bool
    {
        return RequestFormat::expectsJson($request);
    }

    /**
     * Antwort eines Schreibwegs für den Planer: die neu gerenderte Zeile oder der
     * Prüffehler mit dem Feld, an dem er hängt. Keine Sitzungsmeldung - die Zeile
     * zeigt selbst, was passiert ist.
     *
     * @param callable(): ProgramItem $action
     */
    private function writeJson(Response $response, Program $program, callable $action, int $status): Response
    {
        try {
            $item = $action();
        } catch (ProgramValidationException $exception) {
            return $this->jsonResponse(
                $response,
                ['field' => $exception->field(), 'message' => $exception->getMessage()],
                422
            );
        }

        return $this->jsonResponse($response, [
            'item_id' => (int) $item->id,
            'html' => $this->renderRow($program, (int) $item->id),
            'planned_song_ids' => $this->plannedSongIds($program),
        ], $status);
    }

    /** 404 als JSON für den Planer, sonst die gewohnte Seite. */
    private function jsonAwareNotFound(Request $request, Response $response, string $message): Response
    {
        if ($this->wantsJson($request)) {
            return $this->jsonResponse($response, ['message' => $message], 404);
        }

        return $this->notFound($response);
    }

    /**
     * Alles, was das Anlegen braucht, um einen entfernten Punkt an derselben Stelle
     * wiederherzustellen ("Rückgängig").
     *
     * @return array<string, int|string|null>
     */
    private function restoreInput(ProgramItem $item): array
    {
        return [
            'type' => (string) $item->type,
            'song_id' => $item->song_id === null ? null : (int) $item->song_id,
            'title' => (string) $item->title,
            'composer' => (string) $item->composer,
            'arranger' => (string) $item->arranger,
            'duration' => $item->duration_seconds === null ? '' : DurationFormat::format((int) $item->duration_seconds),
            'performers' => (string) $item->performers,
            'notes' => (string) $item->notes,
            'show_in_booklet' => $item->show_in_booklet ? '1' : '0',
            'position' => (int) $item->position,
        ];
    }

    /** @return list<int> */
    private function plannedSongIds(Program $program): array
    {
        $planned = array_filter(
            $this->programs->projectSongsWithPlanned($program),
            static fn(array $song): bool => $song['planned']
        );

        return array_values(array_map(static fn(array $song): int => $song['id'], $planned));
    }

    /**
     * Die Zeile eines Punkts, mit Beginnzeit und Teilsumme aus der Zeitleiste des
     * ganzen Programms - dieselbe Aufbereitung wie auf der Seite.
     */
    private function renderRow(Program $program, int $itemId): string
    {
        $program = $program->fresh() ?? $program;
        [$timeline, $items] = $this->rows($program);
        $row = array_values(array_filter($items, static fn(array $item): bool => $item['id'] === $itemId))[0] ?? null;
        if ($row === null) {
            return '';
        }

        return $this->view->fetch('programs/_item_row.twig', $this->rowContext($program, $timeline) + [
            'item' => $row,
            'program' => $program,
        ]);
    }

    /**
     * Zeilen des Ablaufs samt Zeitleiste und Teilbeschriftungen.
     *
     * @return array{0: ProgramTimeline, 1: list<array<string, mixed>>, 2: array{before: array<int, string>, final: ?string}}
     */
    private function rows(Program $program): array
    {
        $program->load(['event', 'project', 'items.song']);
        $timeline = $this->timeline($program);
        $startTimes = $timeline->startTimes();
        $estimated = $timeline->estimatedStarts();
        $flags = $this->programs->flaggedItemIds($program);

        $items = [];
        foreach ($program->items as $index => $item) {
            $items[] = $this->itemRow(
                $item,
                $startTimes[$index] ?? null,
                $estimated[$index] ?? false,
                $flags[(int) $item->id] ?? null
            );
        }
        $parts = $this->partLabels($timeline);
        foreach ($parts['before'] as $index => $label) {
            $items[$index]['part_before'] = $label;
        }

        return [$timeline, $items, $parts];
    }

    /**
     * Was _item_row.twig über die Zeile hinaus braucht.
     *
     * @return array<string, mixed>
     */
    private function rowContext(Program $program, ProgramTimeline $timeline): array
    {
        return [
            'shows_start_times' => $timeline->showsStartTimes(),
            'has_project' => $program->project_id !== null,
            'can_edit_song_duration' => $this->mayEditSongDuration(),
            'project_songs' => $this->query->projectSongsForSelect($program),
            'type_labels' => ProgramItem::TYPE_LABELS,
            'booklet_defaults' => $this->programs->bookletDefaults(),
        ];
    }

    private function findProgram(array $args): ?Program
    {
        return Program::find((int) ($args['id'] ?? 0));
    }

    /** @return array{0: ?Program, 1: ?ProgramItem} */
    private function findItem(array $args): array
    {
        $program = $this->findProgram($args);
        $item = $program === null
            ? null
            : $this->query->itemOfProgram($program, (int) ($args['itemId'] ?? 0));

        return [$program, $item];
    }

    private function timeline(Program $program): ProgramTimeline
    {
        return ProgramTimeline::forProgram($program);
    }

    /**
     * Die Liedlänge gehört dem Repertoire. Aus dem Planer ändern darf sie nur, wer
     * das Repertoire ohnehin pflegen darf - sonst wäre der Planer eine Hintertür.
     */
    private function mayEditSongDuration(): bool
    {
        return SessionRights::current()->has('can_manage_song_library');
    }

    /**
     * Beschriftung der Teile zwischen den Pausen: je Pause der Teil davor
     * ("1. Teil · 42 min"), dazu der Teil nach der letzten Pause.
     *
     * @return array{before: array<int, string>, final: ?string}
     */
    private function partLabels(ProgramTimeline $timeline): array
    {
        $before = [];
        $final = null;
        foreach ($timeline->parts() as $number => $part) {
            $label = ($number + 1) . '. Teil · ' . ($part['estimated'] ? '≈ ' : '')
                . DurationFormat::total($part['seconds']);
            if ($part['afterIndex'] === null) {
                $final = $label;
            } else {
                $before[$part['afterIndex']] = $label;
            }
        }

        return ['before' => $before, 'final' => $final];
    }

    /** @return array<string, mixed> */
    private function itemRow(ProgramItem $item, ?string $startTime, bool $startEstimated, ?string $flag): array
    {
        $duration = $item->effectiveDurationSeconds();
        $credits = ProgramBookletFormatter::credits($item->displayComposer(), $item->displayArranger());
        $notes = trim((string) $item->notes);
        $subtitle = array_filter(
            [
                $credits,
                trim((string) $item->performers),
                mb_strlen($notes) > 60 ? rtrim(mb_substr($notes, 0, 60)) . '…' : $notes,
            ],
            static fn(?string $part): bool => $part !== null && $part !== ''
        );

        return [
            'position' => (int) $item->position,
            'subtitle' => implode(' · ', $subtitle),
            'part_before' => null,
            'id' => (int) $item->id,
            'type' => $item->type,
            'type_label' => $item->typeLabel(),
            'is_song' => $item->isSong(),
            'title' => $item->displayTitle(),
            'credits' => $credits,
            'performers' => $item->performers,
            'start_time' => $startTime,
            'start_estimated' => $startEstimated,
            'duration_seconds' => $duration,
            'duration_label' => DurationFormat::label($duration),
            'has_duration' => $duration !== null,
            'notes' => $item->notes,
            'show_in_booklet' => (bool) $item->show_in_booklet,
            'flag' => $flag,
            'song_id' => $item->song_id,
            'form' => [
                'title' => $item->title,
                'composer' => $item->composer,
                'arranger' => $item->arranger,
                'duration' => $item->duration_seconds === null ? '' : DurationFormat::format($item->duration_seconds),
                'song_duration' => $item->isLibrarySong() && $duration !== null ? DurationFormat::format($duration) : '',
            ],
        ];
    }

    private function redirect(Response $response, string $location): Response
    {
        return $response->withHeader('Location', $location)->withStatus(302);
    }
}
