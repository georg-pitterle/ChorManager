<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\RoleController;
use App\Middleware\RoleMiddleware;
use App\Models\Role;
use App\Navigation\NavigationBuilder;
use App\Navigation\NavigationContext;
use App\Services\RolePermissionCatalog;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Feature\Grants\PortalPackageFixture;
use Tests\Unit\Bootstrap;

/**
 * Das Recht "Förderungen verwalten" (can_manage_grants): Tor, Menü, Rollenverwaltung.
 */
final class RoleManageGrantsFeatureTest extends TestCase
{
    use PortalPackageFixture;

    use BuildsControllers;
    use TestHttpHelpers;
    use TwigViewStubs;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = ['user_id' => 7];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        parent::tearDown();
    }

    private function passesGate(): int
    {
        return (new RoleMiddleware(gates: ['requiresGrantManagement']))->process(
            (new ServerRequestFactory())->createServerRequest('GET', '/grants'),
            new class implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(200);
                }
            }
        )->getStatusCode();
    }

    public function testGateRejectsWithoutTheRightAndPassesWithIt(): void
    {
        $this->assertSame(403, $this->passesGate());

        $_SESSION['can_manage_grants'] = true;
        $this->assertSame(200, $this->passesGate());
    }

    public function testGrantsPageRendersTheTwoTabs(): void
    {
        $twig = $this->createAppTwig('/grants');
        $query = new \App\Queries\GrantQuery();
        $controller = new \App\Controllers\GrantController(
            $twig,
            new \App\Services\Grants\GrantOverviewService(new \App\Services\Grants\GrantItemResolver()),
            $query,
            new \App\Policies\GrantPolicy($_SESSION),
            new \App\Services\AttachmentDelivery(new \App\Services\AttachmentResponseFactory(), new \Psr\Log\NullLogger()),
            new \App\Services\Grants\GrantInvoiceArchiveService(new \App\Services\Grants\GrantAttachmentFiles(
                \App\Services\AttachmentStore::fromEnvironment(),
                new \Psr\Log\NullLogger()
            )),
            new \App\Services\Files\FileResponseFactory(new \App\Services\Files\FileStorageRegistry(
                new \App\Services\Files\LocalFileStorage(sys_get_temp_dir())
            )),
            new \App\Services\Grants\GrantItemResolver(),
            $this->portalPackageService(),
            new \Psr\Log\NullLogger()
        );

        $body = (string) $controller->index($this->makeRequest('GET', '/grants'), $this->makeResponse())->getBody();

        $this->assertStringContainsString('Förderungen', $body);
        $this->assertStringContainsString('Laufende Kosten', $body);
        $this->assertStringContainsString('Projekte', $body);
    }

    public function testMenuShowsGrantsWithTheRightEvenWithoutFinanceRight(): void
    {
        $modules = ['finance' => true, 'grants' => true];

        $this->assertContains('/grants', $this->menuUrls(['can_manage_grants' => true], $modules));
        $this->assertNotContains('/grants', $this->menuUrls(['can_read_finances' => true], $modules));
        $this->assertNotContains('/grants', $this->menuUrls(['can_manage_grants' => true], ['finance' => true]));
    }

    public function testBuildPermissionFlagsIncludesManageGrants(): void
    {
        $this->assertSame(1, RoleController::buildPermissionFlags(['can_manage_grants' => '1'])['can_manage_grants']);
        $this->assertSame(0, RoleController::buildPermissionFlags([])['can_manage_grants']);
    }

    public function testRolesTemplateOffersCheckboxInBothModals(): void
    {
        $template = file_get_contents(dirname(__DIR__) . '/../templates/roles/index.twig')
            . file_get_contents(dirname(__DIR__) . '/../templates/roles/_overview.twig');
        $this->assertStringContainsString('id="can_manage_grants"', $template);
        $this->assertStringContainsString('id="edit_can_manage_grants"', $template);
        $this->assertStringContainsString('name="can_manage_grants"', $template);
        $this->assertStringContainsString('data-grants="', $template);
    }

    public function testCatalogListsTheRightOnlyWithTheModule(): void
    {
        $entry = ['key' => 'can_manage_grants', 'label' => 'Förderungen verwalten'];

        $this->assertContains(
            $entry,
            array_merge(...array_column(RolePermissionCatalog::groupsForModules(['grants' => true]), 'permissions'))
        );
        $this->assertNotContains(
            $entry,
            array_merge(...array_column(RolePermissionCatalog::groupsForModules([]), 'permissions'))
        );
    }

    public function testRolesJsPopulatesTheRightOnEdit(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__) . '/../public/js/roles.js');
        $this->assertStringContainsString('data-grants', $js);
        $this->assertStringContainsString('edit_can_manage_grants', $js);
    }

    public function testANewRoleWithoutTheFieldDoesNotHoldTheRight(): void
    {
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        try {
            $role = \App\Models\Role::create(['name' => 'Ohne Förderrecht ' . bin2hex(random_bytes(4)), 'hierarchy_level' => 10]);

            $this->assertFalse((bool) $role->fresh()?->can_manage_grants);
        } finally {
            Capsule::connection()->rollBack();
        }
    }

    private const GRANT_MIGRATION = '/db/migrations/20261219090000_grant_can_manage_grants_to_top_roles.php';

    public function testMigrationGrantsTheRightToEveryRoleOnTheHighestLevelOnly(): void
    {
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        try {
            require_once dirname(__DIR__, 2) . self::GRANT_MIGRATION;

            Capsule::table('roles')->update(['hierarchy_level' => 1, 'can_manage_grants' => 0]);
            $top = Role::create(['name' => 'Oberste ' . bin2hex(random_bytes(4)), 'hierarchy_level' => 500]);
            $secondTop = Role::create(['name' => 'Auch oben ' . bin2hex(random_bytes(4)), 'hierarchy_level' => 500]);
            $below = Role::create(['name' => 'Darunter ' . bin2hex(random_bytes(4)), 'hierarchy_level' => 499]);

            Capsule::statement(\GrantCanManageGrantsToTopRoles::GRANT_SQL);

            $this->assertSame(1, (int) $top->fresh()?->can_manage_grants);
            $this->assertSame(1, (int) $secondTop->fresh()?->can_manage_grants);
            $this->assertSame(0, (int) $below->fresh()?->can_manage_grants);
            $this->assertSame(2, Capsule::table('roles')->where('can_manage_grants', 1)->count());
        } finally {
            Capsule::connection()->rollBack();
        }
    }

    public function testSetupGrantsTheRightToTheFirstAdmin(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__) . '/../src/Controllers/AuthController.php');
        $this->assertStringContainsString("'can_manage_grants' => 1", $source);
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
}
