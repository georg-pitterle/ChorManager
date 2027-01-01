<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\TestCase;

/**
 * "Welche Stufe hält dieses Mitglied?" wird an einer Stelle beantwortet.
 *
 * Die Frage stand zweimal im Code: SessionAuthService schrieb sie beim Anmelden
 * in die Sitzung, UserEditPolicy stellte sie für das Ziel einer Bearbeitung -
 * jede mit eigener Schleife über `$user->roles`. Solange beide Abschriften
 * übereinstimmten, blieb jeder Test grün; der Fehler entstand erst, als eine
 * davon die nicht geladene Spalte anders deutete als die andere (Review-Lauf
 * 122, Antwort 1a).
 *
 * Die Antwort steht jetzt an `User::highestRoleLevel()` und liefert null, sobald
 * eine Rolle ihre Stufe gar nicht geladen hat. Was das null bedeutet, bleibt bei
 * den Aufrufern: Für die eigene Stufe der angemeldeten Person ist die unterste
 * Stufe die sichere Richtung, für die Stufe eines fremden Ziels die oberste.
 */
final class MemberRoleLevelHasOneSourceTest extends TestCase
{
    /**
     * Die Stellen, die die Stufe einer geladenen Rolle zuvor je selbst gelesen
     * haben. Sie dürfen die Spalte nicht mehr anfassen - sonst steht die Regel
     * wieder mehrfach da, und die Richtungen laufen beim nächsten Eingriff
     * erneut auseinander. Genau so ist der Befund aus Lauf 122 entstanden.
     *
     * Die Abfragen in UserController und RoleController stehen bewusst nicht in
     * dieser Liste: Sie filtern und sortieren über die Spalte in der Datenbank
     * (`where`, `orderBy`) und lesen sie nicht von einer geladenen Zeile.
     */
    private const LEVEL_READERS = [
        'src/Services/SessionAuthService.php',
        'src/Policies/UserEditPolicy.php',
        'src/Policies/RoleAssignmentPolicy.php',
    ];

    public function testARoleReportsItsLoadedLevel(): void
    {
        $role = new Role();
        $role->forceFill(['hierarchy_level' => 80]);

        $this->assertSame(80, $role->loadedHierarchyLevel());
    }

    /**
     * Eine geladene, aber leere Stufe bleibt Stufe 0: Die Spalte steht auf
     * `NOT NULL DEFAULT 0`, und nur array_key_exists() hält den fehlenden Wert
     * vom nicht geladenen auseinander.
     */
    public function testALoadedButEmptyLevelStaysZero(): void
    {
        $role = new Role();
        $role->forceFill(['hierarchy_level' => null]);

        $this->assertSame(0, $role->loadedHierarchyLevel());
    }

    public function testARoleWithoutTheLoadedColumnReportsNothing(): void
    {
        $this->assertNull((new Role())->loadedHierarchyLevel());
    }

    public function testTheHighestLevelOfAMemberIsTheMaximumOfItsRoles(): void
    {
        $this->assertSame(80, $this->member([10, 80, 50])->highestRoleLevel());
    }

    /**
     * Ohne Rolle gilt Stufe 0 - nicht "unbekannt". Ein Mitglied ohne Rolle hält
     * nichts über die reine Mitgliedschaft hinaus, und genau das ist die
     * Aussage.
     */
    public function testAMemberWithoutAnyRoleStaysAtZero(): void
    {
        $this->assertSame(0, $this->member([])->highestRoleLevel());
    }

    /**
     * Eine einzige Rolle ohne geladene Stufe macht die ganze Antwort unbekannt.
     * Das Maximum über eine Menge, von der ein Glied fehlt, ist keine Zahl -
     * und die höchste der übrigen Stufen zurückzugeben wäre genau die stille
     * Untertreibung, gegen die diese Stelle gebaut ist.
     */
    public function testOneRoleWithoutTheLoadedColumnMakesTheAnswerUnknown(): void
    {
        $member = $this->member([10]);
        $member->roles->push(new Role());

        $this->assertNull($member->highestRoleLevel());
    }

    public function testTheLevelIsReadThroughTheModelEverywhere(): void
    {
        $offenders = [];

        foreach (self::LEVEL_READERS as $relativePath) {
            $path = dirname(__DIR__, 3) . '/' . $relativePath;
            $source = file_get_contents($path);
            $this->assertIsString($source, $relativePath . ' ist nicht lesbar.');

            foreach (explode("\n", $source) as $index => $line) {
                $code = trim($line);
                // Kommentare nennen die Spalte weiterhin, und das sollen sie:
                // Dort steht, warum die Richtung so herum gewählt ist.
                if ($code === '' || str_starts_with($code, '*') || str_starts_with($code, '//')) {
                    continue;
                }

                if (str_contains($code, 'hierarchy_level')) {
                    $offenders[] = $relativePath . ':' . ($index + 1) . ' ' . $code;
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'Stattdessen User::highestRoleLevel() bzw. Role::loadedHierarchyLevel() aufrufen.'
        );
    }

    /**
     * Ein Mitglied mit genau diesen Rollenstufen, ohne Datenbank.
     *
     * @param list<int> $levels
     */
    private function member(array $levels): User
    {
        $roles = array_map(static function (int $level): Role {
            $role = new Role();
            $role->forceFill(['hierarchy_level' => $level]);

            return $role;
        }, $levels);

        $user = new User();
        $user->forceFill(['id' => 7]);
        $user->setRelation('roles', new Collection($roles));

        return $user;
    }
}
