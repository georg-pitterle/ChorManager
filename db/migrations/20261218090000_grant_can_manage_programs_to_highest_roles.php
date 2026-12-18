<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Recht "Konzertprogramme verwalten" für die Rollen mit dem höchsten Level.
 *
 * 20261216100000 legte die Spalte mit 0 an und verließ sich auf das Setup. Das
 * Setup findet aber die per Migration angelegte Rolle "Admin" und übernimmt
 * deren Werte - auf einer frischen Installation hatte das Recht damit niemand.
 * Vergeben wird wie bei 20261007090000 nach Level, nicht nach Rollennamen:
 * Rollen sind pro Installation frei benannt.
 */
final class GrantCanManageProgramsToHighestRoles extends AbstractMigration
{
    /**
     * Die abgeleitete Tabelle ist nötig: MySQL erlaubt in einem UPDATE keine
     * Unterabfrage auf dieselbe Tabelle (Fehler 1093).
     */
    public const GRANT_SQL = 'UPDATE roles SET can_manage_programs = 1 WHERE hierarchy_level = '
        . '(SELECT max_level FROM (SELECT MAX(hierarchy_level) AS max_level FROM roles) AS highest)';

    public function up(): void
    {
        $this->execute(self::GRANT_SQL . ';');
    }

    public function down(): void
    {
        // Kein Entzug: Wer das Recht inzwischen bewusst über die Rollenmatrix
        // bekommen hat, ist von den hier gesetzten Rollen nicht zu unterscheiden.
        // Die Spalte selbst entfernt 20261216100000 beim Rückbau.
    }
}
