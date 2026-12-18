<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\RoleController;
use App\Middleware\RoleMiddleware;
use App\Models\Role;
use App\Services\RolePermissionCatalog;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Das Recht "Konzertprogramme verwalten" (can_manage_programs).
 *
 * Nachgetragen bekommen es die Rollen mit dem höchsten Level, sonst hätte es
 * auf einer frischen Installation niemand: Das Setup findet die per Migration
 * angelegte Rolle "Admin" und übernimmt deren Werte, statt eigene zu setzen.
 */
final class RoleManageProgramsFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $_SESSION = [];
        parent::tearDown();
    }

    public function testBuildPermissionFlagsIncludesManagePrograms(): void
    {
        $this->assertSame(1, RoleController::buildPermissionFlags(['can_manage_programs' => '1'])['can_manage_programs']);
        $this->assertSame(0, RoleController::buildPermissionFlags([])['can_manage_programs']);
    }

    public function testAnInactiveModuleKeepsTheStoredValue(): void
    {
        $flags = RoleController::buildPermissionFlags([], ['programs' => false], ['can_manage_programs' => 1]);

        $this->assertSame(1, $flags['can_manage_programs']);
    }

    public function testRolesTemplateOffersCheckboxInBothModals(): void
    {
        $template = file_get_contents(dirname(__DIR__) . '/../templates/roles/index.twig')
            . file_get_contents(dirname(__DIR__) . '/../templates/roles/_overview.twig');
        $this->assertStringContainsString('id="can_manage_programs"', $template);
        $this->assertStringContainsString('id="edit_can_manage_programs"', $template);
        $this->assertStringContainsString('name="can_manage_programs"', $template);
        $this->assertStringContainsString('data-programs="', $template);
    }

    public function testCatalogListsTheRightOnlyWithTheModule(): void
    {
        $entry = ['key' => 'can_manage_programs', 'label' => 'Konzertprogramme verwalten'];

        $this->assertContains(
            $entry,
            array_merge(...array_column(RolePermissionCatalog::groupsForModules(['programs' => true]), 'permissions'))
        );
        $this->assertNotContains(
            $entry,
            array_merge(...array_column(RolePermissionCatalog::groupsForModules([]), 'permissions'))
        );
    }

    public function testRolesJsPopulatesTheRightOnEdit(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__) . '/../public/js/roles.js');
        $this->assertStringContainsString('data-programs', $js);
        $this->assertStringContainsString('edit_can_manage_programs', $js);
    }

    public function testTheGateRejectsWithoutTheRight(): void
    {
        $gates = (new \ReflectionClass(RoleMiddleware::class))->getConstant('GATES');
        $this->assertSame(['can_manage_programs'], $gates['requiresProgramManagement']['permissions'] ?? null);
    }

    public function testANewRoleWithoutTheFieldDoesNotHoldTheRight(): void
    {
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $role = Role::create(['name' => 'Ohne Programmrecht ' . bin2hex(random_bytes(4)), 'hierarchy_level' => 10]);

        $this->assertFalse((bool) $role->fresh()?->can_manage_programs);
    }

    private const GRANT_MIGRATION = '/db/migrations/20261218090000_grant_can_manage_programs_to_highest_roles.php';

    public function testMigrationGrantsTheRightToEveryRoleOnTheHighestLevelOnly(): void
    {
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        require_once dirname(__DIR__, 2) . self::GRANT_MIGRATION;

        Capsule::table('roles')->update(['hierarchy_level' => 1, 'can_manage_programs' => 0]);
        $top = Role::create(['name' => 'Oberste ' . bin2hex(random_bytes(4)), 'hierarchy_level' => 500]);
        $secondTop = Role::create(['name' => 'Auch oben ' . bin2hex(random_bytes(4)), 'hierarchy_level' => 500]);
        $below = Role::create(['name' => 'Darunter ' . bin2hex(random_bytes(4)), 'hierarchy_level' => 499]);

        Capsule::statement(\GrantCanManageProgramsToHighestRoles::GRANT_SQL);

        $this->assertSame(1, (int) $top->fresh()?->can_manage_programs);
        $this->assertSame(1, (int) $secondTop->fresh()?->can_manage_programs);
        $this->assertSame(0, (int) $below->fresh()?->can_manage_programs);
        $this->assertSame(2, Capsule::table('roles')->where('can_manage_programs', 1)->count());
    }

    public function testSetupGrantsTheRightToTheFirstAdmin(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__) . '/../src/Controllers/AuthController.php');
        $this->assertStringContainsString("'can_manage_programs' => 1", $source);
    }
}
