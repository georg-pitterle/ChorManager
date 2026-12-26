<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\MailBadgeRefreshMiddleware;
use App\Middleware\MailQueueProcessingMiddleware;
use App\Middleware\NotificationReminderMiddleware;
use App\Middleware\RegistrationReminderMiddleware;
use App\Util\Csrf;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Slim\App;
use Slim\Factory\AppFactory;
use Tests\Support\TestContainer;

/**
 * Die Schutzschichten hängen wirklich vor der Anwendung.
 *
 * Jede einzelne ist für sich geprüft. Ob `Middleware.php` sie auch einbaut, stand bisher nur
 * als Textsuche da: Ohne CsrfMiddleware blieb die ganze Suite grün.
 */
final class MiddlewarePipelineFeatureTest extends TestCase
{
    use RendersRealPages;

    /** @var list<string> */
    private array $ran = [];

    private function app(): App
    {
        foreach (
            [
                MailQueueProcessingMiddleware::class,
                NotificationReminderMiddleware::class,
                RegistrationReminderMiddleware::class,
                MailBadgeRefreshMiddleware::class,
            ] as $class
        ) {
            $this->container->set($class, $this->recorder($class));
        }
        $this->container->set(LoggerInterface::class, new NullLogger());

        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        $_SESSION = [];
        $app = AppFactory::create(container: $this->container);
        (require dirname(__DIR__, 2) . '/src/Middleware.php')($app);

        return $app;
    }

    private function recorder(string $class): MiddlewareInterface
    {
        return new class (function () use ($class): void {
            $this->ran[] = $class;
        }) implements MiddlewareInterface {
            public function __construct(private readonly \Closure $record)
            {
            }

            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                ($this->record)();

                return $handler->handle($request);
            }
        };
    }

    public function testAPostWithoutAValidTokenNeverReachesTheAction(): void
    {
        $app = $this->app();
        $reached = 0;
        // Nicht `static`: Slim bindet die Aktion an den Container.
        $app->post('/probe', function ($request, ResponseInterface $response) use (&$reached): ResponseInterface {
            $reached++;

            return $response;
        });
        $token = bin2hex(random_bytes(32));
        $_SESSION = ['user_id' => 7, Csrf::SESSION_KEY => $token];

        $this->assertSame(403, $app->handle($this->makeRequest('POST', '/probe', ['x' => '1']))->getStatusCode());
        $this->assertSame(0, $reached);

        $this->assertSame(200, $app->handle($this->makeRequest('POST', '/probe', ['_csrf' => $token]))->getStatusCode());
        $this->assertSame(1, $reached);
    }

    /** Ohne eigenen Cron-Lauf ist die Anfrage der einzige Anstoß für Mails und Erinnerungen. */
    public function testEveryRequestTriggersTheBackgroundWork(): void
    {
        $app = $this->app();
        $app->get('/probe', fn ($request, ResponseInterface $response): ResponseInterface => $response);

        $app->handle($this->makeRequest('GET', '/probe'));

        $this->assertContains(MailQueueProcessingMiddleware::class, $this->ran);
        $this->assertContains(NotificationReminderMiddleware::class, $this->ran);
        $this->assertContains(MailBadgeRefreshMiddleware::class, $this->ran);
    }

    /** Eine Fehlerseite mit Stapelverlauf verrät Pfade und Abfragen. */
    public function testErrorDetailsStayHiddenInProduction(): void
    {
        $previous = [$_ENV['APP_ENV'] ?? null, $_SERVER['APP_ENV'] ?? null, getenv('APP_ENV')];
        try {
            foreach (['production' => false, 'development' => true] as $environment => $shown) {
                $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = $environment;
                putenv('APP_ENV=' . $environment);
                $this->container = TestContainer::build();
                $app = $this->app();
                $app->get('/probe', fn (): ResponseInterface => throw new RuntimeException('geheimer Pfad'));

                $response = $app->handle($this->makeRequest('GET', '/probe', [], [], ['Accept' => 'text/html']));

                $this->assertSame(500, $response->getStatusCode());
                $this->assertSame($shown, str_contains((string) $response->getBody(), 'geheimer Pfad'), $environment);
            }
        } finally {
            unset($_ENV['APP_ENV'], $_SERVER['APP_ENV']);
            if ($previous[0] !== null) {
                $_ENV['APP_ENV'] = $previous[0];
            }
            if ($previous[1] !== null) {
                $_SERVER['APP_ENV'] = $previous[1];
            }
            putenv($previous[2] === false ? 'APP_ENV' : 'APP_ENV=' . $previous[2]);
        }
    }
}
