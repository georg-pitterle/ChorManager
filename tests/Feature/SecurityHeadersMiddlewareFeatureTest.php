<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\SecurityHeadersMiddleware;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ResponseInterface;

class SecurityHeadersMiddlewareFeatureTest extends TestCase
{
    private ?string $previousAppEnv = null;
    private ?string $previousHttpsServerValue = null;
    private ?string $previousTrustedProxies = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousAppEnv = $_ENV['APP_ENV'] ?? null;
        $this->previousHttpsServerValue = isset($_SERVER['HTTPS']) ? (string) $_SERVER['HTTPS'] : null;
        $this->previousTrustedProxies = isset($_ENV['TRUSTED_PROXIES'])
            ? (string) $_ENV['TRUSTED_PROXIES']
            : null;

        // Keine vertrauten Proxies, solange ein Test nichts anderes sagt. Der Wert ist
        // prozessweit, und ein paralleler Lauf setzt die Reihenfolge der Testklassen
        // nicht fest - geerbt wird hier nichts.
        unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
    }

    protected function tearDown(): void
    {
        if ($this->previousAppEnv === null) {
            unset($_ENV['APP_ENV']);
        } else {
            $_ENV['APP_ENV'] = $this->previousAppEnv;
        }

        if ($this->previousHttpsServerValue === null) {
            unset($_SERVER['HTTPS']);
        } else {
            $_SERVER['HTTPS'] = $this->previousHttpsServerValue;
        }

        if ($this->previousTrustedProxies === null) {
            unset($_ENV['TRUSTED_PROXIES']);
        } else {
            $_ENV['TRUSTED_PROXIES'] = $this->previousTrustedProxies;
        }
        unset($_SERVER['TRUSTED_PROXIES']);

        parent::tearDown();
    }

    /**
     * Eine Kopfzeile der Antwort zu einem Pfad.
     */
    private function headerFor(SecurityHeadersMiddleware $middleware, string $path, string $header): string
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost' . $path);
        $response = $middleware->process($request, new class () implements RequestHandlerInterface {
            public function handle(Request $request): ResponseInterface
            {
                return new Response();
            }
        });

        return $response->getHeaderLine($header);
    }

    /**
     * Die strenge Fassung der Cross-Origin-Opener-Policy, auf jeder Seite.
     *
     * Sie trennt die Verbindung zwischen einem Fenster und dem, das es geöffnet
     * hat, sobald beide nicht denselben Ursprung haben. Damit kann ein fremdes
     * Fenster weder auf unsere Seite zugreifen noch sie über `window.opener`
     * umlenken, und unsere Seite reicht umgekehrt keinen Zugriff nach draußen.
     *
     * Dass sie überall gelten darf, hängt an einer Bedingung: Keine
     * angeschlossene Anwendung darf die Anmeldung in einem Pop-up öffnen - dort
     * wäre die Verbindung zum Öffner nötig. Das hat der Entwickler für diese
     * Installation entschieden. Im ChorManager selbst hängt nichts daran: Das
     * einzige Fenster, das überhaupt geöffnet wird, ist das Postfach per
     * `target="_blank"`, und das liest seinen Öffner nie. Collabora bleibt
     * unberührt, es hängt in einem iframe, und darauf wirkt diese Kopfzeile nicht.
     */
    public function testEveryPageSeversTheConnectionToAnOpeningWindow(): void
    {
        $middleware = new SecurityHeadersMiddleware();

        foreach (['/login', '/dashboard', '/profile', '/files/12/edit', '/newsletters/7/preview-frame'] as $path) {
            $this->assertSame(
                'same-origin',
                $this->headerFor($middleware, $path, 'Cross-Origin-Opener-Policy'),
                $path
            );
        }
    }

    /**
     * Keine fremde Seite bindet unsere Auslieferungen als Unterressource ein.
     *
     * `frame-ancestors 'none'` verbietet schon, die Seiten einzubetten - für eine
     * einzelne Auslieferung gilt das aber nicht: Logo, Theme-CSS und die
     * Hilfe-Bilder konnte eine fremde Seite bis hierher als `<img>` oder
     * `<link>` ziehen. Diese Kopfzeile schiebt dem einen Riegel vor, und zwar
     * für jede Antwort - eine Liste der zu schützenden Pfade wäre ab der
     * nächsten neuen Route still unvollständig.
     *
     * Dass sie überall gelten darf, hängt daran, dass niemand unsere Dateien
     * aus einem fremden Browser-Kontext holt. Geprüft wurden die Wege, die von
     * außen erreichbar sind: Die Token-Routen (öffentliche Dateilinks,
     * Kalender-Abos) sind Navigationen oder werden von Kalender-Apps geholt,
     * und auf beides wirkt die Kopfzeile nicht. Collabora holt seine Dateien
     * über WOPI von Server zu Server, nicht aus dem Browser. So entschieden in
     * der Nacharbeit zu Review-Lauf 117.
     */
    public function testNoForeignPageMayEmbedOurResources(): void
    {
        $middleware = new SecurityHeadersMiddleware();

        $paths = [
            '/login',
            '/dashboard',
            '/logo',
            '/theme.css',
            '/help/images/dashboard.png',
            '/s/' . str_repeat('a', 32),
            '/files/12/edit',
            '/newsletters/7/preview-frame',
            '/sponsoring',
        ];

        foreach ($paths as $path) {
            $this->assertSame(
                'same-origin',
                $this->headerFor($middleware, $path, 'Cross-Origin-Resource-Policy'),
                $path
            );
        }
    }

    private function cspFor(SecurityHeadersMiddleware $middleware, string $path): string
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost' . $path);
        $response = $middleware->process($request, new class () implements RequestHandlerInterface {
            public function handle(Request $request): ResponseInterface
            {
                return new Response();
            }
        });

        return $response->getHeaderLine('Content-Security-Policy');
    }

    /**
     * Die Erklärvideos zum Sponsoring liegen nicht gelistet auf YouTube und werden auf
     * der Sponsoring-Übersicht eingebettet - erst nach einem Klick, und nur von der
     * cookielosen Adresse. Nur diese eine Seite darf den Rahmen laden.
     */
    public function testOnlyTheSponsoringOverviewMayFrameTheVideoHost(): void
    {
        $middleware = new SecurityHeadersMiddleware();

        $this->assertStringContainsString(
            'frame-src https://www.youtube-nocookie.com',
            $this->cspFor($middleware, '/sponsoring')
        );
        foreach (['/sponsoring/sponsors', '/sponsoring/sponsors/3', '/dashboard', '/help/sponsoring'] as $path) {
            $this->assertStringNotContainsString('frame-src', $this->cspFor($middleware, $path), $path);
        }
        // Skripte kommen weiterhin nur von der eigenen Herkunft.
        $this->assertStringContainsString("script-src 'self' 'wasm-unsafe-eval'", $this->cspFor($middleware, '/sponsoring'));
    }

    /**
     * Die Editor-Seite der Dateiablage schickt das Zugangstoken per Formular in einen
     * Collabora-Rahmen. Nur dort und nur für genau diesen Ursprung öffnet sich die CSP.
     */
    public function testOfficeEditorPageMayFrameAndPostToOfficeServerOnly(): void
    {
        $middleware = new SecurityHeadersMiddleware('https://office.example.test');

        $csp = $this->cspFor($middleware, '/files/12/edit');
        $this->assertStringContainsString('frame-src https://office.example.test', $csp);
        $this->assertStringContainsString("form-action 'self' https://office.example.test", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);

        foreach (['/files/12', '/files/12/edit/x', '/files/folders/3', '/dashboard'] as $path) {
            $this->assertStringNotContainsString('office.example.test', $this->cspFor($middleware, $path), $path);
        }
        $this->assertStringNotContainsString('frame-src', $this->cspFor(new SecurityHeadersMiddleware(), '/files/12/edit'));
    }

    /**
     * Die Anmeldung für eine angeschlossene Anwendung endet mit einer Weiterleitung
     * dorthin. Chrome prüft form-action auch auf die Weiterleitungen nach dem Absenden
     * des Login-Formulars: Stand dort nur 'self', blieb das Mitglied nach der Anmeldung
     * auf der Login-Seite stehen, und erst ein zweiter Versuch führte zu Nextcloud.
     */
    public function testLoginPageMayHandOverToRegisteredOidcClientsOnly(): void
    {
        $middleware = new SecurityHeadersMiddleware('', static fn (): array => ['https://cloud.example.org']);

        $this->assertStringContainsString(
            "form-action 'self' https://cloud.example.org;",
            $this->cspFor($middleware, '/login')
        );

        foreach (['/dashboard', '/login/x', '/files/12/edit', '/profile'] as $path) {
            $this->assertStringNotContainsString('cloud.example.org', $this->cspFor($middleware, $path), $path);
        }
    }

    public function testLoginPageWithoutOidcClientsKeepsSelfOnlyFormAction(): void
    {
        $this->assertStringContainsString("form-action 'self';", $this->cspFor(new SecurityHeadersMiddleware(), '/login'));
        $this->assertStringContainsString(
            "form-action 'self';",
            $this->cspFor(new SecurityHeadersMiddleware('', static fn (): array => []), '/login')
        );
    }

    /**
     * Die Ursprünge kommen aus der Datenbank. Gefragt wird nur für die Login-Seite,
     * nicht bei jeder Anfrage.
     */
    public function testOidcOriginsAreOnlyLookedUpForTheLoginPage(): void
    {
        $calls = 0;
        $middleware = new SecurityHeadersMiddleware('', static function () use (&$calls): array {
            $calls++;

            return ['https://cloud.example.org'];
        });

        $this->cspFor($middleware, '/dashboard');
        $this->cspFor($middleware, '/events');
        $this->assertSame(0, $calls);

        $this->cspFor($middleware, '/login');
        $this->assertSame(1, $calls);
    }

    /**
     * Eine nicht erreichbare Datenbank darf die Kopfzeilen nicht mitnehmen.
     *
     * Die Ursprünge der angeschlossenen Anwendungen stehen in der Datenbank und
     * werden im Antwortweg gelesen - also nachdem der Handler fertig ist. Diese
     * Middleware hängt aber bewusst **außerhalb** des Fehler-Handlers
     * (src/Middleware.php): Eine Ausnahme von hier verlässt `$app->handle()`
     * ungefangen, und übrig bleibt eine leere Antwort ohne Fehlerseite und ohne
     * eine einzige Kopfzeile. Ausgerechnet auf `/login`, der Seite, die jemand
     * als erste aufruft, wenn nichts mehr geht.
     *
     * Ohne die Ursprünge bleibt `form-action 'self'` stehen. Das kostet
     * höchstens die Weiterleitung zu einer angeschlossenen Anwendung - und die
     * ist bei einer Datenbank, die nicht antwortet, ohnehin nicht zu haben.
     */
    public function testADatabaseOutageWhileReadingOidcOriginsStillSendsTheHeaders(): void
    {
        $logHandler = new TestHandler();
        $middleware = new SecurityHeadersMiddleware(
            '',
            static function (): array {
                throw new RuntimeException('SQLSTATE[HY000] [2002] Connection refused');
            },
            new Logger('test', [$logHandler])
        );

        $csp = $this->cspFor($middleware, '/login');

        $this->assertStringContainsString("form-action 'self';", $csp);
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertSame(
            'DENY',
            $this->headerFor($middleware, '/login', 'X-Frame-Options')
        );

        $records = $logHandler->getRecords();
        $this->assertCount(2, $records);
        $this->assertSame('warning', strtolower($records[0]->level->getName()));
        $this->assertSame('security_headers.oidc_origins.unavailable', $records[0]->context['event']);
        $this->assertArrayHasKey('exception', $records[0]->context);
    }

    public function testAddsSecurityHeadersToResponse(): void
    {
        $middleware = new SecurityHeadersMiddleware();
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/dashboard');

        $response = $middleware->process($request, new class () implements RequestHandlerInterface {
            public function handle(Request $request): ResponseInterface
            {
                return new Response();
            }
        });

        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
        $this->assertSame('strict-origin-when-cross-origin', $response->getHeaderLine('Referrer-Policy'));
        $this->assertNotSame('', $response->getHeaderLine('Content-Security-Policy'));
        $this->assertStringContainsString("script-src 'self'", $response->getHeaderLine('Content-Security-Policy'));
        $this->assertStringContainsString(
            "frame-ancestors 'none'",
            $response->getHeaderLine('Content-Security-Policy')
        );
    }

    /**
     * Einzige Ausnahme vom vollständigen Framing-Verbot: die Route, die das fertige Mail-HTML
     * eines gespeicherten Newsletters ausliefert. Sie dient als Quelle des eingebetteten Rahmens
     * auf templates/newsletters/preview.twig und muss deshalb in ein Frame der eigenen
     * Anwendung eingebettet werden dürfen.
     */
    public function testAllowsSameOriginFramingOnlyForNewsletterPreviewFrame(): void
    {
        $middleware = new SecurityHeadersMiddleware();
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            'http://localhost/newsletters/7/preview-frame'
        );

        $response = $middleware->process($request, new class () implements RequestHandlerInterface {
            public function handle(Request $request): ResponseInterface
            {
                return new Response();
            }
        });

        $this->assertSame('SAMEORIGIN', $response->getHeaderLine('X-Frame-Options'));
        $this->assertStringContainsString(
            "frame-ancestors 'self'",
            $response->getHeaderLine('Content-Security-Policy')
        );
    }

    /**
     * Regressionsschutz: Eine benachbarte, aber nicht identische Route bleibt vollständig
     * uneingebettet - die Ausnahme darf nicht über ein zu weites Muster streuen.
     */
    public function testDoesNotRelaxFramingForUnrelatedNewsletterRoutes(): void
    {
        $middleware = new SecurityHeadersMiddleware();
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            'http://localhost/newsletters/7/preview'
        );

        $response = $middleware->process($request, new class () implements RequestHandlerInterface {
            public function handle(Request $request): ResponseInterface
            {
                return new Response();
            }
        });

        $this->assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
        $this->assertStringContainsString(
            "frame-ancestors 'none'",
            $response->getHeaderLine('Content-Security-Policy')
        );
    }

    public function testMarksResponsesWithoutOwnCachePolicyAsNoStore(): void
    {
        $middleware = new SecurityHeadersMiddleware();
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/users');

        $response = $middleware->process($request, new class () implements RequestHandlerInterface {
            public function handle(Request $request): ResponseInterface
            {
                return new Response();
            }
        });

        $this->assertSame('no-store, max-age=0', $response->getHeaderLine('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeaderLine('Pragma'));
    }

    public function testKeepsCachePolicyDeclaredByTheRoute(): void
    {
        $middleware = new SecurityHeadersMiddleware();
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/help/attachment.png');

        $response = $middleware->process($request, new class () implements RequestHandlerInterface {
            public function handle(Request $request): ResponseInterface
            {
                return (new Response())->withHeader('Cache-Control', 'public, max-age=86400');
            }
        });

        // Wer etwas ausliefert, das zwischengespeichert werden darf, entscheidet das
        // selbst - die Middleware überschreibt diese Entscheidung nicht.
        $this->assertSame('public, max-age=86400', $response->getHeaderLine('Cache-Control'));
        $this->assertFalse($response->hasHeader('Pragma'));
    }

    /**
     * @param array<string, string> $serverParams
     * @param array<string, string> $headers
     */
    private function hstsFor(string $uri, array $serverParams = [], array $headers = []): string
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', $uri, $serverParams);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        $middleware = new SecurityHeadersMiddleware();
        $response = $middleware->process($request, new class () implements RequestHandlerInterface {
            public function handle(Request $request): ResponseInterface
            {
                return new Response();
            }
        });

        return $response->getHeaderLine('Strict-Transport-Security');
    }

    public function testSendsHstsForTlsRequestsInProduction(): void
    {
        $_ENV['APP_ENV'] = 'production';

        $this->assertStringContainsString('max-age=31536000', $this->hstsFor('https://localhost/dashboard'));
        $this->assertStringContainsString(
            'max-age=31536000',
            $this->hstsFor('http://localhost/dashboard', ['HTTPS' => 'on'])
        );
    }

    /**
     * Regressionsschutz: Die Middleware entscheidet anhand des Requests, nicht anhand
     * von `$_SERVER`.
     *
     * `$_SERVER` ist prozessweit. Im Testlauf setzt eine andere Testklasse den Wert und
     * räumt ihn nicht ab, und in einem dauerhaft laufenden SAPI steht dort der Wert der
     * vorherigen Anfrage - die Middleware antwortete dann für eine Klartext-Anfrage mit
     * HSTS und war je Anfrage gar nicht prüfbar. Die Serverwerte des Requests tragen
     * dieselbe Angabe, nur eben die dieser einen Anfrage.
     */
    public function testHstsIgnoresTheServerSuperglobalAndFollowsTheRequest(): void
    {
        $_ENV['APP_ENV'] = 'production';
        $_SERVER['HTTPS'] = 'on';

        $this->assertSame('', $this->hstsFor('http://localhost/dashboard'));
        $this->assertSame('', $this->hstsFor('http://localhost/dashboard', ['HTTPS' => 'off']));
    }

    public function testDevelopmentInstallationSendsNoHsts(): void
    {
        $_ENV['APP_ENV'] = 'development';

        $this->assertSame('', $this->hstsFor('https://localhost/dashboard'));
    }

    /**
     * Eine fehlende Variable gilt als Produktivbetrieb.
     *
     * Hier stand `EnvHelper::read('APP_ENV', 'development') === 'production'`, und
     * damit war eine vergessene Variable eine Entwicklungsinstallation - während
     * `AppEnvironment` dieselbe Installation als Produktivbetrieb behandelte und
     * das Sitzungs-Cookie mit Secure ausgab. HSTS fiel also genau dort aus, wo die
     * Anwendung sich sonst schon schützte, und von außen sah es aus wie eine
     * Installation, in der alles greift.
     *
     * Geleert wird die Variable in allen drei Quellen, die EnvHelper abfragt:
     * `$_ENV`, `$_SERVER` und die Prozessumgebung. Ein `unset()` auf `$_ENV`
     * allein ließe den Wert aus tests/bootstrap.php durch, und der Test wäre
     * grün, ohne die Lage überhaupt hergestellt zu haben.
     */
    public function testMissingAppEnvCountsAsProductionAndSendsHsts(): void
    {
        $previousServerValue = $_SERVER['APP_ENV'] ?? null;

        unset($_ENV['APP_ENV'], $_SERVER['APP_ENV']);
        putenv('APP_ENV');

        try {
            $this->assertStringContainsString(
                'max-age=31536000',
                $this->hstsFor('https://localhost/dashboard')
            );
        } finally {
            if ($previousServerValue === null) {
                unset($_SERVER['APP_ENV']);
            } else {
                $_SERVER['APP_ENV'] = $previousServerValue;
            }

            // APP_ENV bleibt nicht leer zurück: daran hängt der abgesenkte
            // bcrypt-Aufwand in App\Util\PasswordHasher, und ein Testlauf ohne
            // diese Kennzeichnung hasht ab hier wieder mit vollem Aufwand.
            $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'test';
            putenv('APP_ENV=test');
        }
    }

    /**
     * Groß geschrieben ist dieselbe Umgebung.
     *
     * Der frühere Vergleich war buchstabengenau, `AppEnvironment` vergleicht
     * kleingeschrieben. "Production" in der Konfiguration hieß damit: Secure-Flag
     * ja, HSTS nein - ein Tippfehler mit nur einer Hälfte Wirkung.
     */
    public function testAppEnvIsComparedWithoutRegardToCase(): void
    {
        $_ENV['APP_ENV'] = 'Production';

        $this->assertStringContainsString(
            'max-age=31536000',
            $this->hstsFor('https://localhost/dashboard')
        );
    }

    /**
     * `X-Forwarded-Proto` zählt nur hinter einem vertrauten Proxy.
     *
     * Die Kopfzeile darf jeder Absender selbst setzen. Hinter einem TLS-beendenden
     * Proxy ist sie die einzige Quelle für das Protokoll der ursprünglichen Anfrage,
     * von einem beliebigen Absender ist sie eine Behauptung - und dieselbe Regel
     * wenden `SessionConfig::shouldUseSecureCookie()` und `AppUrlResolver` seit
     * längerem an. Hier fehlte sie als einzige Stelle.
     */
    public function testForwardedProtocolCountsOnlyBehindATrustedProxy(): void
    {
        $_ENV['APP_ENV'] = 'production';

        $this->assertSame(
            '',
            $this->hstsFor(
                'http://localhost/dashboard',
                ['REMOTE_ADDR' => '10.0.0.10'],
                ['X-Forwarded-Proto' => 'https']
            )
        );

        $_ENV['TRUSTED_PROXIES'] = '10.0.0.10';

        $this->assertStringContainsString(
            'max-age=31536000',
            $this->hstsFor(
                'http://localhost/dashboard',
                ['REMOTE_ADDR' => '10.0.0.10'],
                ['X-Forwarded-Proto' => 'https']
            )
        );
    }

    /**
     * Von der Kette zählt der erste Eintrag - er stammt von der Gegenstelle, die den
     * Proxy angesprochen hat. Dieselbe Richtung wie in `SessionConfig` und
     * `AppUrlResolver`.
     */
    public function testForwardedProtocolChainIsReadFromItsFirstEntry(): void
    {
        $_ENV['APP_ENV'] = 'production';
        $_ENV['TRUSTED_PROXIES'] = '10.0.0.0/24';

        $this->assertStringContainsString(
            'max-age=31536000',
            $this->hstsFor(
                'http://localhost/dashboard',
                ['REMOTE_ADDR' => '10.0.0.7'],
                ['X-Forwarded-Proto' => 'https, http']
            )
        );

        $this->assertSame(
            '',
            $this->hstsFor(
                'http://localhost/dashboard',
                ['REMOTE_ADDR' => '10.0.0.7'],
                ['X-Forwarded-Proto' => 'http, https']
            )
        );
    }

    /**
     * Der Serverwert `HTTPS` bleibt ohne Proxy-Prüfung gültig: Ihn setzt der
     * Webserver selbst, kein Absender von außen.
     */
    public function testServerSideHttpsValueStaysValidWithoutATrustedProxy(): void
    {
        $_ENV['APP_ENV'] = 'production';

        $this->assertStringContainsString(
            'max-age=31536000',
            $this->hstsFor('http://localhost/dashboard', ['HTTPS' => 'on', 'REMOTE_ADDR' => '10.0.0.10'])
        );
    }

    /**
     * `style-src` behält sein `'unsafe-inline'`, und dieser Test ist der Grund,
     * warum das nicht beim nächsten Aufräumen verschwindet.
     *
     * Naheliegend wäre `style-src 'self'; style-src-attr 'unsafe-inline'` - die
     * dynamischen CSS-Variablen aus template-hygiene.md liefen weiter, ein
     * eingeschleuster `<style>`-Block verlöre seine Wirkung. TinyMCE hängt seine
     * Gestaltung aber zur Laufzeit als `<style>` ein und bricht dabei: Es schiebt
     * `content_style` in den Editor-iframe, der die Richtlinie der Seite erbt
     * (Newsletter-Editor stand danach auf 16px statt 14px, `.newsletter-lead`
     * nicht mehr auf 600/18px). Der frühere html-midi-player brauchte die
     * Ausnahme ebenfalls; der eigene Abspieler holt seine Gestaltung aus style.css.
     *
     * Das sieht diese Suite nicht: Sie prüft keinen Browser, und der Ausfall ist
     * rein sichtbar. Ohne diesen Test bleibt die Verschärfung grün und der Bruch
     * fällt erst jemandem auf, der einen Newsletter schreibt. Gemessen wurde es
     * in Chromium gegen die echten
     * Dateien aus public/vendor (Review-Lauf 61); die Begründung steht
     * ausführlich an der Richtlinie selbst.
     */
    public function testStyleSrcKeepsUnsafeInlineForRuntimeInjectedStyleElements(): void
    {
        $csp = $this->cspFor(new SecurityHeadersMiddleware(), '/dashboard');

        $this->assertStringContainsString(
            "style-src 'self' 'unsafe-inline'",
            $csp,
            "TinyMCEs content_style hängt <style> zur Laufzeit ein. "
            . 'Ohne unsafe-inline verliert der Newsletter-Editor seine '
            . 'Gestaltung - siehe die Begründung an buildCsp(). Vorher umbauen, dann verschärfen.'
        );

        // Die getrennte Form ist genau die verworfene Variante: Sie lässt
        // style-Attribute zu und weist <style>-Elemente ab.
        $this->assertStringNotContainsString('style-src-attr', $csp);
    }
}
