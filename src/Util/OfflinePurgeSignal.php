<?php

declare(strict_types=1);

namespace App\Util;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Sagt dem Browser nach einer Abmeldung, dass er gespeichertes Probenmaterial löschen soll.
 *
 * Nur der Server weiß, ob eine Abmeldung wirklich stattfand: Ein Formular auf /logout kann
 * auch eine fremde Seite abschicken, und die Abmeldung über eine angeschlossene Anwendung
 * endet auf deren Seite statt auf unserer. Das Cookie überdauert beides und wirkt auf der
 * nächsten eigenen Seite (public/js/offline-session.js), auch auf der Offline-Seite.
 *
 * Bewusst ohne HttpOnly: Das Skript muss es lesen. Es trägt kein Geheimnis.
 */
final class OfflinePurgeSignal
{
    public const COOKIE_NAME = 'offline_purge';

    private const MAX_AGE_SECONDS = 31536000;

    public static function attach(Request $request, Response $response): Response
    {
        $secure = SessionConfig::shouldUseSecureCookie($request->getServerParams()) ? '; Secure' : '';

        return $response->withAddedHeader(
            'Set-Cookie',
            self::COOKIE_NAME . '=1; Max-Age=' . self::MAX_AGE_SECONDS . '; Path=/; SameSite=Lax' . $secure
        );
    }
}
