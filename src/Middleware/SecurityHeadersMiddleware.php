<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\Oidc\OidcEndpoints;
use App\Util\ClientIpResolver;
use App\Util\AppEnvironment;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

class SecurityHeadersMiddleware implements MiddlewareInterface
{
    /** Die cookielose Einbettungsadresse von YouTube, siehe embedsVideo(). */
    public const VIDEO_ORIGIN = 'https://www.youtube-nocookie.com';

    /**
     * @param (\Closure(): list<string>)|null $loginFormTargets Ursprünge der angeschlossenen
     *        OIDC-Anwendungen, siehe OidcRedirectOrigins; null bei ausgeschaltetem Modul.
     *
     * Der Logger ist optional und fällt auf den NullLogger zurück - dieselbe
     * Lösung wie in der CsrfMiddleware. Verdrahtet wird er in Dependencies.php;
     * gebraucht wird er für die eine Zeile, die diese Middleware überhaupt
     * schreibt (siehe `loginFormTargets()`).
     */
    public function __construct(
        private readonly string $officeOrigin = '',
        private readonly ?\Closure $loginFormTargets = null,
        private readonly LoggerInterface $logger = new NullLogger()
    ) {
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        $response = $handler->handle($request);
        $allowsSelfFraming = $this->allowsSelfFraming($request);
        $embedsOffice = $this->embedsOffice($request);
        $embedsVideo = $this->embedsVideo($request);

        $formTargets = $embedsOffice ? [$this->officeOrigin] : $this->loginFormTargets($request);

        $response = $response
            ->withHeader(
                'Content-Security-Policy',
                $this->buildCsp($allowsSelfFraming, $embedsOffice, $formTargets, $embedsVideo)
            )
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', $allowsSelfFraming ? 'SAMEORIGIN' : 'DENY')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            // Trennt die Verbindung zwischen diesem Fenster und dem, das es
            // geöffnet hat, sobald die beiden nicht denselben Ursprung haben. Ein
            // fremdes Fenster kann unsere Seite damit weder auslesen noch über
            // `window.opener` umlenken, und unsere Seite reicht umgekehrt keinen
            // Zugriff nach draußen.
            //
            // Die strenge Fassung gilt überall, und das hängt an einer Bedingung:
            // Keine angeschlossene Anwendung öffnet die Anmeldung in einem Pop-up -
            // dort wäre die Verbindung zum Öffner nötig. So entschieden in der
            // Nacharbeit zu Review-Lauf 75.
            //
            // Im ChorManager selbst hängt nichts daran. Das einzige Fenster, das
            // überhaupt geöffnet wird, ist das Postfach per `target="_blank"`, und
            // es liest seinen Öffner nie. Collabora bleibt unberührt: Es hängt in
            // einem iframe, und auf iframes wirkt diese Kopfzeile nicht - das täte
            // Cross-Origin-Embedder-Policy, und die steht hier bewusst nicht.
            ->withHeader('Cross-Origin-Opener-Policy', 'same-origin')
            // Verbietet, eine einzelne Auslieferung von einem fremden Ursprung aus als
            // Unterressource zu holen - als Bild, Stylesheet, Skript oder Medium.
            //
            // `frame-ancestors 'none'` deckt das nicht ab: Es verbietet, die Seiten
            // einzubetten, nicht aber, eine Datei daraus zu ziehen. Logo, Theme-CSS und
            // die Hilfe-Bilder hingen damit an jeder fremden Seite, die ihre Adresse
            // kannte, und die Hilfe-Bilder sind die einzigen Antworten, die überhaupt
            // eine Aufbewahrungsdauer tragen.
            //
            // Die strenge Fassung gilt überall, und das hängt daran, dass niemand unsere
            // Dateien aus einem fremden Browser-Kontext holt. Geprüft wurden die Wege von
            // außen: Die öffentlichen Dateilinks (`/s/{token}`) sind Navigationen, auf die
            // diese Kopfzeile nicht wirkt; die Kalender-Abos holt eine Kalender-App, also
            // gar kein Browser; Collabora bekommt seine Dateien über WOPI von Server zu
            // Server. Anders als bei `frame-src` braucht es deshalb keine Ausnahme je
            // Pfad - und eine Liste der zu schützenden Pfade wäre ab der nächsten neuen
            // Route still unvollständig.
            //
            // Nicht zu verwechseln mit Cross-Origin-Embedder-Policy: Die steht hier
            // bewusst nicht, sie bräche den Collabora-Rahmen auf /files/{id}/edit.
            //
            // So entschieden in der Nacharbeit zu Review-Lauf 117.
            ->withHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->withHeader(
                'Permissions-Policy',
                'camera=(), microphone=(), geolocation=(), accelerometer=(), gyroscope=(), magnetometer=()'
            );

        // Der Produktivbetrieb wird über AppEnvironment erfragt, nicht selbst aus
        // APP_ENV abgelesen.
        //
        // Hier stand `EnvHelper::read('APP_ENV', 'development') === 'production'`.
        // Das sind zwei Abweichungen von AppEnvironment in einer Zeile: dessen
        // Vorgabe ist "production", und es vergleicht kleingeschrieben. Fehlte die
        // Variable oder stand sie als "Production", hielt sich die Anwendung also
        // für den Produktivbetrieb - Sitzungs-Cookie mit Secure, Fehlerdetails aus -
        // und schickte gleichzeitig kein HSTS. Ausgerechnet die Kopfzeile, die den
        // Zugang auf HTTPS festnagelt, fiel bei einer vergessenen Variablen als
        // erste aus, und von außen sah die Installation aus wie eine, in der alles
        // greift. Dieselbe Umstellung haben RememberLoginService, Mailer und
        // AppUrlResolver bekommen (Nacharbeit zu Review-Lauf 82).
        if ($this->isHttpsRequest($request) && AppEnvironment::isProduction()) {
            $response = $response->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $this->applyCachePolicy($response);
    }

    /**
     * Die Zwischenspeicherung entscheidet die Route, nicht diese Middleware: Wer
     * etwas ausliefert, das zwischengespeichert werden darf, setzt `Cache-Control`
     * selbst (die Hilfe-Bilder mit `private, max-age=86400`, das
     * OIDC-Discovery-Dokument mit `public`). Alles andere -
     * und das ist jede Seite hinter der Anmeldung - bekommt hier `no-store`, damit
     * Mitgliederdaten weder im Verlauf noch in einem Zwischenspeicher liegen
     * bleiben, wenn ein Gerät später jemand anderem gehört.
     */
    private function applyCachePolicy(Response $response): Response
    {
        if ($response->hasHeader('Cache-Control')) {
            return $response;
        }

        return $response
            ->withHeader('Cache-Control', 'no-store, max-age=0')
            ->withHeader('Pragma', 'no-cache');
    }

    /**
     * Die einzige Ausnahme vom vollständigen Framing-Verbot: die Route, die das fertige
     * Mail-HTML eines gespeicherten Newsletters ausliefert. Sie dient als Quelle des
     * eingebetteten Rahmens auf templates/newsletters/preview.twig.
     *
     * Die Anhang-Vorschau stand hier ebenfalls, solange ein PDF im Modal in einem iframe
     * hing. Seit pdf.js die Seiten selbst auf ein Canvas zeichnet, wird dort nichts mehr
     * eingebettet - und eine Lockerung, die niemand nutzt, gehört weg, statt auf den
     * nächsten Umbau zu warten, der sich versehentlich darauf stützt.
     *
     * Jede andere Route bleibt uneingebettet - das ist der wirksamste Schutz gegen
     * Clickjacking.
     */
    private function allowsSelfFraming(Request $request): bool
    {
        return (bool) preg_match('#^/newsletters/\d+/preview-frame$#', $request->getUri()->getPath());
    }

    /**
     * Die Editor-Seite der Dateiablage bettet Collabora ein: Ihr Formular schickt das
     * Zugangstoken per POST in den Rahmen. Nur dort und nur für genau den Ursprung aus
     * OFFICE_SERVER_URL öffnen sich frame-src und form-action.
     */
    private function embedsOffice(Request $request): bool
    {
        return $this->officeOrigin !== ''
            && (bool) preg_match('#^/files/\d+/edit$#', $request->getUri()->getPath());
    }

    /**
     * Die Sponsoring-Übersicht bettet in ihrer Kurzanleitung die Erklärvideos ein,
     * die nicht gelistet auf YouTube liegen. Nur dort öffnet sich frame-src, und nur
     * für die cookielose Adresse.
     *
     * Das ist die eine Ausnahme von "nichts von fremden Servern" (security-baseline.md),
     * und sie ist eng gehalten: Die Seite selbst lädt nichts von dort - der Rahmen
     * entsteht erst, wenn jemand auf "Video laden" klickt (public/js/video-embed.js).
     * Skripte, Bilder und Verbindungen bleiben bei 'self'.
     */
    private function embedsVideo(Request $request): bool
    {
        return rtrim($request->getUri()->getPath(), '/') === '/sponsoring';
    }

    /**
     * Die Anmeldung für eine angeschlossene Anwendung endet mit einer Weiterleitung
     * dorthin: Login-Formular, /oidc/authorize, Rücksprungadresse. Chrome prüft
     * form-action auch auf diese Weiterleitungen, mit 'self' allein blieb das Mitglied
     * nach dem Absenden auf der Login-Seite stehen. Nur dort öffnet sich form-action
     * deshalb für die Ursprünge der eingetragenen Anwendungen.
     *
     * Die Ursprünge stehen in der Datenbank und werden nur für diese eine Seite
     * gelesen, nicht bei jeder Anfrage.
     *
     * @return list<string>
     */
    private function loginFormTargets(Request $request): array
    {
        // Auch die Rückfrage der OIDC-Abmeldung: Ihr Formular endet ebenfalls mit
        // einer Weiterleitung zur angeschlossenen Anwendung.
        $path = $request->getUri()->getPath();
        if ($this->loginFormTargets === null || !in_array($path, ['/login', OidcEndpoints::LOGOUT], true)) {
            return [];
        }

        // Die Abfrage liegt im Antwortweg - der Handler ist hier längst fertig -,
        // und diese Middleware hängt bewusst außerhalb des Fehler-Handlers
        // (src/Middleware.php). Eine Ausnahme von hier verlässt `$app->handle()`
        // ungefangen: keine Fehlerseite, keine einzige Kopfzeile, eine leere
        // Antwort. Und zwar ausgerechnet auf `/login`, der Seite, die jemand als
        // erste aufruft, wenn nichts mehr geht.
        //
        // Ohne die Ursprünge bleibt `form-action 'self'` stehen. Das kostet
        // höchstens die Weiterleitung zu einer angeschlossenen Anwendung - und
        // die ist bei einer Datenbank, die nicht antwortet, ohnehin nicht zu
        // haben. Lautlos geschieht es nicht: Ohne die Zeile sähe man von außen
        // nur eine Anmeldung, die seit irgendwann nicht mehr zu Nextcloud
        // durchreicht.
        try {
            return ($this->loginFormTargets)();
        } catch (Throwable $exception) {
            $this->logger->warning('OIDC origins for the login form are unavailable.', [
                'event' => 'security_headers.oidc_origins.unavailable',
                'exception' => $exception,
            ]);

            return [];
        }
    }

    /**
     * @param list<string> $formTargets
     */
    private function buildCsp(
        bool $allowsSelfFraming,
        bool $embedsOffice,
        array $formTargets,
        bool $embedsVideo = false
    ): string {
        $directives = [
            "default-src 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            $allowsSelfFraming ? "frame-ancestors 'self'" : "frame-ancestors 'none'",
            implode(' ', ["form-action 'self'", ...$formTargets]),
            // 'wasm-unsafe-eval' erlaubt pdf.js das Übersetzen seiner JBIG2-/JPEG2000-Module.
            // Es erlaubt kein eval() für JavaScript, und woher die Bytes stammen dürfen, regeln
            // weiterhin default-src/connect-src 'self' - also nur die eigene Herkunft.
            //
            // Anders als die drei Lockerungen darunter und daneben - Collabora auf
            // /files/{id}/edit, die Videos auf /sponsoring, das Einbetten auf
            // /newsletters/{id}/preview-frame - gilt diese auf jeder Seite, und das bleibt
            // so. Eng ziehen hieße, die Seiten aufzuzählen, auf denen eine Vorschau
            // aufgehen kann; public/js/attachment-preview.js hängt aber in layout.twig und
            // damit überall, und ein Anhang liegt an Terminen, Aufgaben, Liedern, Buchungen,
            // Sponsoren und in der Dateiablage. Die Liste wäre ab der nächsten
            // Vorschau-Stelle still falsch, und der Gewinn bliebe klein - ohne eval() für
            // JavaScript und mit 'self' als einziger Herkunft kann WebAssembly hier nichts
            // holen und nichts abgeben (so entschieden in der Nacharbeit zu Review-Lauf 96).
            "script-src 'self' 'wasm-unsafe-eval'",
            // 'unsafe-inline' bleibt, und das ist eine gemessene Entscheidung, keine
            // Nachlässigkeit. Naheliegend wäre
            // `style-src 'self'; style-src-attr 'unsafe-inline'`: Das ließe die
            // dynamischen CSS-Variablen aus template-hygiene.md weiterlaufen und
            // nähme einem eingeschleusten <style>-Block die Wirkung. TinyMCE hängt
            // seine Gestaltung aber zur Laufzeit als <style> ein, und verschärft
            // bricht genau das: `content_style` landet als <style> im Editor-iframe,
            // und der iframe erbt die Richtlinie der Seite. Abgewiesen stand `body` im
            // Newsletter-Editor auf 16px statt 14px und `.newsletter-lead` nicht mehr
            // auf 600/18px - wer schreibt, sieht dann nicht mehr, wie die Mail
            // aussehen wird, und genau dafür steht `content_style` dort.
            //
            // Bis Dezember 2026 brauchte auch html-midi-player die Ausnahme (Gestaltung
            // als <style> im Shadow-DOM). Der eigene Abspieler (public/js/media-player.js)
            // holt sie aus style.css; übrig bleibt TinyMCE.
            //
            // pdf.js ist nicht betroffen - es nimmt `adoptedStyleSheets`, wenn es sie
            // gibt. Gemessen in Chromium gegen die echten Dateien aus public/vendor,
            // beide Richtlinien gegeneinander (Review-Lauf 61).
            //
            // Der Gewinn wäre ohnehin klein: Ein eingeschleuster <style>-Block kann
            // Seiten verunstalten, aber keine Daten abziehen - dafür sorgen
            // script-src und connect-src 'self'. Vor einer Verschärfung müsste erst
            // `content_style` in eine echte CSS-Datei umziehen.
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "worker-src 'self' blob:",
            "media-src 'self' blob:",
        ];
        if ($embedsOffice) {
            $directives[] = 'frame-src ' . $this->officeOrigin;
        } elseif ($embedsVideo) {
            $directives[] = 'frame-src ' . self::VIDEO_ORIGIN;
        }

        return implode('; ', $directives);
    }

    /**
     * Gefragt wird der Request, nicht `$_SERVER`.
     *
     * Die Angabe stand bis hierher aus dem Superglobal, und das ist prozessweit:
     * Im Testlauf setzt eine Testklasse `HTTPS` und räumt es nicht ab, in einem
     * dauerhaft laufenden SAPI steht dort der Wert der vorherigen Anfrage. Die
     * Middleware antwortete dann für eine Klartext-Anfrage mit HSTS - und war je
     * Anfrage überhaupt nicht prüfbar, weil der Wert nicht am Request hing. Die
     * Serverwerte des Requests tragen dieselbe Angabe, nur eben die dieser einen
     * Anfrage; Slim füllt sie beim Einstieg aus `$_SERVER`.
     *
     * Drei Quellen, und nur die mittlere braucht eine Vertrauensprüfung:
     *
     * - Das Schema der Anfrage ist die Anfrage selbst.
     * - `X-Forwarded-Proto` darf jeder Absender setzen. Hinter einem TLS-beendenden
     *   Proxy ist die Kopfzeile die einzige Quelle für das ursprüngliche Protokoll,
     *   von einem beliebigen Absender ist sie eine Behauptung - sie zählt deshalb
     *   nur, wenn die Gegenstelle als vertrauter Proxy eingetragen ist. Dieselbe
     *   Regel wenden `SessionConfig::shouldUseSecureCookie()` und `AppUrlResolver`
     *   seit längerem an; hier fehlte sie als einzige Stelle. Gelesen wird der
     *   erste Eintrag der Kette - er stammt von der Gegenstelle, die den Proxy
     *   angesprochen hat.
     * - Der Serverwert `HTTPS` kommt vom eigenen Webserver, nicht von außen, und
     *   bleibt deshalb ohne Prüfung gültig.
     */
    private function isHttpsRequest(Request $request): bool
    {
        if (strtolower($request->getUri()->getScheme()) === 'https') {
            return true;
        }

        $serverParams = $request->getServerParams();

        $remoteAddress = trim((string) ($serverParams['REMOTE_ADDR'] ?? ''));
        if ($remoteAddress !== '' && ClientIpResolver::isTrustedProxy($remoteAddress)) {
            $forwardedProto = $request->getHeaderLine('X-Forwarded-Proto');
            $firstProto = strtolower(trim((string) explode(',', $forwardedProto)[0]));
            if ($firstProto === 'https') {
                return true;
            }
        }

        $httpsServerValue = strtolower(trim((string) ($serverParams['HTTPS'] ?? '')));
        return $httpsServerValue !== '' && $httpsServerValue !== 'off';
    }
}
