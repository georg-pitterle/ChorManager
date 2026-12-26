<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\AccessDenialLog;
use App\Models\FileFolderShare;
use App\Services\Audience\AudienceFilterNormalizer;
use App\Services\Audience\AudienceFilterService;
use App\Services\Audience\AudienceFormInput;
use App\Services\Audience\InvalidAudienceFilterException;
use App\Services\Files\FileAccessService;
use App\Services\Files\FileActor;
use App\Util\SessionRights;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * Trefferzahl einer Zielgruppen-Zeile, während sie bearbeitet wird. Nur die
 * Zahl, keine Namen; nur für Personen, die irgendwo Zielgruppen festlegen:
 * Termine, Newsletter oder Umfragen bearbeiten oder Freigaben verwalten.
 *
 * Die Aufzählung hier und die Prüfung in maySetAudiences() müssen
 * zusammenpassen: Mit den Umfragen kam ein Recht hinzu, das nur in der Prüfung
 * landete und in dieser Beschreibung fehlte.
 */
final class AudiencePreviewController
{
    // Nur für die Protokollzeile: Eine 403-Seite gibt es hier nicht, der
    // Aufrufer ist das Formular und erwartet JSON.
    use AccessDenialLog;

    /**
     * Der Logger hat bewusst keinen Vorgabewert: PHP-DI verdrahtet diesen
     * Controller ohne eigene Definition und füllt optionale Parameter nicht
     * aus dem Container - die Abweisung liefe dann wieder ins Leere.
     */
    public function __construct(
        private readonly FileAccessService $access,
        private readonly AudienceFilterService $filters,
        private readonly AudienceFilterNormalizer $normalizer,
        private readonly LoggerInterface $logger
    ) {
    }

    public function preview(Request $request, Response $response): Response
    {
        if (!$this->maySetAudiences()) {
            $this->logAccessDenied([
                'reason' => 'audience_preview',
                'user_id' => (int) ($_SESSION['user_id'] ?? 0),
            ]);

            return $this->json($response, ['ok' => false, 'error' => 'Dafür fehlt die Berechtigung.'], 403);
        }

        $body = $request->getParsedBody();
        $row = AudienceFormInput::rows([is_array($body) ? $body : []])[0];
        try {
            $conditions = $this->normalizer->normalize($row);
        } catch (InvalidAudienceFilterException $exception) {
            return $this->json($response, ['ok' => false, 'error' => $exception->getMessage()], 422);
        }

        // Gezählt wird direkt aus den Bedingungen, gespeichert wird nichts.
        $count = $this->filters->membersQueryForSets([$conditions])->count();

        return $this->json($response, ['ok' => true, 'count' => $count]);
    }

    private function maySetAudiences(): bool
    {
        // Ein Recht je Zeile, statt zweier Blöcke mit derselben Aussage: Das
        // Recht für Umfragen stand nur deshalb für sich, weil es später dazukam.
        foreach (['can_manage_events', 'can_manage_newsletters', 'can_manage_polls'] as $permission) {
            if (SessionRights::current()->has($permission)) {
                return true;
            }
        }

        $actor = FileActor::fromSession($_SESSION ?? []);
        if ($actor === null) {
            return false;
        }

        return $actor->isFileAdmin
            || in_array(FileFolderShare::LEVEL_MANAGE, $this->access->folderLevels($actor), true);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(Response $response, array $data, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }
}
