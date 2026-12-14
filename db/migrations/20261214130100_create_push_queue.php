<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Warteschlange für Push-Nachrichten: eine Zeile je Gerät und Nachricht.
 *
 * Je Gerät statt je Person, damit ein vorübergehender Fehler bei einem Gerät
 * nicht dazu führt, dass die anderen Geräte derselben Person die Nachricht
 * beim nächsten Versuch doppelt bekommen. Verschwindet das Gerät, fallen seine
 * Zeilen per Fremdschlüssel mit.
 *
 * payload trägt title, body, url und tag - genau das, was der Service Worker
 * anzeigt; der Versand muss nichts nachschlagen.
 */
final class CreatePushQueue extends AbstractMigration
{
    public function up(): void
    {
        $this->table('push_queue')
            // push_subscriptions.id hat Phinx angelegt, also unsigned.
            ->addColumn('push_subscription_id', 'integer', ['null' => false, 'signed' => false])
            ->addColumn('notification_type', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('payload', 'json', ['null' => false])
            ->addColumn('status', 'enum', [
                'values' => ['pending', 'sending', 'sent', 'failed', 'dead'],
                'default' => 'pending',
                'null' => false,
            ])
            ->addColumn('attempts', 'integer', ['null' => false, 'default' => 0, 'signed' => false])
            ->addColumn('max_attempts', 'integer', ['null' => false, 'default' => 3, 'signed' => false])
            ->addColumn('next_attempt_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('last_error', 'string', ['limit' => 500, 'null' => true, 'default' => null])
            ->addTimestamps()
            ->addColumn('sent_at', 'datetime', ['null' => true, 'default' => null])
            ->addIndex(['status', 'next_attempt_at'])
            ->addForeignKey('push_subscription_id', 'push_subscriptions', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
            ])
            ->create();
    }

    public function down(): void
    {
        // Prüfung vor dem Löschen: Noch nicht zugestellte Nachrichten wären mit
        // der Tabelle weg, ohne dass jemand davon erfährt.
        $rowsLeft = (int) ($this->fetchRow(
            'SELECT COUNT(*) AS rows_left FROM push_queue'
        )['rows_left'] ?? 0);

        if ($rowsLeft > 0) {
            throw new RuntimeException(sprintf(
                'Rückbau abgebrochen: push_queue enthält %d Zeile(n), die mit der Tabelle '
                    . 'unwiederbringlich weg wären. Diese zuerst bewusst selbst entfernen.',
                $rowsLeft
            ));
        }

        $this->table('push_queue')->drop()->save();
    }
}
