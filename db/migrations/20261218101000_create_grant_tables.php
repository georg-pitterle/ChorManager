<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateGrantTables extends AbstractMigration
{
    /** Die Startposten in ihrer Reihenfolge (sort_order 10, 20, ...). */
    public const START_ITEMS = [
        'Chorleiterhonorar',
        'Raummiete Proben',
        'Notenkauf',
        'probenrelevantes Material',
        'Instrumente',
        'Technik-Equipment',
        'Chorbekleidung',
        'Ausbildung/Workshop',
        'Honorare Mitwirkende',
        'Raummiete Konzert',
        'Technik/Beleuchtung',
        'Aufnahmen',
        'Werbung',
        'Gebühren (AKM)',
        'Fahrtkosten',
        'Nächtigung',
        'Sonstiges',
    ];

    /**
     * Zählt die Posten, die nicht aus `up()` stammen: ein hinzugefügter oder
     * umbenannter Posten steht nirgends sonst und wäre mit der Tabelle weg.
     * Die unberührten Startposten zählen nicht mit.
     *
     * Eine Methode statt Konstante, weil die Namensliste aus START_ITEMS kommt;
     * DestructiveMigrationGuardTest prüft genau diese Anweisung.
     */
    public static function customItemsSql(): string
    {
        $names = array_map(static fn(string $name): string => "'" . $name . "'", self::START_ITEMS);

        return 'SELECT COUNT(*) AS rows_left FROM grant_items WHERE name NOT IN (' . implode(', ', $names) . ')';
    }

    public function up(): void
    {
        $this->table('grant_items')
            ->addColumn('name', 'string', ['limit' => 100])
            ->addColumn('sort_order', 'integer', ['default' => 0])
            ->addColumn('is_active', 'boolean', ['default' => true])
            ->addIndex(['name'], ['unique' => true, 'name' => 'uq_grant_items_name'])
            ->create();

        $order = 10;
        foreach (self::START_ITEMS as $name) {
            $this->table('grant_items')->insert([
                'name' => $name,
                'sort_order' => $order,
                'is_active' => 1,
            ])->save();
            $order += 10;
        }

        // finances.id und finance_groups.id stammen aus der SQL-Zeit (int signed),
        // grant_items.id ist von Phinx (unsigned): die Fremdschlüsselspalten
        // müssen dem Ziel grant_items.id folgen.
        $this->table('finance_groups')
            ->addColumn('grant_item_id', 'integer', ['null' => true, 'default' => null, 'signed' => false])
            ->addIndex(['grant_item_id'], ['name' => 'idx_finance_groups_grant_item_id'])
            ->addForeignKey('grant_item_id', 'grant_items', 'id', [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
            ])
            ->update();

        $this->table('finances')
            ->addColumn('grant_item_id', 'integer', ['null' => true, 'default' => null, 'signed' => false])
            ->addIndex(['grant_item_id'], ['name' => 'idx_finances_grant_item_id'])
            ->addForeignKey('grant_item_id', 'grant_items', 'id', [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
            ])
            ->update();

        // finance_groups.id ist signed: finance_group_id folgt dem Ziel.
        $this->table('grant_projects')
            ->addColumn('name', 'string', ['limit' => 150])
            ->addColumn('finance_group_id', 'integer')
            ->addColumn('start_date', 'date', ['null' => true, 'default' => null])
            ->addColumn('end_date', 'date', ['null' => true, 'default' => null])
            ->addColumn('notes', 'text', ['null' => true, 'default' => null])
            ->addIndex(['finance_group_id'], ['unique' => true, 'name' => 'uq_grant_projects_finance_group'])
            ->addForeignKey('finance_group_id', 'finance_groups', 'id', [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
            ])
            ->create();

        $this->table('grant_project_plan_items')
            ->addColumn('grant_project_id', 'integer', ['signed' => false])
            ->addColumn('grant_item_id', 'integer', ['signed' => false])
            ->addColumn('planned_amount', 'decimal', ['precision' => 10, 'scale' => 2, 'default' => '0.00'])
            ->addColumn('note', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('sort_order', 'integer', ['default' => 0])
            ->addIndex(['grant_project_id'], ['name' => 'idx_grant_plan_items_project'])
            ->addIndex(['grant_item_id'], ['name' => 'idx_grant_plan_items_item'])
            ->addForeignKey('grant_project_id', 'grant_projects', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
            ])
            ->addForeignKey('grant_item_id', 'grant_items', 'id', [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
            ])
            ->create();
    }

    public function down(): void
    {
        // Prüfung vor jedem Löschen: Projekte, Kostenpläne und die Zuordnung von
        // Posten zu Buchungen und Gruppen entstanden im Betrieb und stehen
        // nirgends sonst, ebenso hinzugefügte oder umbenannte Posten. Die unberührten
        // Startposten aus `up()` zählen nicht mit.
        $checks = [
            'grant_projects' => 'SELECT COUNT(*) AS rows_left FROM grant_projects',
            'grant_items (eigene oder umbenannte Posten)' => self::customItemsSql(),
            'grant_project_plan_items' => 'SELECT COUNT(*) AS rows_left FROM grant_project_plan_items',
            'finances.grant_item_id' => 'SELECT COUNT(*) AS rows_left FROM finances WHERE grant_item_id IS NOT NULL',
            'finance_groups.grant_item_id' =>
                'SELECT COUNT(*) AS rows_left FROM finance_groups WHERE grant_item_id IS NOT NULL',
        ];

        foreach ($checks as $label => $sql) {
            $rowsLeft = (int) ($this->fetchRow($sql)['rows_left'] ?? 0);
            if ($rowsLeft > 0) {
                throw new RuntimeException(sprintf(
                    'Rückbau abgebrochen: %s enthält %d Eintrag/Einträge, die mit dem Rückbau '
                        . 'unwiederbringlich weg wären. Diese zuerst bewusst selbst entfernen.',
                    $label,
                    $rowsLeft
                ));
            }
        }

        $this->table('grant_project_plan_items')->drop()->update();
        $this->table('grant_projects')->drop()->update();

        $this->table('finances')
            ->dropForeignKey('grant_item_id')
            ->removeIndexByName('idx_finances_grant_item_id')
            ->removeColumn('grant_item_id')
            ->update();

        $this->table('finance_groups')
            ->dropForeignKey('grant_item_id')
            ->removeIndexByName('idx_finance_groups_grant_item_id')
            ->removeColumn('grant_item_id')
            ->update();

        $this->table('grant_items')->drop()->update();
    }
}
