<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Was die Anwendung an den Fördertabellen als Pflichtfeld behandelt, sagt jetzt
 * auch die Datenbank.
 *
 * `20261218101000` hat die Spalten ohne `'null' => false` angelegt, und Phinx
 * macht eine Spalte dann nullbar. Herausgekommen sind sieben Spalten, die
 * `NULL` erlauben, obwohl kein Schreibweg sie je leer lässt:
 *
 * - `grant_items.name` - darauf steht ein eindeutiger Schlüssel, und
 *   `GrantItemController` prüft ihn als Pflichtfeld. Zwei Zeilen mit `NULL`
 *   kämen am Schlüssel trotzdem vorbei, weil zwei `NULL` in MySQL als
 *   verschieden gelten.
 * - `grant_items.sort_order`, `grant_items.is_active` - `scopeOrdered()`
 *   sortiert nach dem einen, `GrantQuery::items(true)` filtert nach dem
 *   anderen. Eine Zeile mit `NULL` stünde an unbestimmter Stelle und wäre
 *   weder sichtbar noch ausgeblendet.
 * - `grant_projects.name`, `grant_projects.finance_group_id` - ohne Gruppe
 *   findet `GrantSettlementService::settle()` keine einzige Ausgabe, und der
 *   eindeutige Schlüssel auf der Gruppe ließe beliebig viele Projekte ohne
 *   Gruppe zu.
 * - `grant_project_plan_items.planned_amount`,
 *   `grant_project_plan_items.sort_order` - `DecimalCents::parse()` bekäme
 *   einen leeren Wert, und die Planzeilen stünden in unbestimmter Reihenfolge.
 *
 * Erreichbar war keine dieser Lücken: `GrantPersistence` setzt bei jedem
 * Schreibweg alle Werte, der Seed ebenso. Genau das ist der Grund, sie
 * trotzdem zu schließen - eine Zusicherung, die allein an der Anwendung hängt,
 * hält nur so lange, wie niemand einen zweiten Schreibweg baut. Dieselbe
 * Begründung trägt schon 20261221030000, das die beiden Fremdschlüssel des
 * Kostenplans festgezogen hat; gefunden wurden beide im rotierenden
 * Review-Lauf 111.
 *
 * Freiwillig und deshalb weiter nullbar bleiben `grant_projects.start_date`,
 * `end_date` und `notes` sowie `grant_project_plan_items.note`.
 */
final class RequireMandatoryGrantColumns extends AbstractMigration
{
    /**
     * Die Spalten je Tabelle, die `NOT NULL` werden. Die Prüfung vor dem
     * verengenden Schritt baut ihre Zählung aus derselben Liste, damit beide
     * nicht auseinanderlaufen können.
     *
     * @var array<string, list<string>>
     */
    private const MANDATORY = [
        'grant_items' => ['name', 'sort_order', 'is_active'],
        'grant_projects' => ['name', 'finance_group_id'],
        'grant_project_plan_items' => ['planned_amount', 'sort_order'],
    ];

    public function up(): void
    {
        // Prüfung vor dem verengenden Schritt, und zwar für alle drei Tabellen,
        // bevor die erste angefasst wird: Bricht eine ab, steht das Schema
        // unverändert da statt halb umgebaut. MySQL würde eine Zeile mit NULL
        // beim MODIFY stillschweigend auf 0 oder '' setzen - der Wert wäre weg,
        // ohne dass es jemandem auffällt.
        foreach (array_keys(self::MANDATORY) as $table) {
            $this->assertNoNullRows($table);
        }

        $this->table('grant_items')
            ->changeColumn('name', 'string', ['limit' => 100, 'null' => false])
            ->changeColumn('sort_order', 'integer', ['null' => false, 'default' => 0])
            ->changeColumn('is_active', 'boolean', ['null' => false, 'default' => true])
            ->update();

        // finance_groups.id stammt aus der SQL-Zeit und ist signed - die
        // Fremdschlüsselspalte folgt dem Ziel und bleibt es auch.
        $this->table('grant_projects')
            ->changeColumn('name', 'string', ['limit' => 150, 'null' => false])
            ->changeColumn('finance_group_id', 'integer', ['null' => false])
            ->update();

        $this->table('grant_project_plan_items')
            ->changeColumn('planned_amount', 'decimal', [
                'precision' => 10,
                'scale' => 2,
                'null' => false,
                'default' => '0.00',
            ])
            ->changeColumn('sort_order', 'integer', ['null' => false, 'default' => 0])
            ->update();
    }

    public function down(): void
    {
        // Keine Zählung nötig: Es geht kein Wert verloren, nur die Zusicherung.
        $this->table('grant_project_plan_items')
            ->changeColumn('planned_amount', 'decimal', [
                'precision' => 10,
                'scale' => 2,
                'null' => true,
                'default' => '0.00',
            ])
            ->changeColumn('sort_order', 'integer', ['null' => true, 'default' => 0])
            ->update();

        $this->table('grant_projects')
            ->changeColumn('name', 'string', ['limit' => 150, 'null' => true, 'default' => null])
            ->changeColumn('finance_group_id', 'integer', ['null' => true, 'default' => null])
            ->update();

        $this->table('grant_items')
            ->changeColumn('name', 'string', ['limit' => 100, 'null' => true, 'default' => null])
            ->changeColumn('sort_order', 'integer', ['null' => true, 'default' => 0])
            ->changeColumn('is_active', 'boolean', ['null' => true, 'default' => true])
            ->update();
    }

    private function assertNoNullRows(string $table): void
    {
        $columns = self::MANDATORY[$table];
        $condition = implode(' OR ', array_map(
            static fn (string $column): string => '`' . $column . '` IS NULL',
            $columns
        ));

        $rowsLeft = (int) ($this->fetchRow(
            'SELECT COUNT(*) AS rows_left FROM `' . $table . '` WHERE ' . $condition
        )['rows_left'] ?? 0);

        if ($rowsLeft === 0) {
            return;
        }

        throw new RuntimeException(sprintf(
            'NOT NULL auf %s nicht gesetzt: %d Zeile(n) ohne %s. Diese zuerst bewusst selbst '
            . 'füllen - womit, sagt der Datenbestand nicht, und das MODIFY würde den leeren Wert '
            . 'stillschweigend durch 0 oder "" ersetzen.',
            $table,
            $rowsLeft,
            implode(' / ', $columns)
        ));
    }
}
