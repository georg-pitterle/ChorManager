<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Ganztägige Termine ("Blocker", deren Uhrzeit noch nicht feststeht). Beginn
 * und Ende bleiben Zeitpunkte - ein ganztägiger Termin läuft von 00:00:00 am
 * ersten bis 23:59:59 am letzten Tag -, damit Sortierung, Anmeldeschluss und
 * "vergangen/kommend" unverändert rechnen. Das Kennzeichen sagt nur der
 * Anzeige, dass sie statt Uhrzeiten "ganztägig" schreiben soll.
 */
final class AddIsAllDayToEvents extends AbstractMigration
{
    public function up(): void
    {
        $this->table('events')
            ->addColumn('is_all_day', 'boolean', ['default' => false, 'null' => false, 'after' => 'ends_at'])
            ->update();
    }

    public function down(): void
    {
        $this->table('events')
            ->removeColumn('is_all_day')
            ->update();
    }
}
