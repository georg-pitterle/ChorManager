<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Util\Csrf;
use App\Util\ResponseStorage;
use App\Util\SessionConfig;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\StreamFactory;

class HtmlFormCsrfInjectorMiddleware implements MiddlewareInterface
{
    private LoggerInterface $logger;

    public function __construct(LoggerInterface $logger = new NullLogger())
    {
        $this->logger = $logger;
    }

    /**
     * Die Sitzung entsteht erst, wenn tatsächlich ein Token gebraucht wird.
     *
     * `ensureStarted()` stand vor dem Aufruf des Handlers und damit vor jeder
     * Anfrage, die diese Middleware durchläuft - auch vor denen, deren Antwort
     * gar keine Seite mit Formular ist. Weil die CsrfMiddleware ihre
     * Ausnahmepfade inzwischen vor der Sitzung prüft, wäre diese Zeile die
     * letzte gewesen, die für einen WebDAV-Aufruf oder eine
     * Provider-Rückmeldung noch eine Sitzungsdatei angelegt hätte.
     */
    public function process(Request $request, RequestHandler $handler): Response
    {
        $response = $handler->handle($request);

        if (!$this->isRewritableHtml($response)) {
            return $response;
        }

        $body = (string) $response->getBody();
        if ($body === '' || stripos($body, '<form') === false) {
            return $response;
        }

        SessionConfig::ensureStarted();

        $token = Csrf::ensureToken();

        // Öffnungsschild und Inhalt werden getrennt erfasst. Der frühere Ausdruck lief
        // mit `(?:(?!<\/form>).)*?` je Zeichen durch eine Vorausschau und sprengte ab
        // rund 24 KB Formularinhalt den PCRE-Stapelspeicher: `preg_replace_callback`
        // lieferte dann `null`, die Antwort ging unverändert hinaus und jede Absendung
        // dieses Formulars wurde anschließend mit 403 abgewiesen - lautlos und nur bei
        // großen Formularen. Die Rollenverwaltung liegt mit knapp 19 KB je Formular
        // dicht unter dieser Grenze und trägt selbst kein `_csrf`-Feld.
        $updatedBody = preg_replace_callback(
            '/(<form\b[^>]*>)(.*?)<\/form>/is',
            static function (array $matches) use ($token): string {
                $openingTag = $matches[1];
                $formContent = $matches[2];

                // Das Leerzeichen vor dem Attributnamen ist Absicht: `\bmethod` würde
                // auch auf `data-method="post"` eines GET-Formulars passen und den
                // Token dort in die URL-Abfragezeichenfolge schreiben. Dasselbe gilt
                // für `data-name="_csrf"`, das sonst eine nötige Einfügung unterdrückt.
                if (!preg_match('/\smethod\s*=\s*(["\'])post\1/i', $openingTag)) {
                    return $matches[0];
                }

                // Formulare an eine fremde Adresse bekommen kein Token: Der Editor der
                // Dateiablage schickt sein Formular an den Office-Server, und unser
                // CSRF-Token hat dort nichts verloren. Eigene Formulare nutzen relative Pfade.
                if (preg_match('/\saction\s*=\s*(["\'])\s*(?:[a-z][a-z0-9+.\-]*:|\/\/)/i', $openingTag)) {
                    return $matches[0];
                }

                if (preg_match('/\sname\s*=\s*(["\'])_csrf\1/i', $formContent)) {
                    return $matches[0];
                }

                // Zusammensetzen statt zweitem `preg_replace`: der Token stünde dort in
                // der Ersetzungszeichenkette, in der `$` und `\` Sonderbedeutung haben.
                return $openingTag
                    . '<input type="hidden" name="_csrf" value="' . $token . '">'
                    . $formContent
                    . '</form>';
            },
            $body
        );

        if ($updatedBody === null) {
            // Ohne diese Zeile ist der Ausfall von außen nicht zu erkennen: Die Antwort
            // geht ohne Token hinaus und jede Absendung des Formulars endet danach mit
            // 403 - ununterscheidbar von einem echten Angriff.
            $this->logger->error('CSRF form injection failed.', [
                'event' => 'security.csrf.form_injection_failed',
                'reason' => preg_last_error_msg(),
            ]);

            return $response;
        }

        if ($updatedBody === $body) {
            return $response;
        }

        $stream = (new StreamFactory())->createStream($updatedBody);
        $response = $response->withBody($stream);

        // Das eingefügte Feld verlängert den Rumpf. Eine bereits gesetzte Längenangabe
        // zeigte danach auf die alte, kürzere Länge - der Browser schnitte die Seite dort ab.
        if ($response->hasHeader('Content-Length')) {
            $response = $response->withHeader('Content-Length', (string) strlen($updatedBody));
        }

        return $response;
    }

    /**
     * Entscheidet, ob der Rumpf überhaupt eingelesen und umgeschrieben werden darf.
     *
     * Verlangt wird eine ausgewiesene HTML-Antwort. Gerenderte Seiten erfüllen das:
     * `App\Views\HtmlTwig` setzt den `Content-Type`, den `Slim\Views\Twig::render()`
     * selbst offen lässt. Früher galt hier eine fehlende Typangabe als "Seite" - dann
     * musste jede untypisierte Antwort vollständig in den Speicher, nur um darin nach
     * Formularen zu suchen, auch große Ausgaben, die gar keine Seite sind.
     *
     * Ausgenommen bleibt jede Auslieferung mit `Content-Disposition`: Dort ist der
     * Rumpf eine Datei zum Herunterladen, auch wenn sie HTML enthält.
     *
     * Und ausgenommen bleibt jede Antwort, die die Route zum Aufbewahren
     * freigegeben hat (`ResponseStorage`). Die CsrfMiddleware prüft das seit
     * Lauf 61 für den Antwortkopf; hier fehlte es, obwohl der Rumpf die
     * gefährlichere Stelle ist - ein aufbewahrtes Formular trägt den Token einer
     * fremden Sitzung auch ohne mitlaufendes Skript. Heute setzt keine
     * HTML-Route eine Dauer; die Prüfung nimmt der nächsten Änderung die Falle
     * weg (Lauf 96).
     */
    private function isRewritableHtml(Response $response): bool
    {
        $contentType = strtolower($response->getHeaderLine('Content-Type'));
        if (!str_contains($contentType, 'text/html')) {
            return false;
        }

        if (ResponseStorage::mayBeStored($response)) {
            return false;
        }

        return !$response->hasHeader('Content-Disposition');
    }
}
