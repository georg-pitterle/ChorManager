<?php

declare(strict_types=1);

namespace App\Controllers\Concerns;

use Psr\Http\Message\ResponseInterface as Response;

/**
 * Die JSON-Antwort der Newsletter-Masken: Körper, Kopfzeile, Statuscode.
 *
 * Warum hier: Die Methode stand wortgleich in NewsletterController und
 * NewsletterTemplateController (Antwort C aus Review-Lauf 98). Umlaute bleiben
 * unverändert (JSON_UNESCAPED_UNICODE), weil die Oberfläche die Meldung
 * unverändert anzeigt.
 *
 * Bewusst nicht die eine JSON-Antwort der ganzen Anwendung: Die Dateiablage
 * (Concerns\FileControllerSupport) wirft bei unkodierbarem Inhalt
 * (JSON_THROW_ON_ERROR), statt leise "false" zu schreiben. Diese beiden Masken
 * verlassen sich auf das weichere Verhalten, und das Zusammenlegen beider Formen
 * wäre eine Verhaltensänderung an fremden Aufrufstellen, nicht eine Doppelung
 * weniger.
 */
trait JsonResponses
{
    /**
     * @param array<string, mixed> $payload
     */
    private function jsonResponse(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_UNICODE));

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }
}
