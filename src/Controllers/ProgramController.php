<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Event;
use App\Models\Program;
use App\Models\ProgramItem;
use App\Queries\ProgramQuery;
use App\Services\Programs\ProgramBookletFormatter;
use App\Services\Programs\ProgramPdfService;
use App\Services\Programs\ProgramService;
use App\Services\Programs\ProgramTimeline;
use App\Services\Programs\ProgramValidationException;
use App\Util\DurationFormat;
use App\Util\InputValidator;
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
        $firstGap = $timeline->firstItemWithoutDuration();

        $projectSongs = $this->query->projectSongsForSelect($program);

        return $this->view->render($response, 'programs/show.twig', [
            'program' => $program,
            'event' => $program->event,
            'project' => $program->project,
            'items' => $items,
            'shows_start_times' => $timeline->showsStartTimes(),
            'start_clock' => $timeline->showsStartTimes() ? $program->event?->starts_at?->format('H:i') : null,
            'first_gap_item_id' => $firstGap === null ? null : $items[$firstGap]['id'],
            'can_edit_song_duration' => $this->mayEditSongDuration(),
            'total' => DurationFormat::total($timeline->totalSeconds()),
            'items_without_duration' => $timeline->itemsWithoutDuration(),
            'missing_songs' => $this->programs->missingProjectSongs($program)->all(),
            'project_songs' => $projectSongs,
            'projects' => $this->query->projectsForSelect(),
            'type_labels' => ProgramItem::TYPE_LABELS,
            'booklet_defaults' => $this->programs->bookletDefaults(),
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

        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Cache-Control', 'no-store');
    }

    public function addItem(Request $request, Response $response, array $args): Response
    {
        $program = $this->findProgram($args);
        if ($program === null) {
            return $this->notFound($response);
        }

        return $this->write($response, $program, function () use ($program, $request): void {
            $this->programs->addItem($program, (array) $request->getParsedBody(), $this->mayEditSongDuration());
            $_SESSION['success'] = 'Programmpunkt hinzugefügt.';
        });
    }

    public function updateItem(Request $request, Response $response, array $args): Response
    {
        [$program, $item] = $this->findItem($args);
        if ($program === null || $item === null) {
            return $this->notFound($response);
        }

        return $this->write($response, $program, function () use ($item, $request): void {
            $this->programs->updateItem($item, (array) $request->getParsedBody(), $this->mayEditSongDuration());
            $_SESSION['success'] = 'Programmpunkt gespeichert.';
        });
    }

    public function deleteItem(Request $request, Response $response, array $args): Response
    {
        [$program, $item] = $this->findItem($args);
        if ($program === null || $item === null) {
            return $this->notFound($response);
        }

        $this->programs->deleteItem($item);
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
        return !empty($_SESSION['can_manage_song_library']);
    }

    /** @return array<string, mixed> */
    private function itemRow(ProgramItem $item, ?string $startTime, bool $startEstimated, ?string $flag): array
    {
        $duration = $item->effectiveDurationSeconds();

        return [
            'id' => (int) $item->id,
            'type' => $item->type,
            'type_label' => $item->typeLabel(),
            'is_song' => $item->isSong(),
            'title' => $item->displayTitle(),
            'credits' => ProgramBookletFormatter::credits($item->displayComposer(), $item->displayArranger()),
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
