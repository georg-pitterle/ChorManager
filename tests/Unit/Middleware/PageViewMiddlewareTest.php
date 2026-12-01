<?php

declare(strict_types=1);

namespace Tests\Unit\Middleware;

use App\Logging\PageViewPseudonym;
use App\Middleware\PageViewMiddleware;
use Carbon\Carbon;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Regel: Protokolliert wird je aufgerufener HTML-Seite genau eine Zeile `page_view` mit
 * dem Routen-Muster statt des echten Pfads und - bei angemeldeten Personen - nur der
 * monatlichen Pseudonym-Kennung, nie der Benutzer-ID.
 *
 * Grund: Diese Zeilen bleiben 25 Monate in Loki. Formularabsendungen, Weiterleitungen,
 * JSON-Abrufe und Downloads sind keine Seitenaufrufe und würden die Zahlen verzerren;
 * echte Pfade enthielten Datensatz-IDs.
 */
final class PageViewMiddlewareTest extends TestCase
{
    private TestHandler $handler;

    protected function setUp(): void
    {
        $this->handler = new TestHandler();
        $_SESSION = [];
        Carbon::setTestNow('2026-12-01 10:00:00');
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        Carbon::setTestNow();
    }

    public function testHtmlPageIsLoggedWithRoutePatternInsteadOfPath(): void
    {
        $this->app()->handle($this->request('GET', '/events/4711'));

        $records = $this->handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame('page_view', $records[0]->context['event']);
        self::assertSame('/events/{id}', $records[0]->context['route']);
        self::assertStringNotContainsString('4711', json_encode($records[0]->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testLoggedInUserIsLoggedOnlyAsPseudonym(): void
    {
        $_SESSION['user_id'] = 4242;

        $this->app()->handle($this->request('GET', '/events/1'));

        $record = $this->handler->getRecords()[0];
        self::assertSame(
            (new PageViewPseudonym('geheim'))->forUser(4242, Carbon::now()),
            $record->context['visitor']
        );
        self::assertStringNotContainsString('4242', json_encode($record->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testAnonymousRequestHasNoVisitor(): void
    {
        $this->app()->handle($this->request('GET', '/events/1'));

        self::assertArrayNotHasKey('visitor', $this->handler->getRecords()[0]->context);
    }

    public function testDurationIsMeasuredFromRequestStartInMilliseconds(): void
    {
        // Gemessen ab REQUEST_TIME_FLOAT, nicht ab dem Eintritt in die Middleware: Sie
        // hängt ganz innen, Sitzungsstart und CSRF-Prüfung davor fehlten sonst.
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            '/events/1',
            ['REQUEST_TIME_FLOAT' => microtime(true) - 0.25]
        );

        $this->app()->handle($request);

        $duration = $this->handler->getRecords()[0]->context['duration_ms'];
        self::assertIsInt($duration);
        self::assertGreaterThanOrEqual(250, $duration);
        self::assertLessThan(5000, $duration);
    }

    public function testWithoutRequestStartNoDurationIsLogged(): void
    {
        $this->app()->handle($this->request('GET', '/events/1'));

        self::assertArrayNotHasKey('duration_ms', $this->handler->getRecords()[0]->context);
    }

    /**
     * @return array<string, array{string, string, array<string, string>}>
     */
    public static function notAPageView(): array
    {
        return [
            'Formular absenden' => ['POST', '/events/1', []],
            'Weiterleitung' => ['GET', '/redirect', []],
            'JSON-Abruf' => ['GET', '/api', []],
            'Fehlerseite' => ['GET', '/broken', []],
            'HTML-Fragment per fetch' => ['GET', '/events/1', ['Sec-Fetch-Dest' => 'empty']],
            'Vorschau im iframe' => ['GET', '/events/1', ['Sec-Fetch-Dest' => 'iframe']],
            'HTML-Fragment per XMLHttpRequest' => ['GET', '/events/1', ['X-Requested-With' => 'XMLHttpRequest']],
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('notAPageView')]
    public function testOnlyHtmlPagesNavigatedToAreLogged(string $method, string $path, array $headers): void
    {
        $request = $this->request($method, $path);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        $this->app()->handle($request);

        self::assertSame([], $this->handler->getRecords());
    }

    public function testBrowserNavigationIsLogged(): void
    {
        $this->app()->handle($this->request('GET', '/events/1')->withHeader('Sec-Fetch-Dest', 'document'));

        self::assertCount(1, $this->handler->getRecords());
    }

    public function testUnknownRouteIsNotLogged(): void
    {
        try {
            $this->app()->handle($this->request('GET', '/gibt-es-nicht'));
        } catch (HttpNotFoundException) {
            // erwartet: ohne Fehler-Middleware fliegt die Ausnahme bis hierher
        }

        self::assertSame([], $this->handler->getRecords());
    }

    private function app(): App
    {
        // Nicht AppFactory::create(): Deren statischen Container setzen andere Testklassen.
        $app = new App(new ResponseFactory());
        $html = static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
            $response->getBody()->write('<p>Seite</p>');

            return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
        };
        $app->map(['GET', 'POST'], '/events/{id}', $html);
        $app->get('/redirect', static fn (ServerRequestInterface $r, ResponseInterface $response) => $response
            ->withStatus(302)->withHeader('Location', '/events/1'));
        $app->get('/api', static fn (ServerRequestInterface $r, ResponseInterface $response) => $response
            ->withHeader('Content-Type', 'application/json'));
        $app->get('/broken', static fn (ServerRequestInterface $r, ResponseInterface $response) => $response
            ->withStatus(500)->withHeader('Content-Type', 'text/html'));

        $app->add(new PageViewMiddleware(
            new Logger('page_view', [$this->handler]),
            new PageViewPseudonym('geheim')
        ));
        $app->addRoutingMiddleware();

        return $app;
    }

    private function request(string $method, string $path): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($method, $path);
    }
}
