<?php

declare(strict_types=1);

namespace App\Util;

use App\Services\Oidc\OidcEndpoints;

/**
 * Die Pfade, hinter denen keine Person sitzt.
 *
 * Absender ist dort eine Gegenstelle, die sich anders ausweist als über eine
 * Sitzung: der Noten-Ordner über Basic-Auth, Collabora über sein Zugangstoken,
 * die Mailprovider über Signatur beziehungsweise Ingest-Token, die
 * angeschlossene Anwendung am Token-Endpunkt über Client-Secret und
 * `code_verifier`. Keiner der zuständigen Controller liest die Sitzung.
 *
 * Daran hängen zwei Regeln, und beide folgen aus derselben Eigenschaft:
 *
 * - Die CsrfMiddleware nimmt diese Pfade von der Token-Prüfung aus. Ohne das
 *   hätte sie jede Rückmeldung eines Providers, jedes Auflisten eines Ordners
 *   und jede Anmeldung über OIDC mit 403 abgewiesen - für Absender, die einen
 *   Token weder haben noch haben sollen.
 * - Die drei nebenbei erledigten Arbeiten - Mailwarteschlange,
 *   Anmelde-Erinnerung, Benachrichtigungs-Erinnerung - überspringen sie. Ihre
 *   Wartezeit-Prüfung kostet je Anfrage eine Abfrage, und ein einziges
 *   Auflisten des Noten-Ordners fragt viele Pfade nacheinander ab. Keine dieser
 *   Anfragen ist je die, auf die ein Mitglied wartet; die Arbeit holt die
 *   nächste Seite nach, und im reinen Cron-Betrieb ohnehin das Kommando in
 *   `bin/`.
 *
 * Die Liste stand nur in der CsrfMiddleware. Zwei Abschriften hießen zwei
 * Stellen, an denen ein neuer Endpunkt in der einen landet und in der anderen
 * vergessen wird - und das fiele bei der zweiten niemandem auf, weil ein Zuviel
 * an Nebenbei-Arbeit nichts kaputt macht, sondern nur Abfragen kostet.
 * `OpportunisticWorkSkipsMachinePathsFeatureTest` hält beide Seiten zusammen.
 */
final class MachineRequestPaths
{
    /**
     * Ganze Pfade. Verglichen wird auf Gleichheit, nicht auf Präfixe:
     * `/mail/delivery/webhook/x` bleibt damit geschützt, ein angehängter
     * Schrägstrich hebt die Ausnahme aber nicht auf.
     *
     * @var list<string>
     */
    private const PATHS = [
        '/mail/delivery/webhook',
        '/mail/delivery/dsn',
        // Scaleway Topics and Events, ausgewiesen über die SNS-Signatur und das
        // konfigurierte Topic (SnsMessageVerifier).
        '/mail/delivery/scaleway',
        // Der Token-Endpunkt des OIDC-Providers. Absender ist die angeschlossene
        // Anwendung von Server zu Server, kein Browser.
        OidcEndpoints::TOKEN,
    ];

    /**
     * Ganze Bäume. Unter `/webdav` liegt ein Baum aus Projekt-, Lied- und
     * Dateinamen, unter `/wopi` die Sitzungen von Collabora - beide sind nicht
     * aufzuzählen, und schützenswert ist dort nichts.
     *
     * @var list<string>
     */
    private const PREFIXES = [
        '/webdav',
        '/wopi',
    ];

    public static function matches(string $path): bool
    {
        $normalizedPath = rtrim($path, '/');

        if ($normalizedPath === '') {
            return false;
        }

        if (in_array($normalizedPath, self::PATHS, true)) {
            return true;
        }

        foreach (self::PREFIXES as $prefix) {
            if ($normalizedPath === $prefix || str_starts_with($normalizedPath, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}
