<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Attachment;
use App\Util\AttachmentPreview;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * Liefert einen Anhang aus, über den die Zugriffsentscheidung schon gefallen ist.
 *
 * Gemeinsamer Teil von AttachmentController (allgemeiner Weg, Recht je `entity_type`) und
 * GrantController (Rechnungen der Förderübersicht, nur Ausgaben ohne Storno). Die Prüfung,
 * wer was sehen darf, bleibt bei den Aufrufern; hier stehen nur Nachladen des Inhalts,
 * Vorschau-Typprüfung, fehlende Datei und die einheitliche 404.
 */
class AttachmentDelivery
{
    public const NOT_FOUND_TEXT = 'Datei nicht gefunden oder kein Zugriff.';

    public function __construct(
        private readonly AttachmentResponseFactory $responses,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param Attachment $metadata freigegebener Anhang ohne `file_content`
     */
    public function download(Response $response, Attachment $metadata): Response
    {
        $attachment = $this->loadContent($metadata);
        if ($attachment === null) {
            return $this->vanished($response, $metadata);
        }

        try {
            return $this->responses->download($response, $attachment);
        } catch (AttachmentContentMissingException $exception) {
            return $this->contentMissing($response, $exception);
        }
    }

    /**
     * Die Typprüfung steht vor dem Nachladen des Inhalts, nicht danach. Sonst zöge eine
     * abgelehnte Vorschau erst den ganzen BLOB durch den Speicher, um ihn mit 415 zu verwerfen.
     *
     * @param Attachment $metadata freigegebener Anhang ohne `file_content`
     */
    public function preview(Request $request, Response $response, Attachment $metadata): Response
    {
        if (!AttachmentPreview::isInlineServable((string) $metadata->mime_type)) {
            $response->getBody()->write('Dieser Dateityp wird nicht im Browser angezeigt.');

            return $response->withStatus(415)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }

        $attachment = $this->loadContent($metadata);
        if ($attachment === null) {
            return $this->vanished($response, $metadata);
        }

        try {
            return $this->responses->inline($response, $attachment, $request->getHeaderLine('Range'));
        } catch (AttachmentContentMissingException $exception) {
            return $this->contentMissing($response, $exception);
        }
    }

    /**
     * Fehlendes Recht und fehlender Datensatz geben dieselbe Antwort. Ein 403 verriete,
     * dass es den Anhang gibt. Eine abgelehnte Prüfung protokolliert der Aufrufer, der den
     * Grund kennt; einen zwischendurch gelöschten Anhang protokolliert vanished().
     */
    public function notFound(Response $response): Response
    {
        $response->getBody()->write(self::NOT_FOUND_TEXT);

        return $response->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    /**
     * Zwischen Prüfung und Nachladen gelöscht: dieselbe 404 und dieselbe Protokollzeile wie
     * am allgemeinen Anhang-Weg (`attachment.access.denied`), ohne Dateinamen.
     */
    private function vanished(Response $response, Attachment $metadata): Response
    {
        $this->logger->info('Attachment access denied.', [
            'event' => 'attachment.access.denied',
            'attachment_id' => (int) $metadata->id,
            'entity_type' => (string) $metadata->entity_type,
        ]);

        return $this->notFound($response);
    }

    /**
     * Holt denselben Anhang noch einmal, diesmal mit Inhalt. Zwischen der Prüfung und hier
     * kann er gelöscht worden sein - dann gibt es nichts auszuliefern und die Antwort ist
     * dieselbe 404.
     */
    private function loadContent(Attachment $metadata): ?Attachment
    {
        return Attachment::find((int) $metadata->id);
    }

    /**
     * Die Zeile ist da, die Datei auf der Platte nicht - ein Betriebsfehler (Volume nicht
     * eingehängt, Datei von Hand gelöscht), kein Rechtefall. Deshalb eine Warnung mit
     * eigenem Event; nach außen dieselbe 404.
     */
    private function contentMissing(Response $response, AttachmentContentMissingException $exception): Response
    {
        $this->logger->warning('Attachment content missing on disk.', [
            'event' => 'attachment.content.missing',
            'attachment_id' => $exception->attachmentId,
        ]);

        return $this->notFound($response);
    }
}
