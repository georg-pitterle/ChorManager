<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Logging\RequestContext;
use App\Middleware\PageViewMiddleware;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Middleware\RoutingMiddleware;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Regel: Die Seitenaufruf-Middleware hängt in der echten Kette innerhalb des Routings,
 * und ihr Logger aus dem Container hängt keinen Request-Kontext (IP, Pfad,
 * Benutzer-ID) an die Zeile.
 *
 * Grund: Ohne Routing davor kennt die Middleware kein Routen-Muster und schreibt
 * nichts; mit dem gemeinsamen Logger stünden IP und echte Pfade 25 Monate in Loki.
 */
final class PageViewMiddlewareWiringFeatureTest extends TestCase
{
    private string $logFile = '';

    protected function tearDown(): void
    {
        if ($this->logFile !== '' && is_file($this->logFile)) {
            unlink($this->logFile);
        }
        $_SESSION = [];
        parent::tearDown();
    }

    public function testPageViewMiddlewareRunsInsideTheRoutingMiddleware(): void
    {
        $app = new class (new ResponseFactory(), new Container()) extends App {
            /** @var list<string> */
            public array $order = [];

            public function add($middleware): App
            {
                $this->order[] = is_string($middleware) ? $middleware : get_class($middleware);

                return $this;
            }

            public function addMiddleware(\Psr\Http\Server\MiddlewareInterface $middleware): App
            {
                $this->order[] = get_class($middleware);

                return $this;
            }
        };
        $app->getContainer()?->set('settings', ['modules' => []]);

        (require dirname(__DIR__, 2) . '/src/Middleware.php')($app);

        // Zuerst hinzugefügt heißt innen: Die Seitenaufrufe müssen vor dem Routing stehen.
        $pageView = array_search(PageViewMiddleware::class, $app->order, true);
        $routing = array_search(RoutingMiddleware::class, $app->order, true);
        self::assertIsInt($pageView);
        self::assertIsInt($routing);
        self::assertLessThan($routing, $pageView);
    }

    public function testContainerLoggerWritesNoRequestContext(): void
    {
        $this->logFile = tempnam(sys_get_temp_dir(), 'page-view-');
        $builder = new ContainerBuilder();
        (require dirname(__DIR__, 2) . '/src/Dependencies.php')($builder);
        $container = $builder->build();
        $container->set('settings', ['logging' => ['stream' => $this->logFile, 'level' => 'ERROR']]);

        $context = $container->get(RequestContext::class);
        $context->assign(['ip' => '203.0.113.77', 'path' => '/events/4711']);
        $context->setUserId(4242);

        // Bewusst nicht AppFactory::create(): Deren statischen Container setzen andere
        // Testklassen, und im parallelen Lauf ließ sich die Route dann nicht binden.
        $app = new App(new ResponseFactory());
        $app->get('/events/{id}', static function (ServerRequestInterface $r, ResponseInterface $response) {
            return $response->withHeader('Content-Type', 'text/html');
        });
        $app->add($container->get(PageViewMiddleware::class));
        $app->addRoutingMiddleware();
        $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/events/4711')
                ->withHeader('User-Agent', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36')
        );

        $line = (string) file_get_contents($this->logFile);
        // Auch bei Laufzeit-Stufe ERROR wird gezählt - die Statistik bekommt keine Lücke.
        self::assertStringContainsString('"event":"page_view"', $line);
        self::assertStringNotContainsString('203.0.113.77', $line);
        self::assertStringNotContainsString('4711', $line);
        self::assertStringNotContainsString('4242', $line);
    }
}
