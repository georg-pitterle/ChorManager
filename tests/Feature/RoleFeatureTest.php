<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\RoleController;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;

class RoleFeatureTest extends TestCase
{
    use TestHttpHelpers;

    protected function setUp(): void
    {
        $_SESSION = [];
    }

    public function testBuildPermissionFlagsMapsCheckboxPresence(): void
    {
        $flags = RoleController::buildPermissionFlags([
            'can_manage_users' => '1',
            'can_manage_finances' => '1',
        ]);

        $this->assertSame(1, $flags['can_manage_users']);
        $this->assertSame(0, $flags['can_edit_users']);
        $this->assertArrayNotHasKey('can_manage_attendance', $flags);
        $this->assertSame(0, $flags['can_manage_attendance_all']);
        $this->assertSame(0, $flags['can_manage_project_members']);
        $this->assertSame(1, $flags['can_manage_finances']);
        $this->assertSame(0, $flags['can_manage_master_data']);
        $this->assertSame(0, $flags['can_manage_sponsoring']);
        $this->assertSame(0, $flags['can_manage_song_library']);
        $this->assertSame(0, $flags['can_manage_newsletters']);
        $this->assertSame(0, $flags['can_manage_mail_queue']);
        $this->assertSame(0, $flags['can_manage_tasks']);
    }

    /**
     * can_manage_attendance ist mit Migration 20260902120000 entfallen; sein Umfang
     * war deckungsgleich mit can_manage_own_voice_group. Die Anwesenheitsliste haengt
     * seitdem an diesen beiden Rechten - der eigenen Stimmgruppe und allen.
     */
    public function testBuildPermissionFlagsMapsTheTwoRemainingAttendanceRights(): void
    {
        $flags = RoleController::buildPermissionFlags([
            'can_manage_attendance_all' => '1',
        ]);

        $this->assertArrayNotHasKey('can_manage_attendance', $flags);
        $this->assertSame(1, $flags['can_manage_attendance_all']);
        $this->assertSame(0, $flags['can_manage_own_voice_group']);
    }

    public function testBuildPermissionFlagsAddsFinanceReadFlagAndWriteImpliesRead(): void
    {
        $writeFlags = RoleController::buildPermissionFlags([
            'can_manage_finances' => '1',
        ]);

        $this->assertSame(1, $writeFlags['can_read_finances']);
        $this->assertSame(1, $writeFlags['can_manage_finances']);

        $readFlags = RoleController::buildPermissionFlags([
            'can_read_finances' => '1',
        ]);

        $this->assertSame(1, $readFlags['can_read_finances']);
        $this->assertSame(0, $readFlags['can_manage_finances']);
    }

    public function testCreateRejectsEmptyRoleNameBeforeDatabaseAccess(): void
    {
        $twig = $this->createStub(Twig::class);
        $controller = new RoleController($twig);

        $request = $this->makeRequest('POST', '/roles', ['name' => '   ']);
        $response = $this->makeResponse();

        $result = $controller->create($request, $response);

        $this->assertRedirect($result, '/roles');
        $this->assertSame('Der Rollenname darf nicht leer sein.', $_SESSION['error']);
    }

    /**
     * Die Kopplung heißt seit Lauf 56 syncImpliedPermissionPair und liegt auf
     * beiden Paaren aus Role::IMPLIED_PERMISSIONS statt nur auf den Finanzen. Was
     * sie tut, bleibt dasselbe: Das Vollrecht zieht das kleinere mit. Dass auch
     * das Sponsoring-Paar gekoppelt ist, hält RoleImpliedPermissionsFeatureTest
     * fest.
     */
    public function testRolesScriptKeepsFinanceWriteCheckboxDependentOnFinanceRead(): void
    {
        $script = file_get_contents(dirname(__DIR__) . '/../public/js/roles.js');

        $this->assertIsString($script);
        $this->assertStringContainsString('function syncImpliedPermissionPair', $script);
        $this->assertStringContainsString('impliedCheckbox.checked = true;', $script);
        $this->assertStringContainsString("['can_read_finances', 'can_manage_finances']", $script);
    }

    public function testRolesSupportMailQueuePermission(): void
    {
        $flags = RoleController::buildPermissionFlags([
            'can_manage_mail_queue' => '1',
        ]);

        $this->assertSame(1, $flags['can_manage_mail_queue']);

        $template = file_get_contents(dirname(__DIR__) . '/../templates/roles/index.twig');
        $this->assertIsString($template);
        $this->assertStringContainsString('Mailversand verwalten', $template);
        $this->assertStringContainsString('name="can_manage_mail_queue"', $template);

        $controller = file_get_contents(dirname(__DIR__) . '/../src/Controllers/RoleController.php');
        $this->assertIsString($controller);
        $this->assertStringContainsString("'can_manage_mail_queue'", $controller);
    }
}
