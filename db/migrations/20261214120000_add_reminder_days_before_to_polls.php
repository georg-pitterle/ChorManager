<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Erinnerung an Umfragen: Wie viele Tage vor der Frist alle aus der Zielgruppe,
 * die noch nicht abgestimmt haben, eine Erinnerung bekommen. 0 heißt aus.
 *
 * Die Vorgabe 3 gilt auch für bestehende Umfragen - wer abstimmen soll und es
 * noch nicht hat, profitiert bei einer laufenden Umfrage genauso davon.
 */
final class AddReminderDaysBeforeToPolls extends AbstractMigration
{
    public function up(): void
    {
        $this->table('polls')
            ->addColumn('reminder_days_before', 'integer', [
                'null' => false,
                'default' => 3,
                'signed' => false,
                'limit' => \Phinx\Db\Adapter\MysqlAdapter::INT_TINY,
                'after' => 'closes_at',
            ])
            ->update();
    }

    public function down(): void
    {
        $this->table('polls')->removeColumn('reminder_days_before')->update();
    }
}
