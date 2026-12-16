<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Dauer eines Lieds in Sekunden, gepflegt in der Repertoire-Verwaltung.
 *
 * Leer heißt "nicht angegeben"; der Programmplaner zählt solche Lieder in der
 * Gesamtdauer nicht mit und weist sie aus.
 */
final class AddDurationSecondsToSongs extends AbstractMigration
{
    public function up(): void
    {
        $this->table('songs')
            ->addColumn('duration_seconds', 'integer', [
                'signed' => false,
                'null' => true,
                'default' => null,
                'after' => 'publisher',
            ])
            ->update();
    }

    public function down(): void
    {
        $this->table('songs')
            ->removeColumn('duration_seconds')
            ->update();
    }
}
