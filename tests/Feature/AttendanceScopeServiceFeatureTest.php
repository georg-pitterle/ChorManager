<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\VoiceGroup;
use App\Services\AttendanceScopeService;
use App\Util\PasswordHasher;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

class AttendanceScopeServiceFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        Bootstrap::setupTestDatabase();
        Bootstrap::getCapsule()?->connection()->beginTransaction();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $connection = Bootstrap::getCapsule()?->connection();
        if ($connection !== null && $connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $_SESSION = [];
    }

    private function createUser(bool $active = true): User
    {
        $suffix = bin2hex(random_bytes(6));

        return User::create([
            'email' => "attendance_scope_{$suffix}@example.test",
            'password' => PasswordHasher::hash('secret'),
            'first_name' => 'Test',
            'last_name' => 'Person',
            'is_active' => $active ? 1 : 0,
        ]);
    }

    private function createVoiceGroup(): VoiceGroup
    {
        return VoiceGroup::create(['name' => 'Testgruppe ' . bin2hex(random_bytes(4))]);
    }

    private function attachToVoiceGroup(User $user, VoiceGroup $voiceGroup): void
    {
        $user->voiceGroups()->attach($voiceGroup->id);
    }

    public function testAttendanceAllManagesAllActiveUsers(): void
    {
        // Zwei selbst angelegte aktive Personen, damit die Zusicherung nicht
        // trivial 0 gegen 0 prueft, wenn keine Fremddaten vorhanden sind.
        $this->createUser();
        $this->createUser();

        $_SESSION['can_manage_attendance_all'] = true;

        $service = new AttendanceScopeService($_SESSION);
        $ids = $service->getManageableUserIds();

        $this->assertSame(User::where('is_active', 1)->count(), count($ids));
        $this->assertTrue($service->canManageOthers());
    }

    public function testVoiceGroupRepManagesOnlyOwnGroups(): void
    {
        $ownGroup = $this->createVoiceGroup();
        $foreignGroup = $this->createVoiceGroup();

        $rep = $this->createUser();
        $this->attachToVoiceGroup($rep, $ownGroup);
        $peer = $this->createUser();
        $this->attachToVoiceGroup($peer, $ownGroup);
        $outsider = $this->createUser();
        $this->attachToVoiceGroup($outsider, $foreignGroup);

        $groupIds = [(int) $ownGroup->id];

        $_SESSION['can_manage_attendance_all'] = false;
        $_SESSION['role_level'] = 50;
        $_SESSION['can_manage_own_voice_group'] = true;
        $_SESSION['voice_group_ids'] = $groupIds;

        $service = new AttendanceScopeService($_SESSION);
        $ids = $service->getManageableUserIds();

        $expected = User::whereHas('voiceGroups', function ($q) use ($groupIds) {
            $q->whereIn('voice_group_id', $groupIds);
        })->where('is_active', 1)->pluck('id')->map(fn ($id) => (int) $id)->all();

        sort($ids);
        sort($expected);
        $this->assertSame($expected, $ids);
        $this->assertContains((int) $rep->id, $ids);
        $this->assertContains((int) $peer->id, $ids);
        $this->assertNotContains((int) $outsider->id, $ids, 'Eine fremde Stimmgruppe darf nicht verwaltbar sein.');
        $this->assertTrue($service->canManageOthers());
    }

    /**
     * Ohne Verwaltungsrecht ist die Antwort leer, auch mit eigener Stimmgruppe.
     *
     * Bis Lauf 22 lieferte die Methode einem einfachen Mitglied seine ganze
     * Stimmgruppe zurück: Der Stimmgruppen-Zweig greift, sobald
     * can_manage_attendance_all fehlt, und fragte das kleinere Recht gar nicht
     * erst ab. Geschrieben wurde dadurch nichts - die Schreibwege prüfen das
     * Recht zusätzlich, und die Oberfläche blendet die Felder aus -, aber die
     * Methode beantwortete "wen darf ich verwalten" falsch. Der nächste
     * Aufrufer, der sich allein darauf verlässt, hätte ein Loch.
     */
    public function testWithoutManagementPermissionNobodyIsManageable(): void
    {
        $ownGroup = $this->createVoiceGroup();

        $member = $this->createUser();
        $this->attachToVoiceGroup($member, $ownGroup);
        $peer = $this->createUser();
        $this->attachToVoiceGroup($peer, $ownGroup);

        $_SESSION['can_manage_users'] = false;
        $_SESSION['role_level'] = 10;
        $_SESSION['voice_group_ids'] = [(int) $ownGroup->id];

        $service = new AttendanceScopeService($_SESSION);

        $this->assertFalse($service->canManageOthers());
        $this->assertSame(
            [],
            $service->getManageableUserIds(),
            'Ohne Verwaltungsrecht darf auch die eigene Stimmgruppe nicht verwaltbar sein.'
        );
    }

    /**
     * Die Auswertung sieht auch archivierte Mitglieder - aber nur die eigenen
     * Stimmgruppen. Der Umfang von getVisibleUserIds() ist derselbe wie bei
     * getManageableUserIds(), allein der Filter auf `is_active` fehlt; ohne
     * diesen Test deckte nichts ab, dass die Lockerung nicht auch die Grenze
     * zur fremden Stimmgruppe aufweicht.
     */
    public function testVoiceGroupRepSeesOnlyArchivedMembersOfOwnGroups(): void
    {
        $ownGroup = $this->createVoiceGroup();
        $foreignGroup = $this->createVoiceGroup();

        $archivedPeer = $this->createUser(false);
        $this->attachToVoiceGroup($archivedPeer, $ownGroup);
        $archivedOutsider = $this->createUser(false);
        $this->attachToVoiceGroup($archivedOutsider, $foreignGroup);

        $_SESSION['can_manage_attendance_all'] = false;
        $_SESSION['can_manage_own_voice_group'] = true;
        $_SESSION['voice_group_ids'] = [(int) $ownGroup->id];

        $service = new AttendanceScopeService($_SESSION);
        $visible = $service->getVisibleUserIds();

        $this->assertContains(
            (int) $archivedPeer->id,
            $visible,
            'Die erfasste Anwesenheit eines archivierten Mitglieds der eigenen Stimmgruppe bleibt sichtbar.'
        );
        $this->assertNotContains(
            (int) $archivedOutsider->id,
            $visible,
            'Eine fremde Stimmgruppe bleibt auch archiviert unsichtbar.'
        );
        $this->assertNotContains(
            (int) $archivedPeer->id,
            $service->getManageableUserIds(),
            'Fuer ein archiviertes Mitglied ist nichts mehr einzutragen.'
        );
    }

    /**
     * Ohne Verwaltungsrecht ist auch die Auswertung leer - dieselbe Grenze wie
     * bei getManageableUserIds().
     */
    public function testWithoutManagementPermissionNobodyIsVisible(): void
    {
        $ownGroup = $this->createVoiceGroup();
        $peer = $this->createUser(false);
        $this->attachToVoiceGroup($peer, $ownGroup);

        $_SESSION['voice_group_ids'] = [(int) $ownGroup->id];

        $service = new AttendanceScopeService($_SESSION);

        $this->assertSame([], $service->getVisibleUserIds());
    }

    public function testPlainMemberManagesNobody(): void
    {
        $_SESSION['can_manage_users'] = false;
        $_SESSION['role_level'] = 0;
        $_SESSION['voice_group_ids'] = [];

        $service = new AttendanceScopeService($_SESSION);

        $this->assertSame([], $service->getManageableUserIds());
        $this->assertFalse($service->canManageOthers());
    }

    public function testAttendanceControllerUsesService(): void
    {
        $controller = file_get_contents(dirname(__DIR__) . '/../src/Controllers/AttendanceController.php');
        $this->assertIsString($controller);
        $this->assertStringContainsString('AttendanceScopeService', $controller);
        $this->assertStringNotContainsString('private function getManageableUserIds', $controller);
    }
}
