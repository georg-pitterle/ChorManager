<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\AttachmentUploadJson;
use App\Controllers\Concerns\FlashMessages;
use App\Models\GrantProject;
use App\Persistence\GrantPersistence;
use App\Policies\GrantPolicy;
use App\Queries\GrantQuery;
use App\Services\EntityAttachmentService;
use App\Services\Files\FileResponseFactory;
use App\Services\Grants\GrantInvoiceArchiveService;
use App\Services\Grants\GrantProjectException;
use App\Services\Grants\GrantSettlementService;
use App\Services\Grants\Portal\GrantPortalPackageService;
use App\Util\AmountNormalizer;
use App\Util\DecimalCents;
use App\Util\InputValidator;
use App\Util\ProjectDateInput;
use App\Util\RequestFormat;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\Views\Twig;

/**
 * Förderprojekte: Stammdaten, Kostenplan, Abrechnung samt Rechnungs-ZIP und Kostenvoranschläge.
 */
class GrantProjectController
{
    use AttachmentUploadJson;
    use FlashMessages;

    private const LIST_URL = '/grants/projects';
    private const NAME_MAX = 150;
    private const NOTE_MAX = 255;
    /** Größter Betrag der Spalte decimal(10,2) in Cent. */
    private const MAX_CENTS = 9999999999;

    private LoggerInterface $logger;

    public function __construct(
        private readonly Twig $view,
        private readonly GrantQuery $query,
        private readonly GrantPersistence $persistence,
        private readonly GrantSettlementService $settlementService,
        private readonly EntityAttachmentService $attachments,
        private readonly GrantPolicy $policy,
        private readonly GrantInvoiceArchiveService $archiveService,
        private readonly FileResponseFactory $files,
        private readonly GrantPortalPackageService $portalPackage,
        ?LoggerInterface $logger = null
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function index(Request $request, Response $response): Response
    {
        $rows = [];
        foreach ($this->query->projects() as $project) {
            $rows[] = [
                'project' => $project,
                'settlement' => $this->settlementService->settle($project),
            ];
        }
        ['success' => $success, 'error' => $error] = $this->takeFlash();

        return $this->view->render($response, 'grants/projects.twig', [
            'rows' => $rows,
            'free_groups' => $this->query->freeProjectGroups(),
            'success' => $success,
            'error' => $error,
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $fields = $this->masterData($data);
        $groupId = (int) InputValidator::asString($data['finance_group_id'] ?? null);
        if (is_string($fields)) {
            $_SESSION['error'] = $fields;

            return $this->redirect($response, self::LIST_URL);
        }
        if ($groupId <= 0) {
            $_SESSION['error'] = 'Bitte eine Gruppe wählen.';

            return $this->redirect($response, self::LIST_URL);
        }

        try {
            $project = $this->persistence->createProject(
                $fields['name'],
                $groupId,
                $fields['start_date'],
                $fields['end_date'],
                $fields['notes']
            );
        } catch (GrantProjectException $e) {
            $_SESSION['error'] = $e->getMessage();

            return $this->redirect($response, self::LIST_URL);
        } catch (ModelNotFoundException) {
            $_SESSION['error'] = 'Die Gruppe wurde nicht gefunden.';

            return $this->redirect($response, self::LIST_URL);
        }

        $_SESSION['success'] = 'Förderprojekt angelegt.';

        return $this->redirect($response, self::LIST_URL . '/' . $project->id);
    }

    /** @param array<string, string> $args */
    public function detail(Request $request, Response $response, array $args): Response
    {
        $project = GrantProject::with(['financeGroup', 'planItems', 'attachments'])->find((int) $args['id']);
        if ($project === null) {
            return $this->missing($response);
        }

        $uri = $request->getUri();
        ['success' => $success, 'error' => $error] = $this->takeFlash();

        $overview = $this->settlementService->settle($project);

        return $this->view->render($response, 'grants/project.twig', [
            'project' => $project,
            'overview' => $overview,
            'portal_plan' => $this->portalPackage->plan($overview->rows),
            'selectable_items' => $this->query->selectableItemsForPlan($project),
            'can_assign_item' => $this->policy->canAssignItem(),
            'active_items' => $this->query->items(true),
            'return_to' => $uri->getPath(),
            'success' => $success,
            'error' => $error,
        ]);
    }

    /**
     * Alle Rechnungen der Abrechnung als ZIP, ohne Anteil-Spalten.
     *
     * @param array<string, string> $args
     */
    public function archive(Request $request, Response $response, array $args): Response
    {
        $project = GrantProject::find((int) $args['id']);
        if ($project === null) {
            return $this->missing($response);
        }

        $path = $this->archiveService->build($this->settlementService->settle($project)->rows, false);
        try {
            return $this->files->localFile($response, $path, 'Abrechnung_' . $project->name . '.zip', 'application/zip');
        } finally {
            @unlink($path);
        }
    }

    /**
     * Paket fürs Förderportal zur Abrechnung, ohne Anteil-Spalten.
     *
     * @param array<string, string> $args
     */
    public function portalPackage(Request $request, Response $response, array $args): Response
    {
        $project = GrantProject::find((int) $args['id']);
        if ($project === null) {
            return $this->missing($response);
        }

        $rows = $this->settlementService->settle($project)->rows;
        $path = $this->portalPackage->build($rows, false, 'Abrechnung ' . $project->name);
        try {
            return $this->files->localFile($response, $path, 'Förderportal ' . $project->name . '.zip', 'application/zip');
        } finally {
            @unlink($path);
        }
    }

    /** @param array<string, string> $args */
    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $fields = $this->masterData((array) $request->getParsedBody());
        if (is_string($fields)) {
            $_SESSION['error'] = $fields;

            return $this->redirect($response, self::LIST_URL . '/' . $id);
        }

        try {
            $this->persistence->updateProject(
                $id,
                $fields['name'],
                $fields['start_date'],
                $fields['end_date'],
                $fields['notes']
            );
            $_SESSION['success'] = 'Stammdaten gespeichert.';
        } catch (ModelNotFoundException) {
            return $this->missing($response);
        }

        return $this->redirect($response, self::LIST_URL . '/' . $id);
    }

    /** @param array<string, string> $args */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];

        try {
            $this->persistence->deleteProject($id);
        } catch (ModelNotFoundException) {
            return $this->missing($response);
        } catch (\Exception $e) {
            $this->logger->error('Deleting a grant project failed.', [
                'event' => 'grant_project.delete.failed',
                'grant_project_id' => $id,
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Das Förderprojekt konnte nicht gelöscht werden.';

            return $this->redirect($response, self::LIST_URL . '/' . $id);
        }

        try {
            $this->attachments->deleteAllForEntities(GrantProject::ENTITY_TYPE, [$id]);
            $_SESSION['success'] = 'Förderprojekt gelöscht. Die Buchungen bleiben unverändert.';
        } catch (\Throwable $e) {
            // Das Projekt ist schon weg; übrig bleiben nur Anhänge, die sich nachträglich entfernen lassen.
            $this->logger->error('Removing the attachments of a deleted grant project failed.', [
                'event' => 'grant_project.delete.attachments_failed',
                'grant_project_id' => $id,
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Das Förderprojekt wurde gelöscht, einige Kostenvoranschläge konnten aber nicht '
                . 'entfernt werden. Bitte den Administrator informieren.';
        }

        return $this->redirect($response, self::LIST_URL);
    }

    /** @param array<string, string> $args */
    public function savePlan(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $data = (array) $request->getParsedBody();
        $lines = $this->planLines($data['items'] ?? []);
        if (is_string($lines)) {
            $_SESSION['error'] = $lines;

            return $this->redirect($response, self::LIST_URL . '/' . $id);
        }

        try {
            $this->persistence->replacePlan($id, $lines);
            $_SESSION['success'] = 'Kostenplan gespeichert.';
        } catch (GrantProjectException $e) {
            $_SESSION['error'] = $e->getMessage();
        } catch (ModelNotFoundException) {
            return $this->missing($response);
        }

        return $this->redirect($response, self::LIST_URL . '/' . $id);
    }

    /** @param array<string, string> $args */
    public function uploadAttachment(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $expectsJson = RequestFormat::expectsJson($request);

        if (GrantProject::find($id) === null) {
            if ($expectsJson) {
                return $this->attachmentUploadJsonError($response, 'Förderprojekt nicht gefunden.', 404);
            }

            return $this->missing($response);
        }

        $result = $this->attachments->storeUploads(
            $request->getUploadedFiles()['attachments'] ?? null,
            GrantProject::ENTITY_TYPE,
            $id
        );

        if ($expectsJson) {
            return $this->attachmentUploadJson($response, $result);
        }

        if ($result['error'] !== null) {
            $_SESSION['error'] = $result['error'];
        } elseif ($result['stored'] > 0) {
            $_SESSION['success'] = 'Anhang hochgeladen.';
        }

        return $this->redirect($response, self::LIST_URL . '/' . $id);
    }

    /** @param array<string, string> $args */
    public function deleteAttachment(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];

        if (GrantProject::find($id) === null) {
            return $this->missing($response);
        }

        if ($this->attachments->deleteForEntity(GrantProject::ENTITY_TYPE, $id, (int) $args['attachment_id'])) {
            $_SESSION['success'] = 'Anhang gelöscht.';
        } else {
            $_SESSION['error'] = 'Anhang nicht gefunden.';
        }

        return $this->redirect($response, self::LIST_URL . '/' . $id);
    }

    /**
     * Stammdaten aus dem Formular, oder die Fehlermeldung als Text.
     *
     * @param array<string, mixed> $data
     * @return array{name: string, start_date: ?string, end_date: ?string, notes: ?string}|string
     */
    private function masterData(array $data): array|string
    {
        $name = trim(InputValidator::asString($data['name'] ?? null));
        if ($name === '') {
            return 'Name ist ein Pflichtfeld.';
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            return 'Der Name ist zu lang (höchstens ' . self::NAME_MAX . ' Zeichen).';
        }

        $start = ProjectDateInput::normalize($data['start_date'] ?? null);
        $end = ProjectDateInput::normalize($data['end_date'] ?? null);
        if ($start === false || $end === false) {
            return 'Ungültiges Datum.';
        }
        if ($start !== null && $end !== null && $end < $start) {
            return 'Das Enddatum liegt vor dem Startdatum.';
        }

        $notes = trim(InputValidator::asString($data['notes'] ?? null));

        return ['name' => $name, 'start_date' => $start, 'end_date' => $end, 'notes' => $notes === '' ? null : $notes];
    }

    /**
     * Zeilen der Plantabelle; leere Zeilen (ohne Posten und Betrag) entfallen,
     * derselbe Posten zweimal wird abgewiesen.
     *
     * @return list<array{grant_item_id: int, cents: int, note: ?string}>|string
     */
    private function planLines(mixed $rawRows): array|string
    {
        $lines = [];
        foreach (is_array($rawRows) ? $rawRows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $itemId = (int) InputValidator::asString($row['grant_item_id'] ?? null);
            $amount = trim(InputValidator::asString($row['planned_amount'] ?? null));
            $note = trim(InputValidator::asString($row['note'] ?? null));
            if ($itemId <= 0 && $amount === '') {
                continue;
            }
            if ($itemId <= 0) {
                return 'Zu jedem Betrag gehört ein Posten.';
            }
            $cents = $this->parseCents($amount);
            if ($cents === null) {
                return 'Der Betrag muss eine Zahl ab 0 sein.';
            }
            if (mb_strlen($note) > self::NOTE_MAX) {
                return 'Eine Notiz ist zu lang (höchstens ' . self::NOTE_MAX . ' Zeichen).';
            }
            // Jede Zeile bietet dieselbe volle Postenauswahl an, denselben Posten
            // zweimal zu wählen ist also ein naheliegender Fehlgriff. Abgewiesen
            // statt zusammengezählt: Addieren müsste eine der beiden Notizen
            // wegwerfen. Denselben Schlüssel trägt seit 20261221030000 auch die
            // Datenbank.
            if (in_array($itemId, array_column($lines, 'grant_item_id'), true)) {
                return 'Ein Posten steht zweimal im Plan.';
            }
            $lines[] = ['grant_item_id' => $itemId, 'cents' => $cents, 'note' => $note === '' ? null : $note];
        }

        return $lines;
    }

    private function parseCents(string $amount): ?int
    {
        $normalized = AmountNormalizer::normalizeNonNegative($amount);
        if ($normalized === null || preg_match('/^\d*\.?\d*$/', $normalized) !== 1) {
            return null;
        }
        try {
            $cents = DecimalCents::parse($normalized);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $cents <= self::MAX_CENTS ? $cents : null;
    }

    private function missing(Response $response): Response
    {
        $_SESSION['error'] = 'Das Förderprojekt wurde nicht gefunden.';

        return $this->redirect($response, self::LIST_URL);
    }

    private function redirect(Response $response, string $location): Response
    {
        return $response->withHeader('Location', $location)->withStatus(302);
    }
}
