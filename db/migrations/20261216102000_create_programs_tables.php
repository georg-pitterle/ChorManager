<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Konzertprogramme: ein Ablauf pro Termin und seine Punkte.
 *
 * Ein Programm gehört zu genau einem Termin und verschwindet mit ihm. Sein
 * Projekt ist fest gewählt und wird beim Löschen des Projekts nur geleert - das
 * Programm soll nicht still mitgehen, nur weil jemand das Projekt aufräumt.
 * Ein Liedpunkt bleibt stehen, wenn das Lied gelöscht wird, und zeigt dann den
 * beim Einplanen gespeicherten Titel.
 *
 * Die Typen stehen als ENUM in der Datenbank (Muster wie
 * 20261029120000_require_known_song_resource_type) und spiegeln
 * `ProgramItem::TYPES`.
 */
final class CreateProgramsTables extends AbstractMigration
{
    private const TYPES = ['song', 'external_song', 'speech', 'break', 'changeover', 'other'];

    public function up(): void
    {
        $this->table('programs')
            ->addColumn('event_id', 'integer', ['null' => false])
            ->addColumn('project_id', 'integer', ['null' => true, 'default' => null])
            ->addColumn('created_by_user_id', 'integer', ['null' => true, 'default' => null])
            ->addTimestamps()
            ->addIndex(['event_id'], ['unique' => true, 'name' => 'programs_event_unique'])
            ->addForeignKey('event_id', 'events', 'id', ['delete' => 'CASCADE', 'update' => 'NO_ACTION'])
            ->addForeignKey('project_id', 'projects', 'id', ['delete' => 'SET_NULL', 'update' => 'NO_ACTION'])
            ->addForeignKey('created_by_user_id', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'NO_ACTION'])
            ->create();

        $this->table('program_items')
            ->addColumn('program_id', 'integer', ['null' => false, 'signed' => false])
            ->addColumn('position', 'integer', ['null' => false, 'signed' => false])
            ->addColumn('type', 'enum', ['values' => self::TYPES, 'null' => false])
            ->addColumn('song_id', 'integer', ['null' => true, 'default' => null])
            ->addColumn('title', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('composer', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('arranger', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('performers', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('duration_seconds', 'integer', ['null' => true, 'default' => null, 'signed' => false])
            ->addColumn('notes', 'text', ['null' => true, 'default' => null])
            ->addColumn('show_in_booklet', 'boolean', ['null' => false, 'default' => true])
            ->addIndex(['program_id', 'position'], ['name' => 'program_items_program_position_idx'])
            ->addForeignKey('program_id', 'programs', 'id', ['delete' => 'CASCADE', 'update' => 'NO_ACTION'])
            ->addForeignKey('song_id', 'songs', 'id', ['delete' => 'SET_NULL', 'update' => 'NO_ACTION'])
            ->create();
    }

    public function down(): void
    {
        // Programme sind im Betrieb geplante Abläufe, die nirgends sonst stehen.
        $programs = (int) ($this->fetchRow('SELECT COUNT(*) AS programs FROM programs')['programs'] ?? 0);
        if ($programs > 0) {
            throw new RuntimeException(sprintf(
                'Rückbau abgebrochen: Es gibt %d Konzertprogramm(e). Diese zuerst bewusst sichern oder löschen.',
                $programs
            ));
        }

        $this->table('program_items')->drop()->save();
        $this->table('programs')->drop()->save();
    }
}
