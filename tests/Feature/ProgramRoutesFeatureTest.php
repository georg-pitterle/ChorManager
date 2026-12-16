<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Program;
use App\Navigation\NavigationBuilder;
use App\Navigation\NavigationContext;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Tests\Unit\Bootstrap;

/**
 * Wo das Modul Konzertprogramme sichtbar wird: Routen, Menü und der Knopf auf
 * der Terminseite - jeweils nur mit Modul und Recht.
 */
final class ProgramRoutesFeatureTest extends TestCase
{
    use BuildsControllers;
    use ProgramFixtures;
    use TestHttpHelpers;
    use TwigViewStubs;

    private const ROUTES = [
        'GET /programs',
        'GET /programs/create',
        'POST /programs',
        'GET /programs/{id:[0-9]+}',
        'GET /programs/{id:[0-9]+}/planning.pdf',
        'GET /programs/{id:[0-9]+}/booklet.pdf',
        'POST /programs/{id:[0-9]+}/items',
        'POST /programs/{id:[0-9]+}/items/{itemId:[0-9]+}',
        'POST /programs/{id:[0-9]+}/items/{itemId:[0-9]+}/delete',
        'POST /programs/{id:[0-9]+}/reorder',
        'POST /programs/{id:[0-9]+}/songs',
        'POST /programs/{id:[0-9]+}/project',
        'POST /programs/{id:[0-9]+}/delete',
    ];

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $_SESSION = [];
        parent::tearDown();
    }

    public function testRoutesExistOnlyWithTheModule(): void
    {
        $this->assertSame([], $this->registeredProgramRoutes(false));

        $enabled = $this->registeredProgramRoutes(true);
        foreach (self::ROUTES as $route) {
            $this->assertContains($route, $enabled);
        }
    }

    public function testTheWholeGroupSitsBehindTheProgramGate(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Routes.php');

        $this->assertMatchesRegularExpression(
            "/'\\/programs',\\s*function \\(RouteCollectorProxy \\\$programGroup\\)[\\s\\S]*?\\}\\s*\\)->add\\("
                . "new RoleMiddleware\\(gates: \\['requiresProgramManagement'\\]\\)\\);/",
            $source
        );
        $this->assertSame(1, substr_count($source, "'/programs'"));
    }

    public function testTheMenuEntryNeedsModuleAndRight(): void
    {
        $this->assertContains('/programs', $this->menuUrls(['can_manage_programs' => true], ['programs' => true]));
        $this->assertNotContains('/programs', $this->menuUrls(['can_manage_programs' => true], []));
        $this->assertNotContains('/programs', $this->menuUrls(['can_manage_song_library' => true], ['programs' => true]));
    }

    public function testTheEventPageLinksToCreateOrToTheProgram(): void
    {
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        $user = $this->makeProgramManager();
        $event = $this->makeProgramEvent();

        $_SESSION = $this->programSession($user) + ['can_manage_events' => true];
        $this->assertStringContainsString(
            'href="/programs/create?event_id=' . $event->id . '"',
            $this->eventPage((int) $event->id, true)
        );

        $program = $this->makeProgram($event, null);
        $this->assertStringContainsString('href="/programs/' . $program->id . '"', $this->eventPage((int) $event->id, true));

        $this->assertStringNotContainsString('/programs/', $this->eventPage((int) $event->id, false));

        $_SESSION = ['user_id' => (int) $user->id, 'can_manage_events' => true];
        $this->assertStringNotContainsString('/programs/', $this->eventPage((int) $event->id, true));
        $this->assertInstanceOf(Program::class, Program::find($program->id));
    }

    private function eventPage(int $eventId, bool $moduleEnabled): string
    {
        $twig = $this->createAppTwig('/events/' . $eventId);
        $twig->getEnvironment()->addGlobal('settings', ['modules' => ['programs' => $moduleEnabled]]);

        $response = $this->eventController(['view' => $twig])->detail(
            $this->makeRequest('GET', '/events/' . $eventId),
            $this->makeResponse(),
            ['id' => (string) $eventId]
        );

        return (string) $response->getBody();
    }

    /**
     * @param array<string, bool> $permissions
     * @param array<string, bool> $modules
     * @return list<string>
     */
    private function menuUrls(array $permissions, array $modules): array
    {
        $tree = (new NavigationBuilder())->build(new NavigationContext($permissions, $modules, '/dashboard'));

        $urls = [];
        array_walk_recursive($tree, static function (mixed $value, mixed $key) use (&$urls): void {
            if ($key === 'url' && is_string($value)) {
                $urls[] = $value;
            }
        });

        return $urls;
    }

    /**
     * @return list<string>
     */
    private function registeredProgramRoutes(bool $enabled): array
    {
        $settings = ['modules' => ['programs' => $enabled]];

        $container = new class ($settings) implements \Psr\Container\ContainerInterface {
            public function __construct(private array $settings)
            {
            }

            public function get(string $id): mixed
            {
                return $id === 'settings' ? $this->settings : null;
            }

            public function has(string $id): bool
            {
                return $id === 'settings';
            }
        };

        AppFactory::setContainer($container);
        $app = AppFactory::create();
        $routes = require dirname(__DIR__, 2) . '/src/Routes.php';
        $routes($app);

        $found = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            if (str_starts_with($route->getPattern(), '/programs')) {
                foreach ($route->getMethods() as $method) {
                    $found[] = $method . ' ' . $route->getPattern();
                }
            }
        }

        return array_values(array_unique($found));
    }
}
