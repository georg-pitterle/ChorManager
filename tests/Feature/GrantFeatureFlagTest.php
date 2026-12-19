<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RolePermissionCatalog;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;

/**
 * Das Modul Förderungen hängt an FEATURE_GRANTS, ist von Haus aus aus und
 * wirkt nur zusammen mit dem Finanzmodul. Ohne Modul gibt es die Route nicht
 * (404).
 */
final class GrantFeatureFlagTest extends TestCase
{
    private const ENV_KEYS = ['FEATURE_FINANCE', 'FEATURE_GRANTS'];

    /** @var array<string, array{env: string|null, server: string|null, getenv: string|false}> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $this->envBackup[$key] = [
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'getenv' => getenv($key),
            ];
        }
    }

    protected function tearDown(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $backup = $this->envBackup[$key];

            if ($backup['env'] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $backup['env'];
            }
            if ($backup['server'] === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $backup['server'];
            }
            if ($backup['getenv'] === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $backup['getenv']);
            }
        }
    }

    public function testModuleNeedsItsFlagAndTheFinanceModule(): void
    {
        $this->assertFalse($this->buildModules([])['grants']);
        $this->assertFalse($this->buildModules(['FEATURE_FINANCE' => 'true'])['grants']);
        $this->assertFalse($this->buildModules(['FEATURE_FINANCE' => 'false', 'FEATURE_GRANTS' => 'true'])['grants']);
        $this->assertTrue($this->buildModules(['FEATURE_FINANCE' => 'true', 'FEATURE_GRANTS' => 'true'])['grants']);
    }

    public function testRouteIsMissingWithoutTheModule(): void
    {
        $this->assertSame([], $this->registeredGrantRoutes(['grants' => false]));
        $this->assertSame([], $this->registeredGrantRoutes(['finance' => false, 'grants' => false]));
        $this->assertContains('GET /grants', $this->registeredGrantRoutes(['finance' => true, 'grants' => true]));
    }

    public function testRouteGroupSitsBehindTheGrantGate(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Routes.php');

        $this->assertMatchesRegularExpression(
            "/'\\/grants',\\s*function \\(RouteCollectorProxy \\\$grantGroup\\)[\\s\\S]*?\\}\\s*\\)->add\\("
                . "new RoleMiddleware\\(gates: \\['requiresGrantManagement'\\]\\)\\);/",
            $source
        );
    }

    public function testEnvExamplesProdComposeAndReadmeDocumentFeatureGrants(): void
    {
        $root = dirname(__DIR__, 2);

        $this->assertStringContainsString('FEATURE_GRANTS=', (string) file_get_contents($root . '/.env.example'));
        $this->assertStringContainsString('FEATURE_GRANTS=', (string) file_get_contents($root . '/dist/.env.example'));
        $this->assertStringContainsString(
            'FEATURE_GRANTS: ${FEATURE_GRANTS:-false}',
            (string) file_get_contents($root . '/dist/docker-compose.prod.yml')
        );
        $this->assertStringContainsString('`FEATURE_GRANTS=true`', (string) file_get_contents($root . '/README.md'));
    }

    public function testPermissionBelongsToTheGrantsModule(): void
    {
        $this->assertSame('grants', RolePermissionCatalog::moduleGates()['can_manage_grants'] ?? null);

        $template = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/roles/index.twig');
        $this->assertSame(2, substr_count($template, '{% if settings.modules.grants %}'));
    }

    /**
     * @param array<string, string> $env
     * @return array<string, bool>
     */
    private function buildModules(array $env): array
    {
        foreach (self::ENV_KEYS as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }
        foreach ($env as $key => $value) {
            $_ENV[$key] = $value;
        }

        $builder = new ContainerBuilder();
        $defineSettings = require dirname(__DIR__, 2) . '/src/Settings.php';
        $defineSettings($builder);

        return $builder->build()->get('settings')['modules'];
    }

    /**
     * @param array<string, bool> $modules
     * @return list<string>
     */
    private function registeredGrantRoutes(array $modules): array
    {
        $container = new class (['modules' => $modules]) implements \Psr\Container\ContainerInterface {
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
            if (str_starts_with($route->getPattern(), '/grants')) {
                foreach ($route->getMethods() as $method) {
                    $found[] = $method . ' ' . $route->getPattern();
                }
            }
        }

        return array_values(array_unique($found));
    }
}
