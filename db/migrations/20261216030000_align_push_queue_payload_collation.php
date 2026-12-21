<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Holt `push_queue.payload` in die Kollation des Schemas zurück.
 *
 * 20261214130100 hat die Spalte als Phinx-Typ `json` angelegt. In MariaDB ist
 * `JSON` nur ein anderer Name für `LONGTEXT CHARACTER SET utf8mb4 COLLATE
 * utf8mb4_bin` samt `CHECK (json_valid(...))` - die Spalte kam damit als
 * einzige im Schema auf `utf8mb4_bin` heraus, während alles andere seit
 * 20260923140000 auf `utf8mb4_unicode_ci` steht.
 *
 * `SchemaCollationIsUniformTest` hat das gemeldet, und zu Recht: Ein JOIN oder
 * ein Vergleich über zwei Textspalten verschiedener Kollation bricht zur
 * Laufzeit mit "Illegal mix of collations" ab. Die übrigen Nutzlasten im
 * Schema stehen deshalb als `text` da (`mail_queue.payload_json`,
 * `mail_delivery_events.raw_payload`); diese zieht nach.
 *
 * `LONGTEXT` bleibt die Länge - nur die Kollation ändert sich, damit kein
 * Bestand gekürzt werden kann. Die Prüfung auf gültiges JSON legt die
 * Migration anschließend von Hand wieder an: MariaDB hängt sie allein am Typ
 * `JSON` auf, und beim Typwechsel fiele sie sonst weg.
 */
final class AlignPushQueuePayloadCollation extends AbstractMigration
{
    private const SCHEMA_COLLATION = 'utf8mb4_unicode_ci';

    private const JSON_COLLATION = 'utf8mb4_bin';

    public function up(): void
    {
        $this->changePayloadCollation(self::SCHEMA_COLLATION);
    }

    /**
     * Zurück auf die Kollation, die der Typ `JSON` mitbringt. Kein Inhalt geht
     * dabei verloren: Es ändert sich nur, wie die Spalte verglichen wird.
     */
    public function down(): void
    {
        $this->changePayloadCollation(self::JSON_COLLATION);
    }

    private function changePayloadCollation(string $collation): void
    {
        $this->table('push_queue')
            ->changeColumn('payload', 'text', [
                'limit' => MysqlAdapter::TEXT_LONG,
                'null' => false,
                'collation' => $collation,
            ])
            ->update();

        // Der Typwechsel nimmt die an `JSON` hängende Prüfung mit; ohne sie
        // stünde in der Spalte irgendwann etwas, das der Versand nicht lesen
        // kann. Der Name ist fest, damit der Rückbau sie wiederfindet.
        // `DROP CONSTRAINT IF EXISTS` kennt nur MariaDB; MySQL bricht daran mit
        // einem Syntaxfehler ab. Ob die Prüfung schon da ist, sagt deshalb
        // information_schema (NoMariaDbOnlyIfExistsTest). Weggeworfen wird sie
        // mit `DROP CONSTRAINT` - `DROP CHECK` kennt umgekehrt nur MySQL
        // (NoMySqlOnlyDropCheckTest).
        if ($this->payloadCheckExists()) {
            $this->execute('ALTER TABLE `push_queue` DROP CONSTRAINT `push_queue_payload_json`');
        }
        $this->execute(
            'ALTER TABLE `push_queue` ADD CONSTRAINT `push_queue_payload_json` CHECK (json_valid(`payload`))'
        );
    }

    private function payloadCheckExists(): bool
    {
        $row = $this->fetchRow(
            "SELECT COUNT(*) AS checks FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE()
               AND TABLE_NAME = 'push_queue'
               AND CONSTRAINT_NAME = 'push_queue_payload_json'
               AND CONSTRAINT_TYPE = 'CHECK'"
        );

        return (int) ($row['checks'] ?? 0) > 0;
    }
}
