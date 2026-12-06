<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\HtmlFormCsrfInjectorMiddleware;
use App\Util\Csrf;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

class HtmlFormCsrfInjectorMiddlewareFeatureTest extends TestCase
{
    use TestHttpHelpers;


    /**
     * Keine Seite mit Formular, kein Token.
     *
     * `ensureStarted()` stand vor dem Aufruf des Handlers und damit vor jeder
     * Anfrage - auch vor denen, deren Antwort gar keine Seite ist. Weil die
     * CsrfMiddleware ihre Ausnahmepfade seit Lauf 68 vor der Sitzung prüft, wäre
     * diese Zeile die letzte gewesen, die für einen WebDAV-Aufruf oder eine
     * Provider-Rückmeldung noch eine Sitzung angelegt hätte.
     */
    public function testAResponseWithoutAFormCreatesNoTokenAndNoSession(): void
    {
        // Eine laufende Sitzung schließen und ihre Kennung ablegen: Sonst
        // entschiede die Testreihenfolge über `session_status()` - im parallelen
        // Lauf liegen mehrere Testklassen in einem Prozess.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        @session_id('');
        unset($_COOKIE[(string) session_name()]);
        $_SESSION = [];

        $middleware = new HtmlFormCsrfInjectorMiddleware();
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write('<?xml version="1.0"?><multistatus/>');

                return $response->withHeader('Content-Type', 'application/xml; charset=utf-8');
            }
        };

        $middleware->process($this->createStub(ServerRequestInterface::class), $handler);

        $this->assertArrayNotHasKey(Csrf::SESSION_KEY, $_SESSION);
        $this->assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testInjectsCsrfIntoHtmlPostFormsWithoutToken(): void
    {
        $_SESSION = [];

        $middleware = new HtmlFormCsrfInjectorMiddleware();
        $request = $this->createStub(ServerRequestInterface::class);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write('<form action="/profile" method="post"><button>Save</button></form>');
                return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
            }
        };

        $response = $middleware->process($request, $handler);
        $body = (string) $response->getBody();

        $this->assertStringContainsString('name="_csrf"', $body);
        $this->assertStringContainsString((string) $_SESSION[Csrf::SESSION_KEY], $body);
    }

    /**
     * Das Editor-Formular geht an den Office-Server. Unser CSRF-Token hat dort nichts
     * verloren - Formulare mit absoluter Adresse bleiben unangetastet.
     */
    public function testDoesNotSendTokenToFormsWithAbsoluteAction(): void
    {
        $_SESSION = [];

        $middleware = new HtmlFormCsrfInjectorMiddleware();
        $request = $this->createStub(ServerRequestInterface::class);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write(
                    '<form action="https://office.example.test/cool.html?WOPISrc=x" method="post"></form>'
                    . '<form action="//office.example.test/x" method="post"></form>'
                    . '<form action="/profile" method="post"></form>'
                );

                return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
            }
        };

        $body = (string) $middleware->process($request, $handler)->getBody();

        $this->assertSame(1, substr_count($body, 'name="_csrf"'), 'Nur das eigene Formular bekommt das Token.');
        $this->assertStringContainsString('<form action="/profile" method="post"><input type="hidden" name="_csrf"', $body);
    }

    public function testSkipsResponsesWithoutContentTypeInsteadOfBufferingThem(): void
    {
        $_SESSION = [];

        $middleware = new HtmlFormCsrfInjectorMiddleware();
        $request = $this->createStub(ServerRequestInterface::class);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                // Fehlt die Typangabe, ist die Antwort keine gerenderte Seite: Seiten
                // kommen über App\Views\HtmlTwig und weisen sich selbst als text/html
                // aus. Alles ohne Typangabe komplett in den Speicher zu holen, nur um
                // darin nach Formularen zu suchen, wäre reine Verschwendung - auch bei
                // großen Ausgaben, die gar keine Seite sind.
                $response = new Response();
                $response->getBody()->write('<form action="/profile" method="post"><button>Save</button></form>');
                return $response;
            }
        };

        $response = $middleware->process($request, $handler);

        $this->assertStringNotContainsString('name="_csrf"', (string) $response->getBody());
    }

    public function testSkipsDownloadsAnnouncedByContentDisposition(): void
    {
        $_SESSION = [];

        $middleware = new HtmlFormCsrfInjectorMiddleware();
        $request = $this->createStub(ServerRequestInterface::class);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write('<form method="post">Bericht</form>');
                return $response->withHeader('Content-Disposition', 'attachment; filename="report.html"');
            }
        };

        $response = $middleware->process($request, $handler);

        $this->assertStringNotContainsString('name="_csrf"', (string) $response->getBody());
    }

    public function testDoesNotInjectIntoGetFormCarryingADataMethodAttribute(): void
    {
        $_SESSION = [];

        $middleware = new HtmlFormCsrfInjectorMiddleware();
        $request = $this->createStub(ServerRequestInterface::class);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write(
                    '<form action="/search" method="get" data-method="post"><button>Suchen</button></form>'
                );
                return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
            }
        };

        $response = $middleware->process($request, $handler);
        $body = (string) $response->getBody();

        // Ein GET-Formular hängt seine Felder an die URL - ein dort eingefügter Token
        // stünde in Verlauf, Referrer und Zugriffsprotokollen.
        $this->assertStringNotContainsString('name="_csrf"', $body);
    }

    public function testInjectsIntoLargeFormsBeyondThePcreStackLimit(): void
    {
        $_SESSION = [];

        // Grosse Formulare sind in diesem Projekt real: die Rollenverwaltung rendert je
        // Berechtigung einen Kontrollkaestchen-Block in ein einziges Formular und traegt
        // selbst kein `_csrf`-Feld. Ueberschreitet der Formularinhalt die Grenze des
        // PCRE-Stapelspeichers, lieferte der frueher verwendete Ausdruck `null` - die
        // Middleware gab die Antwort unveraendert zurueck und jede Absendung dieses
        // Formulars wurde danach mit 403 abgewiesen.
        $block = '<div class="form-check">'
            . '<input class="form-check-input" type="checkbox" name="can_manage_x" id="x">'
            . '<label class="form-check-label" for="x">Berechtigung</label>'
            . '</div>';
        $largeForm = '<form action="/roles" method="post">'
            . str_repeat($block, 400)
            . '<button>Speichern</button></form>';

        $this->assertGreaterThan(24_576, strlen($largeForm));

        $middleware = new HtmlFormCsrfInjectorMiddleware();
        $request = $this->createStub(ServerRequestInterface::class);
        $handler = new class ($largeForm) implements RequestHandlerInterface {
            public function __construct(private readonly string $markup)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write($this->markup);
                return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
            }
        };

        $response = $middleware->process($request, $handler);
        $body = (string) $response->getBody();

        $this->assertSame(1, substr_count($body, 'name="_csrf"'));
        $this->assertStringContainsString((string) $_SESSION[Csrf::SESSION_KEY], $body);
    }

    public function testDoesNotDuplicateExistingCsrfField(): void
    {
        $_SESSION = [Csrf::SESSION_KEY => bin2hex(random_bytes(32))];

        $middleware = new HtmlFormCsrfInjectorMiddleware();
        $request = $this->createStub(ServerRequestInterface::class);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write(
                    '<form action="/login" method="post"><input type="hidden" name="_csrf" value="abc"></form>'
                );
                return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
            }
        };

        $response = $middleware->process($request, $handler);
        $body = (string) $response->getBody();

        $this->assertSame(1, substr_count($body, 'name="_csrf"'));
    }

    public function testKeepsAnExistingContentLengthInSyncWithTheRewrittenBody(): void
    {
        $_SESSION = [];

        $middleware = new HtmlFormCsrfInjectorMiddleware();
        $request = $this->createStub(ServerRequestInterface::class);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $markup = '<form action="/profile" method="post"><button>Speichern</button></form>';
                $response = new Response();
                $response->getBody()->write($markup);

                return $response
                    ->withHeader('Content-Type', 'text/html; charset=utf-8')
                    ->withHeader('Content-Length', (string) strlen($markup));
            }
        };

        $response = $middleware->process($request, $handler);
        $body = (string) $response->getBody();

        // Das eingefügte Feld verlängert den Rumpf. Bliebe die alte Längenangabe stehen,
        // schnitte der Browser die Seite genau dort ab.
        $this->assertStringContainsString('name="_csrf"', $body);
        $this->assertSame((string) strlen($body), $response->getHeaderLine('Content-Length'));
    }

    public function testLogsWhenTheFormRewriteFails(): void
    {
        $_SESSION = [];

        [$logger, $logHandler] = $this->logger();
        $middleware = new HtmlFormCsrfInjectorMiddleware($logger);
        $request = $this->createStub(ServerRequestInterface::class);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write('<form action="/profile" method="post"><button>Speichern</button></form>');
                return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
            }
        };

        $originalLimit = (string) ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $response = $middleware->process($request, $handler);
        } finally {
            ini_set('pcre.backtrack_limit', $originalLimit);
        }

        // Scheitert der Ausdruck, geht die Antwort ohne Token hinaus und jede Absendung
        // dieses Formulars endet danach mit 403. Ohne Logzeile ist dieser Ausfall von
        // außen nicht von einem echten Angriff zu unterscheiden.
        $this->assertStringNotContainsString('name="_csrf"', (string) $response->getBody());
        $record = $this->recordFor($logHandler, 'security.csrf.form_injection_failed');
        $this->assertNotNull($record);
        $this->assertSame('Backtrack limit exhausted', $record->context['reason'] ?? null);
    }

    /**
     * Eine Antwort, die die Route zum Aufbewahren freigegeben hat, bekommt keinen
     * Token in den Rumpf.
     *
     * Die CsrfMiddleware prüft das seit Lauf 61 für den Antwortkopf
     * (`ResponseStorage::mayBeStored`) - der Einschub hier schreibt denselben
     * Token in den **Rumpf** und war die gefährlichere der beiden Stellen: Ein
     * gemeinsamer Zwischenspeicher darf eine `public`-Antwort dem naechsten
     * Abruf ausliefern, und dann traegt das Formular einer fremden Person den
     * Token einer anderen Sitzung - genau das, wogegen er schützt.
     */
    public function testAResponseThatMayBeStoredGetsNoTokenInItsBody(): void
    {
        foreach (['public, max-age=86400', 'private, max-age=300'] as $cacheControl) {
            $_SESSION = [];

            $middleware = new HtmlFormCsrfInjectorMiddleware();
            $response = $middleware->process(
                $this->createStub(ServerRequestInterface::class),
                $this->formHandler($cacheControl)
            );

            $this->assertStringNotContainsString(
                'name="_csrf"',
                (string) $response->getBody(),
                "Mit `{$cacheControl}` darf kein Token in den Rumpf."
            );
            $this->assertArrayNotHasKey(
                Csrf::SESSION_KEY,
                $_SESSION,
                "Mit `{$cacheControl}` darf auch kein Token entstehen."
            );
        }
    }

    /**
     * Die Gegenrichtung: Was nicht aufbewahrt werden darf, bekommt den Token wie
     * bisher. Das ist der Regelfall - jede Seite hinter der Anmeldung.
     */
    public function testAResponseThatMayNotBeStoredStillGetsItsToken(): void
    {
        foreach (['no-store, max-age=0', 'private, max-age=0'] as $cacheControl) {
            $_SESSION = [];

            $middleware = new HtmlFormCsrfInjectorMiddleware();
            $response = $middleware->process(
                $this->createStub(ServerRequestInterface::class),
                $this->formHandler($cacheControl)
            );

            $this->assertStringContainsString(
                'name="_csrf"',
                (string) $response->getBody(),
                "Mit `{$cacheControl}` fehlt der Token."
            );
        }
    }

    private function formHandler(string $cacheControl): RequestHandlerInterface
    {
        return new class ($cacheControl) implements RequestHandlerInterface {
            public function __construct(private readonly string $cacheControl)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write('<form action="/profile" method="post"><button>Save</button></form>');

                return $response
                    ->withHeader('Content-Type', 'text/html; charset=utf-8')
                    ->withHeader('Cache-Control', $this->cacheControl);
            }
        };
    }
}
