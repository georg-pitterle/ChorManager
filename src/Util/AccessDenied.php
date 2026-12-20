<?php

declare(strict_types=1);

namespace App\Util;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Response as SlimResponse;

/**
 * Die Abweisung einer angemeldeten Anfrage, der das Recht fehlt.
 *
 * Zwei Wächter weisen so ab: die RoleMiddleware an 21 Routen und die
 * GrantItemAssignmentMiddleware an der einen Route, deren Rechtekombination sich
 * als Gate nicht ausdrücken lässt. Beide schrieben ihre Antwort selbst -
 * Statuscode, Rumpf, Inhaltstyp und die eine Protokollzeile -, und die zweite
 * Abschrift ließ dabei die JSON-Form weg. Dass das heute niemandem auffällt,
 * liegt allein daran, dass hinter ihr ein klassisch abgeschicktes Formular hängt.
 *
 * Dieselbe Aufteilung wie bei `LoginRedirect`, nur eine Reihe weiter: Dort geht
 * es um die Anfrage ohne Anmeldung, hier um die ohne Recht.
 */
final class AccessDenied
{
    /**
     * Die fertige 403-Antwort, und genau eine Protokollzeile dazu.
     *
     * Benutzerkennung und IP kommen über den Request-Kontext und werden hier
     * nicht wiederholt.
     *
     * @param string $message    Die Meldung für die abgewiesene Person.
     * @param string $permission Der Rechte-Schlüssel, der ins Protokoll geht.
     */
    public static function respond(
        Request $request,
        string $message,
        string $permission,
        LoggerInterface $logger
    ): Response {
        $logger->info('Access denied.', [
            'event' => 'authz.denied',
            'permission' => $permission,
        ]);

        $response = new SlimResponse();

        // Die Oberfläche ruft rechtegeschützte Routen per fetch auf und wertet JSON aus.
        // Als text/plain blieb der eigentliche Grund unsichtbar: newsletters.js prüfte den
        // Inhaltstyp und fiel auf ein pauschales "Speichern fehlgeschlagen." zurück.
        // `error` liest newsletters.js, `message` liest users.js - beide tragen denselben
        // Text, damit kein Aufrufer angepasst werden muss.
        if (RequestFormat::expectsJson($request)) {
            $response->getBody()->write((string) json_encode([
                'error' => $message,
                'message' => $message,
            ]));

            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(403);
        }

        $response->getBody()->write($message);

        // Ohne Zeichensatzangabe zeigt der Browser die Umlaute der Meldung als
        // Ersatzzeichen an - `X-Content-Type-Options: nosniff` verbietet ihm das Raten.
        return $response
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withStatus(403);
    }
}
