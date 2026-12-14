<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Trägt die eingeschlossenen Rechte in die Spalte nach, in der sie fehlen.
 *
 * Zwei Paare waren zum Zeitpunkt dieser Migration eingeschlossen: Finanzen
 * verwalten zieht Finanzen lesen mit, Sponsoring verwalten zieht eigene
 * Patenschaften anlegen mit. `SessionAuthService` setzt beide zur Anmeldung,
 * gespeichert wurde bisher nur das erste - `RoleController::buildPermissionFlags()`
 * hatte die Finanz-Regel handgeschrieben, die Sponsoring-Regel nirgends.
 *
 * Seit Lauf 56 wendet der Controller beide Regeln an. Das greift aber erst, wenn
 * jemand die Rolle das nächste Mal speichert; bis dahin zeigt die Rechte-Matrix
 * weiter zu wenig, denn sie liest die Spalte. Dieser Nachtrag holt die bestehenden
 * Rollen auf denselben Stand.
 *
 * Kein neues Recht entsteht dabei: Jede betroffene Rolle hält das kleinere Recht
 * im Betrieb schon, weil die Sitzung es aus dem Vollrecht ableitet. Verändert wird
 * allein die Spalte, aus der die Anzeige liest.
 *
 * ## Warum die Paare hier wörtlich stehen
 *
 * Bis zum Review-Lauf 104 las diese Migration `Role::IMPLIED_PERMISSIONS` und
 * baute ihre Anweisungen daraus. Sie war damit die einzige Migration im
 * Abschnitt, die eine Klasse aus `src/` einband - und das verschob nachträglich,
 * was sie tut. Käme dort ein drittes Paar dazu, dessen Spalte erst eine spätere
 * Migration anlegt, liefe dieser Nachtrag auf einer frischen Installation gegen
 * eine Spalte, die es an seiner Stelle der Kette noch nicht gibt, und
 * `phinx migrate` bräche ab. Bestehende Installationen merkten nichts davon,
 * weil er dort längst verbucht ist; getroffen hätte es genau neue Installationen
 * und die Testdatenbank.
 *
 * Die Paare stehen deshalb jetzt als eigene Konstante da - abgeschrieben von
 * `Role::IMPLIED_PERMISSIONS`, nicht von dort gelesen. Das ist die Linie aller
 * übrigen Migrationen: 20261210030000 schreibt die vier Takte wörtlich hin und
 * nennt `EventSeries::FREQUENCIES` nur im Kommentar.
 * `MigrationHasNoApplicationClassTest` hält sie seither fest.
 *
 * **Kommt ein drittes Paar dazu, gehört sein Nachtrag in eine eigene Migration**,
 * zusammen mit der Spalte, die es braucht. Dieser Nachtrag hier bleibt, was er
 * ist: die Aussage über den Stand vom Oktober 2026.
 */
final class StoreImpliedRolePermissions extends AbstractMigration
{
    /**
     * Die Anweisung steht als Konstante da, damit
     * `Tests\Feature\RoleImpliedPermissionsFeatureTest` genau die prüfen kann, die
     * auch läuft - dasselbe Vorgehen wie bei den Zählabfragen der destruktiven
     * Migrationen.
     */
    public const BACKFILL_SQL = 'UPDATE roles SET %2$s = 1 WHERE %1$s = 1 AND %2$s = 0';

    /**
     * Die eingeschlossenen Rechte, wie `Role::IMPLIED_PERMISSIONS` sie im Oktober
     * 2026 nannte: je Zeile das Vollrecht und das kleinere Recht, das es mitzieht.
     *
     * @var list<array{0: string, 1: string}>
     */
    public const BACKFILLED_PAIRS = [
        ['can_manage_finances', 'can_read_finances'],
        ['can_manage_sponsoring', 'can_create_own_sponsorships'],
    ];

    /**
     * Die Anweisungen dieses Nachtrags, ein Paar je Zeile.
     *
     * @return list<string>
     */
    public static function statements(): array
    {
        $statements = [];

        foreach (self::BACKFILLED_PAIRS as [$full, $implied]) {
            $statements[] = sprintf(self::BACKFILL_SQL, $full, $implied);
        }

        return $statements;
    }

    public function up(): void
    {
        foreach (self::statements() as $statement) {
            $this->execute($statement . ';');
        }
    }

    /**
     * Bewusst ohne Rückbau.
     *
     * Die Spalte sagt nach dem Nachtrag nicht mehr, ob das kleinere Recht
     * ausdrücklich angehakt oder aus dem Vollrecht abgeleitet wurde. Ein `SET ... = 0`
     * träfe deshalb auch jede Rolle, die es von Hand bekommen hat - es würde Rechte
     * wegnehmen, die jemand mit Absicht vergeben hat. Und zu gewinnen wäre nichts:
     * Im Betrieb hält die Rolle das Recht ohnehin weiter, die Sitzung leitet es
     * aus dem Vollrecht ab.
     */
    public function down(): void
    {
    }
}
