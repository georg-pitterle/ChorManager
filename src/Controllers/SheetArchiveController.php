<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\SheetArchive;
use App\Models\Song;
use App\Services\SheetArchiveService;
use App\Util\InputValidator;
use App\Util\SessionRights;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

class SheetArchiveController
{
    private SheetArchiveService $archiveService;
    private LoggerInterface $logger;

    public function __construct(ContainerInterface $container)
    {
        $this->archiveService = $container->get(SheetArchiveService::class);
        $this->logger = $container->get(LoggerInterface::class);
    }

    /**
     * Save archive data via AJAX
     */
    public function save(Request $request, Response $response, array $args): Response
    {
        try {
            $songId = (int) $args['songId'];
            $userId = (int) ($_SESSION['user_id'] ?? 0);
            $canManageArchive = SessionRights::current()->has('can_manage_sheet_archive');

            // Verify user is authenticated
            if ($userId <= 0) {
                $this->logger->warning('Unauthorized sheet archive access attempt - not authenticated', [
                    'event' => 'sheet_archive.unauthorized',
                    'reason' => 'not_authenticated',
                ]);
                $response->getBody()->write((string) json_encode(['error' => 'Dafür fehlt die Berechtigung.']));
                return $response
                    ->withStatus(403)
                    ->withHeader('Content-Type', 'application/json');
            }

            // Verify user has archive management permission
            if (!$canManageArchive) {
                $this->logger->warning('Unauthorized sheet archive access attempt - missing permission', [
                    'event' => 'sheet_archive.unauthorized',
                    'reason' => 'missing_permission',
                    'user_id' => $userId,
                ]);
                $response->getBody()->write((string) json_encode(['error' => 'Dafür fehlt die Berechtigung.']));
                return $response
                    ->withStatus(403)
                    ->withHeader('Content-Type', 'application/json');
            }

            $data = $request->getParsedBody();
            if (!is_array($data)) {
                $rawBody = (string) $request->getBody();
                $decoded = json_decode($rawBody, true);
                $data = is_array($decoded) ? $decoded : [];
            }

            // Validate song exists
            $song = Song::find($songId);
            if (!$song) {
                $response->getBody()->write((string) json_encode(['error' => 'Das Lied wurde nicht gefunden.']));
                return $response
                    ->withStatus(404)
                    ->withHeader('Content-Type', 'application/json');
            }

            // Extract and validate input
            //
            // Als Text oder `null`, nicht roh: Der Endpunkt nimmt auch JSON an, und
            // `{"archive_number": 12}` reichte eine Zahl an
            // SheetArchiveService::saveArchiveData(?string, ?string) weiter. Das ist
            // unter `strict_types` ein TypeError - und ein TypeError ist ein `Error`,
            // den das `catch (\Exception)` unten nicht fängt: 500 ohne JSON-Antwort,
            // obwohl die aufrufende Seite eine erwartet.
            $archiveNumber = self::optionalText($data['archive_number'] ?? null);
            $location = self::optionalText($data['location'] ?? null);
            $lineItems = $data['line_items'] ?? [];

            if (!is_array($lineItems)) {
                $response->getBody()->write((string) json_encode(['error' => 'Die Stimmzeilen müssen als Liste ankommen.']));
                return $response
                    ->withStatus(400)
                    ->withHeader('Content-Type', 'application/json');
            }

            // Save via service
            $archive = $this->archiveService->saveArchiveData(
                $songId,
                $archiveNumber,
                $location,
                $lineItems
            );

            $this->logger->info('Sheet archive saved', [
                'event' => 'sheet_archive.saved',
                'song_id' => $songId,
                'user_id' => $userId,
                'archive_id' => $archive->id,
                'line_item_count' => count($archive->lineItems),
                'total_count' => $archive->getTotalCount(),
            ]);

            $response->getBody()->write((string) json_encode([
                'success' => true,
                'archive' => $this->formatArchiveResponse($archive),
            ]));
            return $response
                ->withStatus(200)
                ->withHeader('Content-Type', 'application/json');
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('Sheet archive validation error', [
                'event' => 'sheet_archive.validation_error',
                'message' => $e->getMessage(),
            ]);

            $response->getBody()->write((string) json_encode(['error' => $e->getMessage()]));
            return $response
                ->withStatus(400)
                ->withHeader('Content-Type', 'application/json');
        } catch (\Exception $e) {
            $this->logger->error('Sheet archive save error', [
                'event' => 'sheet_archive.save_error',
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);

            $response->getBody()->write((string) json_encode(['error' => 'Die Archivdaten konnten nicht gespeichert werden.']));
            return $response
                ->withStatus(500)
                ->withHeader('Content-Type', 'application/json');
        }
    }

    /**
     * Ein Freitextfeld aus Formular oder JSON als Text, oder `null`, wenn nichts
     * Brauchbares ankam. Eine Zahl wird übernommen - eine Archivnummer als `12`
     * statt `"12"` ist dieselbe Angabe -, alles andere (Array, Objekt) gilt als
     * nicht gesetzt.
     */
    private static function optionalText(mixed $value): ?string
    {
        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? null : $trimmed;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value; // input:checked
        }

        return null;
    }

    /**
     * Get voice category suggestions
     */
    public function getVoiceCategories(Request $request, Response $response): Response
    {
        try {
            // Double-check permission (also validated by RoleMiddleware)
            if (!SessionRights::current()->has('can_manage_sheet_archive')) {
                $this->logger->warning('Unauthorized voice category access attempt', [
                    'event' => 'sheet_archive.unauthorized',
                    'reason' => 'missing_permission',
                    'user_id' => (int) ($_SESSION['user_id'] ?? 0),
                ]);
                $response->getBody()->write((string) json_encode(['error' => 'Dafür fehlt die Berechtigung.']));
                return $response
                    ->withStatus(403)
                    ->withHeader('Content-Type', 'application/json');
            }

            $categories = $this->archiveService->getAllVoiceCategories();

            $response->getBody()->write((string) json_encode(['categories' => $categories]));
            return $response
                ->withStatus(200)
                ->withHeader('Content-Type', 'application/json');
        } catch (\Exception $e) {
            $this->logger->error('Failed to fetch voice categories', [
                'event' => 'sheet_archive.fetch_categories_error',
                'exception' => $e,
            ]);

            $response->getBody()->write((string) json_encode(['error' => 'Die Stimmlagen konnten nicht geladen werden.']));
            return $response
                ->withStatus(500)
                ->withHeader('Content-Type', 'application/json');
        }
    }

    private function formatArchiveResponse(SheetArchive $archive): array
    {
        return [
            'id' => $archive->id,
            'song_id' => $archive->song_id,
            'archive_number' => $archive->archive_number,
            'location' => $archive->location,
            'total_count' => $archive->getTotalCount(),
            'line_items' => $archive->lineItems->map(fn($item) => [
                'id' => $item->id,
                'voice_category' => $item->voice_category,
                'count' => $item->count,
            ])->toArray(),
        ];
    }
}
