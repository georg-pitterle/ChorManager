<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\Role;
use App\Policies\RoleAssignmentPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Wer Rollen vergibt, gibt nur weiter, was er selbst hat.
 *
 * Bisher reichte die Stufe: Jede Rolle bis zur eigenen Stufe ließ sich vergeben,
 * auch eine gleichrangige mit Rechten, die der Handelnde selbst nicht besitzt.
 * Zwei Vorstände mit verschiedenen Zuständigkeiten konnten einander - oder einem
 * Dritten - damit Rechte zuschanzen, die keiner von beiden vergeben durfte.
 */
final class RoleAssignmentPolicyTest extends TestCase
{
    public function testRoleWithinLevelAndRightsIsAssignable(): void
    {
        $policy = new RoleAssignmentPolicy(['role_level' => 50, 'can_manage_events' => true]);

        $this->assertTrue($policy->canAssign($this->role(40, ['can_manage_events'])));
        $this->assertTrue($policy->canAssign($this->role(50, ['can_manage_events'])));
        $this->assertTrue($policy->canAssign($this->role(10, [])));
    }

    public function testRoleAboveOwnLevelIsNotAssignable(): void
    {
        $policy = new RoleAssignmentPolicy(['role_level' => 50, 'can_manage_events' => true]);

        $this->assertFalse($policy->canAssign($this->role(51, [])));
    }

    /**
     * Die eigentliche Lücke: gleiche Stufe, fremdes Recht.
     */
    public function testRoleWithARightTheActorLacksIsNotAssignable(): void
    {
        $policy = new RoleAssignmentPolicy(['role_level' => 50, 'can_manage_events' => true]);

        $this->assertFalse($policy->canAssign($this->role(50, ['can_manage_events', 'can_manage_finances'])));
        $this->assertFalse($policy->canAssign($this->role(10, ['can_manage_roles'])));
    }

    /**
     * Abgeleitete Rechte zählen wie eigene: Wer die Finanzen verwaltet, darf sie
     * auch lesen - und eine Rolle mit dem Leserecht vergeben.
     */
    public function testImpliedRightsCountAsHeld(): void
    {
        $policy = new RoleAssignmentPolicy([
            'role_level' => 50,
            'can_manage_finances' => true,
            'can_read_finances' => true,
        ]);

        $this->assertTrue($policy->canAssign($this->role(20, ['can_read_finances'])));
    }

    /**
     * Antwort 1A aus Review-Lauf 101: `roles.external_group` vergibt eine Gruppe
     * in der angeschlossenen Anwendung (OidcClaimsBuilder baut daraus `groups`)
     * und ist damit ein Recht - nur eben keines in `Role::PERMISSIONS`. Eine
     * Rolle ohne ein einziges ChorManager-Recht und mit Stufe 0 war deshalb für
     * jeden vergebbar, der Profile schreiben darf, und reichte damit eine
     * Nextcloud-Gruppe durch. Jetzt braucht es dafür can_manage_roles - das
     * Recht, mit dem die Rolle überhaupt eingerichtet wird.
     */
    public function testRoleWithAnExternalGroupNeedsRoleManagement(): void
    {
        $withoutRoleManagement = new RoleAssignmentPolicy(['role_level' => 50]);
        $withRoleManagement = new RoleAssignmentPolicy([
            'role_level' => 50,
            'can_manage_roles' => true,
        ]);

        $groupRole = $this->role(0, [], 1, 'chor-alle');

        $this->assertFalse($withoutRoleManagement->canAssign($groupRole));
        $this->assertTrue($withRoleManagement->canAssign($groupRole));

        // Ohne Gruppe bleibt alles wie bisher.
        $this->assertTrue($withoutRoleManagement->canAssign($this->role(0, [], 2)));
    }

    /**
     * Eine leere Gruppe ist keine Gruppe - dieselbe Grenze, die
     * OidcClaimsBuilder und OidcAdminService ziehen (`trim()`, dann `''` als
     * "ohne"). Sonst sperrte ein versehentliches Leerzeichen in der Spalte die
     * Rolle für jeden ohne can_manage_roles.
     */
    public function testBlankExternalGroupIsNoGroup(): void
    {
        $policy = new RoleAssignmentPolicy(['role_level' => 50]);

        $this->assertTrue($policy->canAssign($this->role(0, [], 1, '')));
        $this->assertTrue($policy->canAssign($this->role(0, [], 2, '   ')));
    }

    /**
     * Die sichere Richtung bei enger Spaltenauswahl: Ist `external_group` gar
     * nicht geladen, kommt sie als `null` zurück und wäre von "keine Gruppe"
     * nicht zu unterscheiden. Dieselbe Überlegung wie bei
     * UserEditPolicy::passesBaseGuards() - abgewiesen wird, was nicht belegt
     * ist, denn das sperrt den erlaubten Fall und fällt auf, statt den
     * verbotenen lautlos zu öffnen.
     */
    public function testRoleWithoutTheLoadedGroupColumnIsRefused(): void
    {
        $policy = new RoleAssignmentPolicy(['role_level' => 50]);

        $partiallyLoaded = new Role();
        // Alle Rechte-Spalten sind da: Nur die fehlende Gruppe darf der Grund sein.
        $partiallyLoaded->forceFill(['id' => 1, 'hierarchy_level' => 0] + array_fill_keys(Role::PERMISSIONS, 0));

        $this->assertFalse($policy->canAssign($partiallyLoaded));
        $this->assertSame([], $policy->assignableIds([$partiallyLoaded]));
    }

    /**
     * Dieselbe sichere Richtung für die Rechte-Spalten. Eine Rolle, deren
     * `can_*`-Spalten gar nicht geladen sind, las sich bisher als Rolle ohne
     * Rechte: `$role->{$permission} ?? false` liefert für ein nicht geladenes
     * Attribut `null`, die Schleife winkte jedes Recht durch und die Rolle war
     * vergebbar. Die Lücke, gegen die diese Prüfung überhaupt eingebaut wurde,
     * stand damit offen, sobald eine Aufrufstelle die Spalten enger auswählt -
     * und zwar lautlos. Jetzt gilt eine nicht geladene Spalte als gesetzt.
     */
    public function testRoleWithoutLoadedPermissionColumnsIsRefused(): void
    {
        $policy = new RoleAssignmentPolicy(['role_level' => 50, 'can_manage_roles' => true]);

        $partiallyLoaded = new Role();
        $partiallyLoaded->forceFill([
            'id' => 1,
            'hierarchy_level' => 0,
            'external_group' => null,
        ]);

        $this->assertFalse($policy->canAssign($partiallyLoaded));
        $this->assertSame([], $policy->assignableIds([$partiallyLoaded]));
    }

    /**
     * Fehlt nur eine einzelne Rechte-Spalte, wird ebenfalls abgewiesen - sonst
     * entschiede die Spaltenauswahl darüber, welche Rechte noch geprüft werden.
     */
    public function testRoleWithOneMissingPermissionColumnIsRefused(): void
    {
        $policy = new RoleAssignmentPolicy(['role_level' => 50]);

        $role = $this->role(10, []);
        $attributes = $role->getAttributes();
        unset($attributes['can_manage_roles']);

        $withoutOneColumn = new Role();
        $withoutOneColumn->forceFill($attributes);

        $this->assertFalse($policy->canAssign($withoutOneColumn));
    }

    /**
     * Dieselbe sichere Richtung für die Stufe selbst. Sie war die einzige
     * Angabe, die die Prüfung noch über `$role->hierarchy_level ?? 0` las, also
     * "im Zweifel Stufe 0" - und damit genau andersherum als die beiden übrigen
     * Spalten. Eine Rolle, deren Stufe eine engere Spaltenauswahl nicht
     * mitgeladen hätte, kam damit als unterste Stufe durch die Hierarchie-
     * Schranke, obwohl sie in Wahrheit darüber liegen kann. Jetzt gilt eine
     * nicht geladene Stufe als über der eigenen.
     */
    public function testRoleWithoutTheLoadedLevelColumnIsRefused(): void
    {
        $policy = new RoleAssignmentPolicy(['role_level' => 50]);

        $role = $this->role(10, []);
        $attributes = $role->getAttributes();
        unset($attributes['hierarchy_level']);

        $withoutLevel = new Role();
        $withoutLevel->forceFill($attributes);

        $this->assertFalse($policy->canAssign($withoutLevel));
        $this->assertSame([], $policy->assignableIds([$withoutLevel]));
    }

    /**
     * Eine geladene, aber leere Stufe bleibt Stufe 0 und damit vergebbar - der
     * Fall unterscheidet sich von der gar nicht geladenen Spalte, und nur
     * array_key_exists() hält die beiden auseinander.
     */
    public function testRoleWithLoadedButEmptyLevelStaysAssignable(): void
    {
        $policy = new RoleAssignmentPolicy(['role_level' => 50]);

        $role = $this->role(10, []);
        $attributes = $role->getAttributes();
        $attributes['hierarchy_level'] = null;

        $withNullLevel = new Role();
        $withNullLevel->forceFill($attributes);

        $this->assertTrue($policy->canAssign($withNullLevel));
    }

    public function testAssignableIdsFilterAList(): void
    {
        $policy = new RoleAssignmentPolicy(['role_level' => 50, 'can_manage_events' => true]);

        $roles = [
            $this->role(10, [], 1),
            $this->role(50, ['can_manage_finances'], 2),
            $this->role(60, [], 3),
            $this->role(40, ['can_manage_events'], 4),
        ];

        $this->assertSame([1, 4], $policy->assignableIds($roles));
    }

    /**
     * @param list<string> $permissions
     */
    private function role(int $level, array $permissions, int $id = 1, ?string $externalGroup = null): Role
    {
        $attributes = ['id' => $id, 'hierarchy_level' => $level, 'external_group' => $externalGroup];
        foreach (Role::PERMISSIONS as $permission) {
            $attributes[$permission] = in_array($permission, $permissions, true) ? 1 : 0;
        }

        $role = new Role();
        $role->forceFill($attributes);

        return $role;
    }
}
