<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\FlashMessages;
use App\Controllers\Concerns\AttachmentUploadJson;
use App\Models\Song;
use App\Models\SongResource;
use App\Persistence\SongPersistence;
use App\Queries\SongQuery;
use App\Services\EntityAttachmentService;
use App\Services\EntityCleanupService;
use App\Util\DurationFormat;
use App\Util\InputValidator;
use App\Util\RequestFormat;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\Views\Twig;

class SongLibraryController
{
    use FlashMessages;

    use AttachmentUploadJson;

    /** Anhänge, die am Lied hängen: Noten, Übungsaufnahmen, Begleitstimmen. */
    /** Derselbe Wert wie am Modell - festgelegt wird er nur dort. */
    public const ENTITY_TYPE = Song::ENTITY_TYPE;

    private Twig $view;
    private SongPersistence $songs;
    private SongQuery $songQuery;
    private EntityAttachmentService $attachments;
    private EntityCleanupService $cleanup;

    /**
     * `$attachments` steht am Ende und optional, weil mehrere Tests diesen
     * Controller mit festen Positionsargumenten bauen. Ausfallen kann er nicht:
     * Der Dienst braucht nur einen Logger, und den hat der Konstruktor schon.
     */
    public function __construct(
        Twig $view,
        SongPersistence $songs,
        SongQuery $songQuery,
        LoggerInterface $logger = new NullLogger(),
        ?EntityAttachmentService $attachments = null,
        ?EntityCleanupService $cleanup = null
    ) {
        $this->view = $view;
        $this->songs = $songs;
        $this->songQuery = $songQuery;
        $this->attachments = $attachments ?? new EntityAttachmentService($logger);
        $this->cleanup = $cleanup ?? new EntityCleanupService($this->attachments);
    }

    public function index(Request $request, Response $response): Response
    {
        $queryParams = $request->getQueryParams();
        $search = trim(InputValidator::asString($queryParams['search'] ?? null));
        $categoryId = (int) ($queryParams['category'] ?? 0);

        $songs = $this->songQuery->forIndex($search, $categoryId);
        $categories = $this->songQuery->categoriesInOrder();

        ['success' => $success, 'error' => $error] = $this->takeFlash();

        return $this->view->render($response, 'songs/manage.twig', [
            'songs' => $songs,
            'categories' => $categories,
            'search' => $search,
            'selected_category_id' => $categoryId,
            'success' => $success,
            'error' => $error,
            'active_nav' => 'song_library',
        ]);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $songId = (int) ($args['id'] ?? 0);
        $song = Song::with([
            'attachments' => function ($query) {
                $query->orderBy('original_name', 'asc');
            },
            // Ohne eigenen Verschluss: Filter und Sortierung stehen in der
            // jeweiligen Relation - Song::categories(), Song::linkResources()
            // und SheetArchive::lineItems(). Vorher sortierte diese Seite die
            // Kategorien und die Archivpositionen selbst, und die Übersicht in
            // index() bekam dieselben Zeilen ungeordnet.
            'categories',
            'linkResources',
            'projectAssignments.project',
            'sheetArchive.lineItems',
        ])->find($songId);

        if (!$song) {
            $_SESSION['error'] = 'Lied nicht gefunden.';
            return $response->withHeader('Location', '/song-library')->withStatus(302);
        }

        $allCategories = $this->songQuery->categoriesInOrder();
        $allProjects = $this->songQuery->projectsChronological();
        $assignedProjectIds = $song->projectAssignments->pluck('project_id')->toArray();

        ['success' => $success, 'error' => $error] = $this->takeFlash();

        return $this->view->render($response, 'songs/detail.twig', [
            'song' => $song,
            'archive' => $song->sheetArchive,
            'all_categories' => $allCategories,
            'all_projects' => $allProjects,
            'assigned_project_ids' => $assignedProjectIds,
            'success' => $success,
            'error' => $error,
            'active_nav' => 'song_library',
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        $allCategories = $this->songQuery->categoriesInOrder();

        ['success' => $success, 'error' => $error] = $this->takeFlash();

        return $this->view->render($response, 'songs/create.twig', [
            'all_categories' => $allCategories,
            'success' => $success,
            'error' => $error,
            'active_nav' => 'song_library',
        ]);
    }

    public function createSong(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $title = trim(InputValidator::asString($data['title'] ?? null));

        if ($title === '') {
            $_SESSION['error'] = 'Der Liedtitel ist ein Pflichtfeld.';
            return $response->withHeader('Location', '/song-library/create')->withStatus(302);
        }

        try {
            $duration = DurationFormat::parse(InputValidator::asString($data['duration'] ?? null));
        } catch (InvalidArgumentException $exception) {
            $_SESSION['error'] = $exception->getMessage();
            return $response->withHeader('Location', '/song-library/create')->withStatus(302);
        }

        $categoryIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($data['category_ids'] ?? [])),
            static fn($id) => $id > 0
        )));
        $song = $this->songs->createSong([
            'title' => $title,
            'composer' => trim(InputValidator::asString($data['composer'] ?? null)) ?: null,
            'arranger' => trim(InputValidator::asString($data['arranger'] ?? null)) ?: null,
            'publisher' => trim(InputValidator::asString($data['publisher'] ?? null)) ?: null,
            'duration_seconds' => $duration,
            'created_by_user_id' => (int) ($_SESSION['user_id'] ?? 0) ?: null,
        ], $categoryIds);

        $uploadedFiles = $request->getUploadedFiles();
        $files = $uploadedFiles['attachments'] ?? [];
        if (!is_array($files)) {
            $files = [$files];
        }
        $files = array_values(array_filter(
            $files,
            static fn($f) => $f->getError() !== UPLOAD_ERR_NO_FILE
        ));

        if ($files !== []) {
            $uploadError = $this->persistAttachments((int) $song->id, $files);
            if ($uploadError !== null) {
                $_SESSION['error'] = $uploadError;
                return $response->withHeader('Location', '/song-library/' . $song->id)->withStatus(302);
            }
        }

        $_SESSION['success'] = 'Lied erfolgreich angelegt.';
        return $response->withHeader('Location', '/song-library/' . $song->id)->withStatus(302);
    }

    public function updateSong(Request $request, Response $response, array $args): Response
    {
        $songId = (int) ($args['id'] ?? 0);
        $song = Song::find($songId);

        if (!$song) {
            $_SESSION['error'] = 'Lied nicht gefunden.';
            return $response->withHeader('Location', '/song-library')->withStatus(302);
        }

        $data = (array) $request->getParsedBody();
        $title = trim(InputValidator::asString($data['title'] ?? null));

        if ($title === '') {
            $_SESSION['error'] = 'Der Liedtitel ist ein Pflichtfeld.';
            return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
        }

        try {
            $duration = DurationFormat::parse(InputValidator::asString($data['duration'] ?? null));
        } catch (InvalidArgumentException $exception) {
            $_SESSION['error'] = $exception->getMessage();
            return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
        }

        $this->songs->updateSong($song, [
            'title' => $title,
            'composer' => trim(InputValidator::asString($data['composer'] ?? null)) ?: null,
            'arranger' => trim(InputValidator::asString($data['arranger'] ?? null)) ?: null,
            'publisher' => trim(InputValidator::asString($data['publisher'] ?? null)) ?: null,
            'duration_seconds' => $duration,
        ]);

        $_SESSION['success'] = 'Lied erfolgreich aktualisiert.';
        return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
    }

    public function deleteSong(Request $request, Response $response, array $args): Response
    {
        $songId = (int) ($args['id'] ?? 0);
        $song = Song::find($songId);

        if (!$song) {
            $_SESSION['error'] = 'Lied nicht gefunden.';
            return $response->withHeader('Location', '/song-library')->withStatus(302);
        }

        $this->cleanup->purgeForEntity(self::ENTITY_TYPE, $songId);
        $this->songs->deleteSong($song);
        $_SESSION['success'] = 'Lied erfolgreich gelöscht.';
        return $response->withHeader('Location', '/song-library')->withStatus(302);
    }

    public function syncCategories(Request $request, Response $response, array $args): Response
    {
        $songId = (int) ($args['id'] ?? 0);
        $song = Song::find($songId);

        if (!$song) {
            $_SESSION['error'] = 'Lied nicht gefunden.';
            return $response->withHeader('Location', '/song-library')->withStatus(302);
        }

        $data = (array) $request->getParsedBody();
        $categoryIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($data['category_ids'] ?? [])),
            static fn($id) => $id > 0
        )));

        $this->songs->syncCategories($song, $categoryIds);

        $_SESSION['success'] = 'Kategorien erfolgreich aktualisiert.';
        return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
    }

    public function uploadAttachments(Request $request, Response $response, array $args): Response
    {
        $songId = (int) ($args['id'] ?? 0);
        $song = Song::find($songId);
        $expectsJson = RequestFormat::expectsJson($request);

        if (!$song) {
            if ($expectsJson) {
                return $this->attachmentUploadJsonError($response, 'Lied nicht gefunden.', 404);
            }
            $_SESSION['error'] = 'Lied nicht gefunden.';
            return $response->withHeader('Location', '/song-library')->withStatus(302);
        }

        $uploadedFiles = $request->getUploadedFiles();
        if ($expectsJson) {
            return $this->attachmentUploadJson(
                $response,
                $this->attachments->storeUploads($uploadedFiles['attachments'] ?? null, self::ENTITY_TYPE, $songId)
            );
        }

        if (!isset($uploadedFiles['attachments'])) {
            $_SESSION['error'] = 'Keine Dateien übergeben.';
            return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
        }

        $files = $uploadedFiles['attachments'];
        if (!is_array($files)) {
            $files = [$files];
        }

        $uploadError = $this->persistAttachments($songId, array_values($files));
        if ($uploadError !== null) {
            $_SESSION['error'] = $uploadError;
            return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
        }

        $_SESSION['success'] = 'Dateien erfolgreich hochgeladen.';
        return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
    }

    public function createLinkResource(Request $request, Response $response, array $args): Response
    {
        $songId = (int) ($args['id'] ?? 0);
        $song = Song::find($songId);

        if (!$song) {
            $_SESSION['error'] = 'Lied nicht gefunden.';
            return $response->withHeader('Location', '/song-library')->withStatus(302);
        }

        [$payload, $error] = $this->validateLinkResourcePayload((array) $request->getParsedBody());
        if ($error !== null) {
            $_SESSION['error'] = $error;
            return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
        }

        $this->songs->createLinkResource($songId, [
            'title' => $payload['title'],
            'description' => $payload['description'],
            'url' => $payload['url'],
        ]);

        $_SESSION['success'] = 'Link erfolgreich hinzugefügt.';
        return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
    }

    public function updateLinkResource(Request $request, Response $response, array $args): Response
    {
        $songId = (int) ($args['song_id'] ?? 0);
        $resourceId = (int) ($args['resource_id'] ?? 0);

        $resource = SongResource::find($resourceId);
        if (!$resource || (int) $resource->song_id !== $songId || $resource->resource_type !== SongResource::TYPE_LINK) {
            $_SESSION['error'] = 'Link nicht gefunden.';
            return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
        }

        [$payload, $error] = $this->validateLinkResourcePayload((array) $request->getParsedBody());
        if ($error !== null) {
            $_SESSION['error'] = $error;
            return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
        }

        $this->songs->updateLinkResource($resource, [
            'title' => $payload['title'],
            'description' => $payload['description'],
            'url' => $payload['url'],
        ]);

        $_SESSION['success'] = 'Link erfolgreich aktualisiert.';
        return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
    }

    public function deleteLinkResource(Request $request, Response $response, array $args): Response
    {
        $songId = (int) ($args['song_id'] ?? 0);
        $resourceId = (int) ($args['resource_id'] ?? 0);

        $resource = SongResource::find($resourceId);
        if (!$resource || (int) $resource->song_id !== $songId || $resource->resource_type !== SongResource::TYPE_LINK) {
            $_SESSION['error'] = 'Link nicht gefunden.';
            return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
        }

        $this->songs->deleteLinkResource($resource);
        $_SESSION['success'] = 'Link erfolgreich gelöscht.';
        return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
    }

    /**
     * @return array{array{}, string}|array{array{title: string, url: string, description: ?string}, null}
     */
    private function validateLinkResourcePayload(array $data): array
    {
        $title = trim(InputValidator::asString($data['title'] ?? null));
        $url = trim(InputValidator::asString($data['url'] ?? null));
        $description = trim(InputValidator::asString($data['description'] ?? null));

        if ($title === '') {
            return [[], 'Der Linktitel ist ein Pflichtfeld.'];
        }

        if ($url === '') {
            return [[], 'Die Link-URL ist ein Pflichtfeld.'];
        }

        if (!preg_match('/^https?:\/\//i', $url)) {
            return [[], 'Link-URLs müssen mit http:// oder https:// beginnen.'];
        }

        return [[
            'title' => $title,
            'url' => $url,
            'description' => $description !== '' ? $description : null,
        ], null];
    }

    /**
     * Über den gemeinsamen Dienst statt einer eigenen Kopie des Ablaufs.
     *
     * Eine Beanstandung bricht den Lauf dadurch nicht mehr ab. Das ist die
     * Verbesserung und nicht der Preis: Vorher kehrte die Methode beim ersten
     * beanstandeten Anhang zurück - die davor lagen, waren schon geschrieben, die
     * danach nie. Wer fünf Noten wählt und bei der dritten die Größe reißt, hatte
     * hinterher zwei gespeichert und keine Ahnung, welche fehlen. Jetzt werden
     * alle gültigen gespeichert und die erste Beanstandung gemeldet.
     *
     * @param list<UploadedFileInterface> $files
     */
    private function persistAttachments(int $songId, array $files): ?string
    {
        return $this->attachments->storeUploads($files, self::ENTITY_TYPE, $songId)['error'];
    }

    public function deleteAttachment(Request $request, Response $response, array $args): Response
    {
        $songId = (int) ($args['song_id'] ?? 0);
        $attachmentId = (int) ($args['attachment_id'] ?? 0);

        if (!$this->attachments->deleteForEntity(self::ENTITY_TYPE, $songId, $attachmentId)) {
            $_SESSION['error'] = 'Anhang nicht gefunden.';
            return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
        }

        $_SESSION['success'] = 'Anhang erfolgreich gelöscht.';
        return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
    }

    public function deleteAttachments(Request $request, Response $response, array $args): Response
    {
        $songId = (int) ($args['id'] ?? 0);
        $data = (array) $request->getParsedBody();
        $attachmentIds = array_values(array_filter(
            array_map('intval', (array) ($data['attachment_ids'] ?? [])),
            static fn (int $id): bool => $id > 0
        ));

        if ($attachmentIds === []) {
            $_SESSION['error'] = 'Keine Anhänge ausgewählt.';
            return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
        }

        $deleted = $this->attachments->deleteManyForEntity(self::ENTITY_TYPE, $songId, $attachmentIds);

        if ($deleted === 0) {
            $_SESSION['error'] = 'Keiner der ausgewählten Anhänge wurde gefunden.';
        } elseif ($deleted === 1) {
            $_SESSION['success'] = 'Anhang erfolgreich gelöscht.';
        } else {
            $_SESSION['success'] = $deleted . ' Anhänge erfolgreich gelöscht.';
        }

        return $response->withHeader('Location', '/song-library/' . $songId)->withStatus(302);
    }
}
