<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Recht "Konzertprogramme verwalten" für das Modul Programme.
 *
 * Bestehende Rollen bekommen es nicht nachgetragen; wer es braucht, erhält es
 * in der Rollenverwaltung.
 */
final class AddCanManageProgramsToRoles extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(
            'ALTER TABLE roles ADD COLUMN can_manage_programs TINYINT(1) NOT NULL DEFAULT 0'
            . ' AFTER can_manage_polls;'
        );
    }

    public function down(): void
    {
        $this->execute('ALTER TABLE roles DROP COLUMN can_manage_programs;');
    }
}
