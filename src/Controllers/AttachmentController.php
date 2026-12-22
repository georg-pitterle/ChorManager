<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Attachment;
use App\Services\AttachmentAccessRegistry;
use App\Services\AttachmentDelivery;
use App\Services\EntityAttachmentService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * Der allgemeine Weg, Anhänge auszuliefern.
 *
 * Bewusst ohne RoleMiddleware in Routes.php: welches Recht nötig ist, hängt
 * am `entity_type` der Zeile, nicht am Pfad. Die Entscheidung kann deshalb erst
 * fallen, wenn der Anhang geladen ist - dafür ist die Registry da. Die
 * Auslieferung selbst teilt sich der Weg mit den Rechnungen der Förderübersicht
 * (AttachmentDelivery).
 */
class AttachmentController
{
    public function __construct(
        private readonly AttachmentAccessRegistry $access,
        private readonly AttachmentDelivery $delivery,
        private readonly LoggerInterface $logger
    ) {
    }

    public function download(Request $request, Response $response, array $args): Response
    {
        $metadata = $this->authorize($args);
        if ($metadata === null) {
            return $this->notFound($response, (int) ($args['id'] ?? 0));
        }

        return $this->delivery->download($response, $metadata);
    }

    public function preview(Request $request, Response $response, array $args): Response
    {
        $metadata = $this->authorize($args);
        if ($metadata === null) {
            return $this->notFound($response, (int) ($args['id'] ?? 0));
        }

        return $this->delivery->preview($request, $response, $metadata);
    }

    /**
     * Liefert die **Metadaten** des Anhangs, wenn die anfragende Person ihn
     * sehen darf, sonst null. `file_content` ist bewusst nicht dabei: der BLOB
     * wird erst nachgeladen, wenn alle Entscheidungen gefallen sind - wer ihn
     * vorher liest, zieht bei einem Vertrags-PDF zweistellige Megabyte durch
     * den Speicher, um sie gleich darauf zu verwerfen.
     *
     * @param array<string, mixed> $args
     */
    private function authorize(array $args): ?Attachment
    {
        $attachmentId = (int) ($args['id'] ?? 0);
        if ($attachmentId <= 0) {
            return null;
        }

        $metadata = Attachment::query()
            ->select(EntityAttachmentService::METADATA_COLUMNS)
            ->find($attachmentId);

        if ($metadata === null) {
            return null;
        }

        if (!$this->access->mayAccess($metadata)) {
            return null;
        }

        return $metadata;
    }

    /**
     * Fehlendes Recht und fehlender Datensatz geben dieselbe Antwort. Ein 403
     * verriete, dass es den Anhang gibt.
     *
     * Die Protokollzeile trägt bewusst keinen Dateinamen: der stammt von der
     * hochladenden Person und hat in einem Protokoll nichts verloren. Neben
     * dieser Stelle lehnt nur GrantController::invoice() Anhänge ab, mit eigenem
     * Event.
     *
     * `entity_type` steht fest auf "unknown" und kommt nicht als Parameter
     * herein: Hier ist der Typ nicht bekannt und soll es auch nicht werden -
     * authorize() gibt für den fehlenden und den verbotenen Anhang dasselbe null
     * zurück, und den Typ eines verbotenen zu nennen verriete, dass es ihn gibt.
     * Den echten Typ trägt nur AttachmentDelivery::vanished(), wo der Anhang zum
     * Zeitpunkt der Prüfung noch zugänglich war.
     */
    private function notFound(Response $response, int $attachmentId): Response
    {
        $this->logger->info('Attachment access denied.', [
            'event' => 'attachment.access.denied',
            'attachment_id' => $attachmentId,
            'entity_type' => 'unknown',
        ]);

        return $this->delivery->notFound($response);
    }
}
