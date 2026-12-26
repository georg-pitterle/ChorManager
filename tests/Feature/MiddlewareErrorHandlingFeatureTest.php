<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Logging\RequestContext;
use App\Middleware\MailBadgeRefreshMiddleware;
use App\Middleware\MailQueueProcessingMiddleware;
use App\Middleware\NotificationReminderMiddleware;
use App\Middleware\PageViewMiddleware;
use App\Util\Csrf;
use App\Util\UnstorableInput;
use DI\ContainerBuilder;
use Illuminate\Database\QueryException;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

class MiddlewareErrorHandlingFeatureTest extends TestCase
{
    /**
     * Die Middleware ruft `session_start()` selbst auf. Eine bereits offene Sitzung
     * lässt sie in Ruhe - und nur so bleibt der Aufruf unter PHPUnit frei von der
     * Warnung über bereits gesendete Kopfzeilen.
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }

        $_SESSION = [];
    }

    /**
     * Eine Ausnahme aus einer der umschließenden Middlewares darf nicht am
     * Fehler-Handler vorbeilaufen.
     *
     * In Slim heißt zuletzt hinzugefügt zuerst ausgeführt: Der Fehler-Handler fängt
     * nur, was **nach** ihm hinzugefügt wurde. Stand er wie zuvor ganz oben in der
     * Datei, lag er innen - und eine Ausnahme aus der Mailwarteschlange, einer der
     * Erinnerungen, dem Postfach-Zähler, der CsrfMiddleware oder dem
     * Formular-Einschub verließ `$app->handle()` ungefangen. Weder Fehlerseite noch
     * Protokollzeile, sondern ein nackter Abbruch.
     */
    public function testErrorHandlerAlsoCatchesFailuresFromTheOuterMiddlewares(): void
    {
        $response = $this->handleWithFailingOpportunisticMiddleware();

        $this->assertSame(500, $response->getStatusCode());
    }

    /**
     * Umgekehrt bleibt der Fehler-Handler innerhalb der Kopfzeilen-Middleware: Auch
     * eine Fehlerseite trägt CSP und `no-store`, sonst landete ausgerechnet die Seite
     * mit den Fehlerdetails in einem Zwischenspeicher.
     */
    public function testErrorResponseStillCarriesTheSecurityHeaders(): void
    {
        $response = $this->handleWithFailingOpportunisticMiddleware();

        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
    }

    /**
     * Eine Route, die nur POST kennt, per GET aufgerufen: Das ist ein Fehler der
     * aufrufenden Seite, kein Absturz. Bisher stand dafür eine ERROR-Zeile
     * "405 Method Not Allowed" mit vollem Stapelverlauf und ohne `event` im
     * Protokoll - aus der Zeile allein war nicht zu erkennen, dass das Postfach
     * aus der installierten App heraus per GET geöffnet wurde.
     */
    public function testMethodNotAllowedIsLoggedAsWarningWithEventAndAllowedMethods(): void
    {
        $handler = new TestHandler();
        AppFactory::setContainer($this->buildContainer($handler, $this->passThroughMiddleware()));
        $app = AppFactory::create();
        (require dirname(__DIR__) . '/../src/Middleware.php')($app);
        $app->post('/only-post', static function (Request $request, ResponseInterface $response): ResponseInterface {
            return $response;
        });

        $response = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/only-post')
        );

        $this->assertSame(405, $response->getStatusCode());
        $this->assertFalse($handler->hasRecordThatPasses(
            static fn ($record): bool => $record->level->isHigherThan(Level::Warning),
            Level::Error
        ));
        $record = $this->recordWithEvent($handler, 'http.method_not_allowed');
        $this->assertNotNull($record, 'Der 405 braucht ein eigenes Ereignis.');
        $this->assertSame(Level::Warning, $record->level);
        $this->assertSame(['POST'], $record->context['allowed_methods'] ?? null);
        $this->assertSame(405, $record->context['status'] ?? null);
    }

    /**
     * Ein echter Absturz bleibt ERROR, bekommt aber ein `event` und die Ausnahme
     * im Schlüssel `exception` - so verlangt es der Logging-Standard.
     */
    public function testUnhandledExceptionIsLoggedAsErrorWithEventAndException(): void
    {
        $handler = new TestHandler();
        $response = $this->handleWithFailingOpportunisticMiddleware($handler);

        $this->assertSame(500, $response->getStatusCode());
        $record = $this->recordWithEvent($handler, 'app.unhandled_exception');
        $this->assertNotNull($record);
        $this->assertSame(Level::Error, $record->level);
        $this->assertInstanceOf(RuntimeException::class, $record->context['exception'] ?? null);
    }

    /**
     * Ein zu langer Text ist eine Eingabe: 422 mit Meldung und WARNING, ohne den Text im
     * Protokoll. Ein anderer Datenbankfehler bleibt ein Absturz, ebenso derselbe bei GET.
     */
    #[DataProvider('databaseErrorProvider')]
    public function testUnstorableInputIsAnsweredAs422(string $method, int $driverCode, int $status, string $event): void
    {
        $handler = new TestHandler();
        AppFactory::setContainer($this->buildContainer($handler, $this->passThroughMiddleware()));
        $app = AppFactory::create();
        (require dirname(__DIR__) . '/../src/Middleware.php')($app);
        $app->map([$method], '/save', function () use ($driverCode): never {
            $cause = new PDOException('Data too long for column');
            $cause->errorInfo = ['22001', $driverCode, 'Data too long for column'];

            throw new QueryException('default', 'update songs set title = ?', ['Privater Text'], $cause);
        });
        $_SESSION[Csrf::SESSION_KEY] = 'token';
        $request = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost/save')
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withHeader('X-CSRF-Token', 'token');

        $response = $app->handle($request);

        $this->assertSame($status, $response->getStatusCode());
        $record = $this->recordWithEvent($handler, $event);
        $this->assertNotNull($record);
        if ($status === 422) {
            $this->assertSame(Level::Warning, $record->level);
            $this->assertStringNotContainsString('Privater Text', (string) json_encode($record->context));
            $answer = json_decode((string) $response->getBody(), true);
            $this->assertSame(UnstorableInput::MESSAGE, $answer['error']);
        } else {
            $this->assertInstanceOf(QueryException::class, $record->context['exception'] ?? null);
        }
    }

    /** @return iterable<string, array{0: string, 1: int, 2: int, 3: string}> */
    public static function databaseErrorProvider(): iterable
    {
        yield 'Text zu lang' => ['POST', 1406, 422, 'http.unstorable_input'];
        yield 'Zahl zu groß' => ['POST', 1264, 422, 'http.unstorable_input'];
        yield 'kaputte Zeichen' => ['POST', 1366, 422, 'http.unstorable_input'];
        yield 'Tabelle fehlt' => ['POST', 1146, 500, 'app.unhandled_exception'];
        yield 'lesende Anfrage' => ['GET', 1406, 500, 'app.unhandled_exception'];
    }

    /**
     * Jede Middleware, deren Ausnahme eine Fehlerseite bekommen soll, wird vor
     * `addErrorMiddleware()` registriert.
     *
     * Die Reihenfolge lässt sich nicht an einer laufenden Anwendung prüfen: Die
     * äußeren drei - Upload-Zählung, Kopfzeilen, Request-Kontext - hängen bewusst
     * außerhalb, und ob eine davon zu Recht dort steht, entscheidet die Absicht,
     * nicht das Verhalten. Deshalb wacht dieser Test über die Datei selbst.
     *
     * Die Upload-Zählung stand als einzige der inneren Middlewares nach
     * `addErrorMiddleware()` und lag damit außen - eine Ausnahme von dort verließ
     * `$app->handle()` ungefangen, ohne Fehlerseite und ohne Protokollzeile. Dass
     * sie außerhalb der CSRF-Prüfung und aller Controller hängt, verlangt der
     * Kommentar dort zu Recht; außerhalb des Fehler-Handlers muss sie nicht hängen
     * (Review-Lauf 96).
     */
    public function testOnlyTheTwoOutermostMiddlewaresAreRegisteredAfterTheErrorHandler(): void
    {
        $middlewareConfig = file_get_contents(dirname(__DIR__) . '/../src/Middleware.php');
        $this->assertIsString($middlewareConfig);

        $errorHandlerAt = strpos($middlewareConfig, 'addErrorMiddleware(');
        $this->assertIsInt($errorHandlerAt);

        $after = substr($middlewareConfig, $errorHandlerAt);

        preg_match_all('/\$app->add\(([A-Za-z]+Middleware)::class\)/', $after, $matches);
        $this->assertSame(
            ['SecurityHeadersMiddleware', 'RequestContextMiddleware'],
            $matches[1],
            'Nach dem Fehler-Handler dürfen nur die beiden äußeren Middlewares dazukommen; '
            . 'alles andere bekommt bei einer Ausnahme keine Fehlerseite und keine Protokollzeile.'
        );

        $this->assertLessThan(
            $errorHandlerAt,
            strpos($middlewareConfig, '$app->add(UploadFileCountMiddleware::class)'),
            'Die Upload-Zählung gehört vor den Fehler-Handler.'
        );
    }

    private function recordWithEvent(TestHandler $handler, string $event): ?\Monolog\LogRecord
    {
        foreach ($handler->getRecords() as $record) {
            if (($record->context['event'] ?? null) === $event) {
                return $record;
            }
        }

        return null;
    }

    private function passThroughMiddleware(): MiddlewareInterface
    {
        return new class () implements MiddlewareInterface {
            public function process(Request $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request);
            }
        };
    }

    private function handleWithFailingOpportunisticMiddleware(?TestHandler $handler = null): ResponseInterface
    {
        AppFactory::setContainer($this->buildContainer($handler));
        $app = AppFactory::create();

        (require dirname(__DIR__) . '/../src/Middleware.php')($app);
        $app->get('/dashboard', static function (Request $request, ResponseInterface $response): ResponseInterface {
            return $response;
        });

        return $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/dashboard')
        );
    }

    /**
     * Ein Container mit genau dem, was die Registrierung aus `src/Middleware.php`
     * anfasst. An der Stelle der nebenbei laufenden Middlewares - Mailwarteschlange,
     * Erinnerungen, Postfach-Zähler - steht ein Platzhalter, der scheitert: Sie
     * bräuchten sonst Datenbank und Twig, und geprüft wird hier die Reihenfolge der
     * Registrierung, nicht ihre Arbeit.
     */
    private function buildContainer(?TestHandler $handler = null, ?MiddlewareInterface $sideWork = null): ContainerInterface
    {
        $failing = $sideWork ?? new class () implements MiddlewareInterface {
            public function process(Request $request, RequestHandlerInterface $handler): ResponseInterface
            {
                throw new RuntimeException('Nebenbei-Arbeit fehlgeschlagen');
            }
        };

        $logger = new NullLogger();
        if ($handler !== null) {
            $logger = new Logger('test');
            $logger->pushHandler($handler);
        }

        $builder = new ContainerBuilder();
        $builder->addDefinitions([
            LoggerInterface::class => $logger,
            'settings' => ['modules' => ['registration' => false]],
            RequestContext::class => new RequestContext(),
            MailBadgeRefreshMiddleware::class => $failing,
            NotificationReminderMiddleware::class => $failing,
            MailQueueProcessingMiddleware::class => $failing,
            PageViewMiddleware::class => $failing,
        ]);

        return $builder->build();
    }
}
