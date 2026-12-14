<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Geräte, die Push-Nachrichten empfangen: ein Eintrag je Browser.
 *
 * - endpoint: die Adresse beim Push-Dienst des Browserherstellers. Sie kann
 *   länger als 255 Zeichen sein, deshalb TEXT; eindeutig ist sie über
 *   endpoint_hash (SHA-256), weil MySQL TEXT nicht direkt eindeutig indiziert.
 * - public_key / auth_token: die Schlüssel des Browsers (p256dh, auth), mit
 *   denen der Inhalt Ende-zu-Ende verschlüsselt wird.
 * - user_agent: gekürzt, nur zur Anzeige.
 * - last_success_at: wann zuletzt eine Nachricht zugestellt wurde.
 *
 * Das Gerät gehört der zuletzt angemeldeten Person: Meldet sich auf demselben
 * Browser jemand anderes an, wandert die Zeile (Upsert über endpoint_hash).
 */
final class CreatePushSubscriptions extends AbstractMigration
{
    public function up(): void
    {
        $this->table('push_subscriptions')
            // users.id stammt aus der SQL-Zeit und ist signed.
            ->addColumn('user_id', 'integer', ['null' => false])
            ->addColumn('endpoint', 'text', ['null' => false])
            ->addColumn('endpoint_hash', 'char', ['limit' => 64, 'null' => false])
            ->addColumn('public_key', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('auth_token', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('user_agent', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('created_at', 'datetime', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('last_success_at', 'datetime', ['null' => true, 'default' => null])
            ->addIndex(['endpoint_hash'], ['unique' => true])
            ->addIndex(['user_id'])
            ->addForeignKey('user_id', 'users', 'id', ['delete' => 'CASCADE', 'update' => 'NO_ACTION'])
            ->create();
    }

    public function down(): void
    {
        // Prüfung vor dem Löschen: Die angemeldeten Geräte kamen im Betrieb dazu
        // und stehen nirgends sonst; ohne sie müsste jedes Mitglied Push neu
        // einschalten.
        $rowsLeft = (int) ($this->fetchRow(
            'SELECT COUNT(*) AS rows_left FROM push_subscriptions'
        )['rows_left'] ?? 0);

        if ($rowsLeft > 0) {
            throw new RuntimeException(sprintf(
                'Rückbau abgebrochen: push_subscriptions enthält %d Zeile(n), die mit der Tabelle '
                    . 'unwiederbringlich weg wären. Diese zuerst bewusst selbst entfernen.',
                $rowsLeft
            ));
        }

        $this->table('push_subscriptions')->drop()->save();
    }
}
