<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\UserController;
use App\Models\Role;
use App\Models\User;
use App\Policies\UserEditPolicy;
use App\Util\PasswordHasher;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Jede verweigerte Mitgliederverwaltung hinterlässt `authz.denied` im Protokoll.
 *
 * Die Regel steht in AuthorizationFeedbackFeatureTest: Eine Abweisung, die erst
 * hinter der Middleware in der Policy fällt, sieht die Middleware nicht - also
 * protokolliert sie der Controller. In UserController galt das für keinen der
 * Wege, und das sind genau die Wege, die ein Konto betreffen: Bearbeiten,
 * Archivieren, Wiederherstellen und Einladen. Eine abgewiesene Übernahme eines
 * ranghöheren Kontos stand damit in keiner Zeile.
 *
 * Geprüft wird der Protokolleintrag, nicht die Antwort: Welche Antwort eine
 * Abweisung gibt - 403-Seite, Flash mit Rückleitung, JSON - ist je Weg
 * entschieden und bleibt, wie sie ist.
 */
final class UserAccessDenialLoggingFeatureTest extends TestCase
{
    use TestHttpHelpers;
    use BuildsControllers;

    /** naming:ascii - Suchmuster für die Aufräumabfrage auf einer ASCII-Adresse. */
    private const EMAIL_PATTERN = 'authz-denied-%@example.test';

    private Role $lowRole;
    private Role $highRole;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();

        $this->lowRole = Role::create([
            'name' => 'Authz Denied Low ' . bin2hex(random_bytes(4)),
            'hierarchy_level' => 10,
        ]);
        $this->highRole = Role::create([
            'name' => 'Authz Denied High ' . bin2hex(random_bytes(4)),
            'hierarchy_level' => 90,
        ]);

        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        User::where('email', 'like', self::EMAIL_PATTERN)->delete();
        $this->lowRole->delete();
        $this->highRole->delete();
        $_SESSION = [];

        parent::tearDown();
    }

    public function testUpdateWithoutAnyWriteStageIsLogged(): void
    {
        $this->sessionWithoutMemberRights();
        $target = $this->member();

        [$logger, $handler] = $this->logger();

        $this->controller($logger)->update(
            $this->makeRequest('POST', '/users/' . $target->id, ['first_name' => 'Neu']),
            $this->makeResponse(),
            ['id' => (string) $target->id]
        );

        $this->assertDenied($handler, 'user.update.forbidden', (int) $target->id);
        $this->assertSame('Du hast keine Berechtigung, dieses Mitglied zu bearbeiten.', $_SESSION['error'] ?? null);
    }

    public function testEditFormWithoutEditRightIsLogged(): void
    {
        $this->sessionWithoutMemberRights();
        $target = $this->member();

        [$logger, $handler] = $this->logger();

        $result = $this->controller($logger)->editForm(
            $this->makeRequest('GET', '/users/' . $target->id . '/edit'),
            $this->makeResponse(),
            ['id' => (string) $target->id]
        );

        $this->assertSame(403, $result->getStatusCode());
        $this->assertDenied($handler, 'user.edit_form.forbidden', (int) $target->id);
    }

    public function testArchiveWithoutRightIsLogged(): void
    {
        $this->sessionWithoutMemberRights();
        $target = $this->member();

        [$logger, $handler] = $this->logger();

        $this->controller($logger)->deactivate(
            $this->makeRequest('POST', '/users/' . $target->id . '/deactivate'),
            $this->makeResponse(),
            ['id' => (string) $target->id]
        );

        $this->assertDenied($handler, 'user.archive.forbidden', (int) $target->id);
        $this->assertTrue((bool) $target->fresh()->is_active, 'Das Mitglied bleibt aktiv.');
    }

    public function testRestoreWithoutRightIsLogged(): void
    {
        $this->sessionWithoutMemberRights();
        $target = $this->member(active: false);

        [$logger, $handler] = $this->logger();

        $this->controller($logger)->restore(
            $this->makeRequest('POST', '/users/' . $target->id . '/restore'),
            $this->makeResponse(),
            ['id' => (string) $target->id]
        );

        $this->assertDenied($handler, 'user.restore.forbidden', (int) $target->id);
        $this->assertFalse((bool) $target->fresh()->is_active, 'Das Mitglied bleibt archiviert.');
    }

    public function testBulkInviteWithoutUserManagementIsLogged(): void
    {
        $this->sessionWithoutMemberRights();
        $target = $this->member();

        [$logger, $handler] = $this->logger();

        $this->controller($logger)->bulkInvite(
            $this->makeRequest('POST', '/users/bulk-invite', ['user_ids' => [(string) $target->id]]),
            $this->makeResponse()
        );

        $record = $this->recordFor($handler, 'authz.denied');
        $this->assertNotNull($record, 'Die Sammeleinladung ohne Recht wird protokolliert.');
        $this->assertSame('user.bulk_invite.forbidden', $record->context['reason'] ?? null);
    }

    public function testInviteOfAHigherRankedAccountIsLogged(): void
    {
        $this->sessionWithoutMemberRights();
        $_SESSION['can_manage_users'] = true;
        $_SESSION['can_edit_users'] = true;

        $target = $this->member();
        $target->roles()->attach($this->highRole->id);

        [$logger, $handler] = $this->logger();

        $result = $this->controller($logger)->invite(
            $this->makeRequest('POST', '/users/' . $target->id . '/invite'),
            $this->makeResponse(),
            ['id' => (string) $target->id]
        );

        $this->assertSame(403, $result->getStatusCode());
        $this->assertDenied($handler, 'user.invite.outranked', (int) $target->id);
    }

    public function testInviteWithoutUserManagementIsLogged(): void
    {
        $this->sessionWithoutMemberRights();
        $target = $this->member();

        [$logger, $handler] = $this->logger();

        $result = $this->controller($logger)->invite(
            $this->makeRequest('POST', '/users/' . $target->id . '/invite'),
            $this->makeResponse(),
            ['id' => (string) $target->id]
        );

        $this->assertSame(403, $result->getStatusCode());
        $this->assertDenied($handler, 'user.invite.forbidden', (int) $target->id);
    }

    /**
     * Gegenprobe: Der erlaubte Weg schreibt keine Abweisung. Ohne sie bliebe ein
     * Protokolleintrag an der falschen Stelle - vor der Prüfung statt nach ihr -
     * von allen Tests darüber unbemerkt.
     */
    public function testAllowedArchiveWritesNoDenial(): void
    {
        $this->sessionWithoutMemberRights();
        $_SESSION['can_edit_users'] = true;
        $target = $this->member();

        [$logger, $handler] = $this->logger();

        $this->controller($logger)->deactivate(
            $this->makeRequest('POST', '/users/' . $target->id . '/deactivate'),
            $this->makeResponse(),
            ['id' => (string) $target->id]
        );

        $this->assertFalse(
            $this->hasEvent($handler, 'authz.denied'),
            'Der erlaubte Weg hinterlässt keine Abweisung.'
        );
    }

    private function assertDenied(TestHandler $handler, string $reason, int $userId): void
    {
        $record = $this->recordFor($handler, 'authz.denied');

        $this->assertNotNull($record, 'Die Abweisung steht als authz.denied im Protokoll.');
        $this->assertSame($reason, $record->context['reason'] ?? null);
        $this->assertSame($userId, $record->context['user_id'] ?? null);
    }

    /**
     * Angemeldet, aber ohne jedes Recht an fremden Mitgliedern - weder
     * can_edit_users noch die eigene Stimmgruppe noch Projektmitglieder.
     */
    private function sessionWithoutMemberRights(): void
    {
        $_SESSION = [
            'user_id' => 999000,
            'role_level' => 50,
            'voice_group_ids' => [],
            'can_manage_users' => false,
            'can_edit_users' => false,
            'can_manage_own_voice_group' => false,
            'can_manage_project_members' => false,
        ];
    }

    private function member(bool $active = true): User
    {
        return User::create([
            'first_name' => 'Abweisung',
            'last_name' => 'Ziel',
            // naming:ascii - E-Mail-Adresse bleibt technisch ASCII.
            'email' => 'authz-denied-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('irrelevant'),
            'is_active' => $active ? 1 : 0,
        ]);
    }

    private function controller(Logger $logger): UserController
    {
        return $this->userController([
            'view' => $this->createStub(Twig::class),
            'logger' => $logger,
            'userEditPolicy' => new UserEditPolicy($_SESSION),
        ]);
    }
}
