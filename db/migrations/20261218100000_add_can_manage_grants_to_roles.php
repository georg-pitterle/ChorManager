<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Recht "Förderungen verwalten" für das Modul Förderungen.
 *
 * Bestehende Rollen bekommen es nicht nachgetragen; wer es braucht, erhält es
 * in der Rollenverwaltung.
 */
final class AddCanManageGrantsToRoles extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(
            'ALTER TABLE roles ADD COLUMN can_manage_grants TINYINT(1) NOT NULL DEFAULT 0'
            . ' AFTER can_manage_programs;'
        );
    }

    public function down(): void
    {
        $this->execute('ALTER TABLE roles DROP COLUMN can_manage_grants;');
    }
}
