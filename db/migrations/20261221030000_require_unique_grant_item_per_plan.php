<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Ein Posten steht im Kostenplan eines Förderprojekts höchstens einmal.
 *
 * Gesichert hat das bisher niemand. `GrantProjectController::planLines()` baut
 * je Formularzeile einen Eintrag, ohne auf Doppelung zu sehen, und
 * `GrantPersistence::replacePlan()` schreibt, was es bekommt. Die Plantabelle
 * bietet jede Zeile mit derselben vollen Postenauswahl an - denselben Posten
 * zweimal zu wählen ist also ein naheliegender Fehlgriff. Danach zeigt die
 * Plantabelle den Posten doppelt, und beim Bearbeiten ist nicht zu sehen,
 * welche Zeile welche ist. Die Abrechnung zählt beide zusammen
 * (`GrantSettlementService::settle()` summiert je Posten), die Summe stimmt
 * also - der Plan selbst ist das Problem, nicht die Rechnung.
 *
 * Dieselbe Lücke wurde für `roles.name` (20261123120000), `event_types.name`
 * (20261123130000), `sponsor_packages.name` (20261130120000) und den
 * Dateinamen je Ordner (20261214040000) schon geschlossen. Gefunden im
 * rotierenden Review-Lauf 111, entschieden in der Nacharbeit dazu: abweisen,
 * nicht zusammenzählen. Zusammenzählen müsste eine der beiden Notizen
 * wegwerfen, und welche, sagt der Datenbestand nicht.
 *
 * ## Warum die beiden Spalten vorher NOT NULL werden
 *
 * `20261218101000` hat sie ohne `'null' => false` angelegt; Phinx macht eine
 * Spalte dann nullbar. Für einen eindeutigen Schlüssel ist das entscheidend:
 * Zwei NULL gelten in MySQL als verschieden. Ein Schlüssel über zwei nullbare
 * Spalten ließe also beliebig viele Zeilen mit leerem Posten im selben Plan
 * durch und hielte genau das nicht, was er verspricht. Erreichbar war das
 * ohnehin nie - Controller und Modell setzen beide Werte immer -, aber eine
 * Zusicherung, die von der Anwendung abhängt, ist hier gerade das, was
 * abgelöst werden soll.
 *
 * ## Warum der alte Index weicht
 *
 * `idx_grant_plan_items_project` aus 20261218101000 steht auf
 * `(grant_project_id)` und ist damit das führende Teilstück des neuen
 * Schlüssels. Jede Abfrage, die ihn benutzt hat, kann den neuen benutzen, und
 * der Fremdschlüssel auf `grant_projects` bleibt gedeckt - erst kommt der neue
 * Schlüssel, dann geht der alte. Bliebe er stehen, wäre er genau der
 * überflüssige Index, auf den der rotierende Lauf diesen Abschnitt jedes Mal
 * absucht.
 */
final class RequireUniqueGrantItemPerPlan extends AbstractMigration
{
    /**
     * Die Posten, die in einem Plan mehr als einmal stehen, und die Zeilen ohne
     * Projekt oder ohne Posten.
     *
     * `private` wie bei 20261214040000 und aus demselben Grund: Hier steht kein
     * Datenverlust bevor. Wäre das Prädikat falsch, verweigerte MySQL Index
     * oder `NOT NULL` von selbst; die Zählung macht daraus nur eine Meldung,
     * die sagt, was zu bereinigen ist. Zusammengeführt oder gefüllt wird
     * nichts - welche der beiden Zeilen die gewollte ist und zu welchem Projekt
     * eine Zeile ohne Projekt gehörte, sagt der Datenbestand nicht.
     */
    private const DUPLICATE_PLAN_ITEMS_SQL = <<<'SQL'
        SELECT grant_project_id, grant_item_id, COUNT(*) AS copies
        FROM grant_project_plan_items
        GROUP BY grant_project_id, grant_item_id
        HAVING copies > 1
        ORDER BY grant_project_id, grant_item_id
        SQL;

    private const INCOMPLETE_PLAN_ITEMS_SQL = <<<'SQL'
        SELECT COUNT(*) AS rows_left
        FROM grant_project_plan_items
        WHERE grant_project_id IS NULL OR grant_item_id IS NULL
        SQL;

    private const UNIQUE_INDEX = 'uq_grant_plan_items_project_item';

    private const PROJECT_INDEX = 'idx_grant_plan_items_project';

    public function up(): void
    {
        // Beide Prüfungen vor dem verengenden Schritt, und beide, bevor
        // irgendetwas am Schema steht: Bricht eine ab, ist die Tabelle
        // unverändert statt halb umgebaut.
        $this->assertNoIncompleteRows();
        $this->assertNoDuplicates();

        $this->table('grant_project_plan_items')
            ->changeColumn('grant_project_id', 'integer', ['signed' => false, 'null' => false])
            ->changeColumn('grant_item_id', 'integer', ['signed' => false, 'null' => false])
            ->addIndex(['grant_project_id', 'grant_item_id'], [
                'unique' => true,
                'name' => self::UNIQUE_INDEX,
            ])
            ->update();

        // Erst jetzt, damit der Fremdschlüssel auf grant_projects nie ohne
        // deckenden Index dasteht.
        $this->table('grant_project_plan_items')
            ->removeIndexByName(self::PROJECT_INDEX)
            ->update();
    }

    public function down(): void
    {
        // Keine Zählung nötig: Es geht kein Wert verloren, nur die Zusicherung.
        // Wieder in umgekehrter Reihenfolge - der alte Index steht, bevor der
        // neue geht.
        $this->table('grant_project_plan_items')
            ->addIndex(['grant_project_id'], ['name' => self::PROJECT_INDEX])
            ->update();

        $this->table('grant_project_plan_items')
            ->removeIndexByName(self::UNIQUE_INDEX)
            ->changeColumn('grant_project_id', 'integer', ['signed' => false, 'null' => true])
            ->changeColumn('grant_item_id', 'integer', ['signed' => false, 'null' => true])
            ->update();
    }

    private function assertNoDuplicates(): void
    {
        $duplicates = $this->fetchAll(self::DUPLICATE_PLAN_ITEMS_SQL);
        if ($duplicates === []) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Eindeutiger Schlüssel auf grant_project_plan_items nicht angelegt: %s. Diese Zeilen '
            . 'zuerst bewusst selbst zusammenführen - welcher Betrag und welche Notiz die '
            . 'gewollten sind, sagt der Datenbestand nicht.',
            implode(', ', array_map(
                static fn (array $row): string => sprintf(
                    'Posten %d in Förderprojekt %d (%dx)',
                    (int) $row['grant_item_id'],
                    (int) $row['grant_project_id'],
                    (int) $row['copies']
                ),
                $duplicates
            ))
        ));
    }

    private function assertNoIncompleteRows(): void
    {
        $rowsLeft = (int) ($this->fetchRow(self::INCOMPLETE_PLAN_ITEMS_SQL)['rows_left'] ?? 0);
        if ($rowsLeft === 0) {
            return;
        }

        throw new RuntimeException(sprintf(
            'NOT NULL auf grant_project_plan_items nicht gesetzt: %d Zeile(n) ohne Förderprojekt '
            . 'oder ohne Posten. Diese zuerst bewusst selbst zuordnen oder entfernen - wohin sie '
            . 'gehören, sagt der Datenbestand nicht.',
            $rowsLeft
        ));
    }
}
