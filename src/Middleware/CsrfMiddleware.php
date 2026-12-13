<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\RememberLoginRestoreService;
use App\Util\Csrf;
use App\Util\MachineRequestPaths;
use App\Util\RefererTarget;
use App\Util\RequestFormat;
use App\Util\ResponseStorage;
use App\Util\SessionConfig;
use App\Util\SessionExpiredSignal;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Response as SlimResponse;

class CsrfMiddleware implements MiddlewareInterface
{
    private LoggerInterface $logger;

    /**
     * Optional, damit die zahlreichen Tests, die nur die Token-Prüfung brauchen,
     * die Middleware weiter ohne Datenbankdienste bauen können. Verdrahtet wird
     * er in Dependencies.php.
     */
    private ?RememberLoginRestoreService $rememberRestore;

    public function __construct(
        LoggerInterface $logger = new NullLogger(),
        ?RememberLoginRestoreService $rememberRestore = null
    ) {
        $this->logger = $logger;
        $this->rememberRestore = $rememberRestore;
    }

    /**
     * Die Ausnahmepfade werden geprüft, bevor eine Sitzung entsteht.
     *
     * Vorher stand `ensureStarted()` samt `ensureToken()` darüber, und damit
     * legte jede Anfrage an einen Ausnahmepfad eine Sitzung samt CSRF-Token an -
     * für Absender, die beides nie vorzeigen können und auch nicht sollen: Der
     * Noten-Ordner weist sich über Basic-Auth aus, Collabora über sein
     * Zugangstoken, die Mailprovider über Signatur bzw. Ingest-Token, die
     * angeschlossene Anwendung am Token-Endpunkt über Client-Secret und
     * code_verifier. Keiner dieser Controller liest die Sitzung.
     *
     * Für jeden anderen Pfad bleibt es beim bisherigen Ablauf: Die Sitzung
     * entsteht hier, und sie muss es - die Wiederherstellung per Remember-Me
     * weiter unten tauscht die Sitzungskennung, und das geht nur in einer
     * laufenden Sitzung.
     */
    public function process(Request $request, RequestHandler $handler): Response
    {
        if ($this->isExemptPath($request->getUri()->getPath())) {
            return $handler->handle($request);
        }

        SessionConfig::ensureStarted();

        Csrf::ensureToken();

        return $this->withCurrentToken($this->guard($request, $handler));
    }

    /**
     * Nennt der Seite den Token, der nach der Anfrage gilt.
     *
     * Gelesen wird erst nach dem Handler: Die AuthMiddleware stellt eine
     * verfallene Sitzung per Remember-Me innerhalb derselben Anfrage wieder her
     * und dreht dabei den Token. Genau diesen Wechsel bekam eine offene Seite
     * bisher nie mit - ihr nächster POST lief in "Ungültiger CSRF-Token".
     */
    private function withCurrentToken(Response $response): Response
    {
        if (ResponseStorage::mayBeStored($response)) {
            return $response;
        }

        $token = $_SESSION[Csrf::SESSION_KEY] ?? null;
        if (!is_string($token) || $token === '') {
            return $response;
        }

        return $response->withHeader(Csrf::RESPONSE_HEADER, $token);
    }

    private function guard(Request $request, RequestHandler $handler): Response
    {
        $method = strtoupper($request->getMethod());
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $handler->handle($request);
        }

        $parsedBody = $request->getParsedBody();
        $bodyToken = null;
        if (is_array($parsedBody)) {
            $candidate = $parsedBody['_csrf'] ?? null;
            // Ein leeres Feld zählt als "nicht gesendet": sonst verdeckt ein leerer
            // versteckter Eingabewert den ansonsten gültigen Header-Token.
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                $bodyToken = trim((string) $candidate);
            }
        }

        $headerToken = trim($request->getHeaderLine('X-CSRF-Token'));
        $providedToken = $bodyToken ?? ($headerToken !== '' ? $headerToken : null);

        if (Csrf::validate($providedToken)) {
            return $handler->handle($request);
        }

        // Erst ermitteln, ob eine Weiterleitung überhaupt in Frage kommt: Ein Aufruf
        // per `fetch` kann damit nichts anfangen - er folgt ihr, bekommt die
        // Anmeldeseite als HTML mit Status 200 zurück und scheitert erst beim
        // Auswerten, mit einer Meldung, die nichts mit der abgelaufenen Sitzung zu
        // tun hat.
        $expectsJson = RequestFormat::expectsJson($request);

        if (!$expectsJson && isset($_SESSION['user_id']) && $this->isLoginForm($request)) {
            return $this->staleLoginFormResponse();
        }

        $this->logger->warning('CSRF token rejected.', [
            'event' => 'security.csrf.rejected',
            // Token fehlt (Formular ohne Feld, Aufruf ohne Header) oder passt nicht zur
            // Sitzung (veraltet, Sitzung erneuert). Zusammen mit `authenticated` lässt
            // sich so eine verfallene Sitzung von einem veralteten Token trennen.
            'reason' => $providedToken === null ? 'token_missing' : 'token_mismatch',
            'authenticated' => isset($_SESSION['user_id']),
        ]);

        // Ist die Sitzung verfallen, während die Seite offen lag, und ist dieser POST die
        // erste Anfrage danach, landete die Person bisher auf der Anmeldeseite - obwohl sie
        // "Eingeloggt bleiben" gewählt hat und jede Abfrage sie still wieder angemeldet
        // hätte. Deshalb wird die Sitzung hier genauso wiederhergestellt wie in der
        // AuthMiddleware.
        //
        // Angenommen wird der POST trotzdem nicht: Sein Token gehört zur verlorenen
        // Sitzung, und ein Token, der nicht zur Sitzung passt, ist genau das, wogegen die
        // Prüfung schützt. Ein fremder Cross-Site-POST kommt hier ohnehin nicht an - das
        // Remember-Me-Cookie ist SameSite=Lax und fehlt ihm.
        if (!isset($_SESSION['user_id']) && $this->rememberRestore?->restoreFromCookie($request) === true) {
            return $this->renewedSessionResponse($request, $expectsJson);
        }

        // Der häufigste Weg hierher ist kein Angriff, sondern ein Formular, das
        // offen lag, bis die Sitzung ablief: Die neue Sitzung trägt einen neuen
        // Token, der alte im Formular passt nicht mehr. Weil diese Middleware vor
        // der AuthMiddleware prüft, bekam die Person eine weiße Seite mit
        // "Ungültiger CSRF-Token" und verlor ihre Eingaben, statt zur Anmeldung
        // geschickt zu werden.
        //
        // Die Weiterleitung schwächt nichts ab: Ohne Anmeldung wiese die
        // AuthMiddleware die Anfrage ohnehin genau dorthin ab, und eine
        // Fälschung gegen eine nicht angemeldete Sitzung hat kein Ziel. Für
        // JSON-Aufrufe bleibt es beim Fehler - die Oberfläche kann mit einer
        // Weiterleitung nichts anfangen.
        if (!$expectsJson && !isset($_SESSION['user_id'])) {
            return (new SlimResponse())
                ->withHeader('Location', $this->loginLocation($request))
                ->withStatus(302);
        }

        $response = new SlimResponse(403);

        if ($expectsJson) {
            // Derselbe Anlass, derselbe Merker: Ohne Sitzung ist der fehlende
            // Token kein Angriff, sondern eine abgelaufene Sitzung - und dieser
            // Weg ist der häufigere, weil jeder `fetch`-POST die AuthMiddleware
            // gar nicht erst erreicht. Ohne die Markierung hier bliebe deren
            // 401-Antwort auf GET-Aufrufe beschränkt, und die Oberfläche zeigte
            // bei Mitgliederverwaltung, Newsletter und Anmeldungen weiter einen
            // Fehler, der die Ursache verdeckt.
            //
            // Bei angemeldeter Sitzung bleibt es beim schlichten 403: Das ist
            // der Fall, für den die Prüfung da ist, und ein Neuladen würde ihn
            // nur verdecken.
            if (!isset($_SESSION['user_id'])) {
                return SessionExpiredSignal::fill($response);
            }

            $response->getBody()->write((string) json_encode([
                'error' => 'Ungültiger CSRF-Token',
            ]));

            return $response->withHeader('Content-Type', 'application/json');
        }

        $response->getBody()->write('Ungültiger CSRF-Token');
        return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    /**
     * Wohin nach dem Ablauf der Sitzung - mit der Seite als Ziel, auf der das
     * Formular stand. Ohne sicheres Ziel (siehe `RefererTarget`) bleibt es bei der
     * nackten Anmeldeseite.
     */
    private function loginLocation(Request $request): string
    {
        $target = RefererTarget::resolve($request);
        if ($target === null || $target === '/login') {
            return '/login';
        }

        return '/login?redirect=' . rawurlencode($target);
    }

    private function isLoginForm(Request $request): bool
    {
        return rtrim($request->getUri()->getPath(), '/') === '/login';
    }

    /**
     * Antwort auf ein Anmeldeformular, das eine bereits angemeldete Sitzung abschickt.
     *
     * Führt die Weiterleitung nach der Anmeldung auf einen Datei-Download, lädt der
     * Browser keine neue Seite: Das Formular mit dem Token von vor der Anmeldung
     * bleibt stehen, und jeder weitere Klick auf "Anmelden" endete bisher in einer
     * weißen Seite "Ungültiger CSRF-Token" (Log-Analyse 2026-12-03).
     *
     * Abgeschwächt wird damit nichts: Das Formular wird nicht verarbeitet, die
     * Sitzung bleibt, wie sie ist, und das Ziel ist fest. Eine gefälschte Anmeldung
     * gegen eine angemeldete Sitzung erreicht so nur, dass die Person ihr eigenes
     * Dashboard sieht. Das Weiterleitungsziel des Formulars wird bewusst nicht
     * genommen - war es der Download, stünde die Person wieder vor demselben Formular.
     */
    private function staleLoginFormResponse(): Response
    {
        $this->logger->info('Stale sign-in form submitted by a signed-in session.', [
            'event' => 'security.csrf.stale_login_form',
        ]);

        $_SESSION['success'] = 'Du bist bereits angemeldet.';

        return (new SlimResponse())
            ->withHeader('Location', '/dashboard')
            ->withStatus(302);
    }

    /**
     * Antwort auf einen POST, für den die Sitzung eben per Remember-Me wieder
     * aufgebaut wurde.
     *
     * `fetch`-Aufrufe bekommen den neuen Token im Kopf (withCurrentToken) und den
     * Hinweis, es noch einmal zu versuchen; public/js/csrf-token-sync.js wiederholt
     * den Aufruf genau einmal. Ein klassisch abgeschicktes Formular lässt sich
     * nicht still wiederholen - es geht angemeldet zurück auf die Seite, von der es
     * kam, mit der Bitte, noch einmal abzusenden.
     */
    private function renewedSessionResponse(Request $request, bool $expectsJson): Response
    {
        $this->logger->info('Session renewed through remember-me on a POST with a stale token.', [
            'event' => 'security.csrf.session_renewed',
        ]);

        if ($expectsJson) {
            $response = new SlimResponse(403);
            $response->getBody()->write((string) json_encode([
                'error' => 'Die Sitzung wurde erneuert. Bitte noch einmal versuchen.',
            ], JSON_UNESCAPED_UNICODE));

            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withHeader(Csrf::RETRY_HEADER, '1');
        }

        $_SESSION['warning'] = 'Deine Sitzung wurde erneuert. Bitte sende das Formular noch einmal ab.';

        return (new SlimResponse())
            ->withHeader('Location', RefererTarget::resolve($request) ?? '/dashboard')
            ->withStatus(302);
    }

    /**
     * Die Ausnahmen von der Token-Prüfung stehen in `MachineRequestPaths`.
     *
     * Hier standen sie als zwei eigene Konstanten - ganze Pfade und Präfixe -
     * samt der Begründung, warum ein Mailprovider, Collabora, der Noten-Ordner
     * und der Token-Endpunkt des OIDC-Providers keinen Token mitschicken können
     * und auch nicht sollen: Sie alle weisen sich anders aus und lesen die
     * Sitzung nie. Genau dieselbe Eigenschaft entscheidet inzwischen auch
     * darüber, ob eine Anfrage nebenbei erledigte Arbeit auslöst - und zwei
     * Abschriften derselben Liste hießen zwei Stellen, an denen ein neuer
     * Endpunkt in der einen landet und in der anderen vergessen wird.
     */
    private function isExemptPath(string $path): bool
    {
        return MachineRequestPaths::matches($path);
    }
}
