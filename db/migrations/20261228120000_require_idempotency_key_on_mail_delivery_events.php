<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Der Idempotenzschlüssel einer Provider-Rückmeldung darf nicht leer sein.
 *
 * Auf `mail_delivery_events.idempotency_key` steht seit 20260420111000 ein
 * eindeutiger Schlüssel, und der ist der ganze Grund der Spalte: Über ihn
 * findet `MailEventMapperService::mapEvent()` eine schon eingetragene
 * Rückmeldung wieder, statt sie ein zweites Mal zu zählen. Provider stellen
 * ihre Webhooks bei jeder 5xx erneut zu - ohne diesen Abgleich setzte derselbe
 * Bounce den Zustellstand der Mail wieder und wieder.
 *
 * Nullbar angelegt hielt die Spalte genau das nicht: Zwei Nullwerte gelten in
 * MySQL als verschieden, der eindeutige Schlüssel greift dort also nicht.
 * Dieselbe Rückmeldung ohne Schlüssel wäre beliebig oft als neues Ereignis
 * durchgegangen.
 *
 * Erreichbar war die Lücke nicht: `MailDeliveryIngest::normalizePayload()`
 * bildet ersatzweise `sha256(provider|kanal|rumpf)`, wenn der Provider keinen
 * eigenen Schlüssel mitschickt, und `mapEvent()` weist einen leeren mit
 * `InvalidArgumentException` ab. Genau deshalb wird sie trotzdem geschlossen -
 * eine Zusicherung, die allein an der Anwendung hängt, hält nur so lange, wie
 * niemand einen zweiten Schreibweg baut. Dieselbe Begründung tragen
 * 20261221030000 und 20261221040000 an den Fördertabellen; gefunden im
 * rotierenden Review-Lauf 118.
 *
 * Wächter: `RequiredColumnsAreNotNullableFeatureTest` führt die Spalte seither
 * in seiner Liste.
 */
final class RequireIdempotencyKeyOnMailDeliveryEvents extends AbstractMigration
{
    /**
     * Die Rückmeldungen ohne Schlüssel.
     *
     * `private` wie bei 20261221030000 und aus demselben Grund: Hier steht kein
     * Datenverlust bevor. Die Zählung macht aus dem, was MySQL beim `MODIFY`
     * ohnehin anrichten würde, eine Meldung, die sagt, was zu bereinigen ist -
     * denn MySQL ersetzt einen Nullwert dabei stillschweigend durch '' und
     * verwandelt damit mehrere Zeilen in Dubletten, an denen der eindeutige
     * Schlüssel dann abbricht.
     */
    private const ROWS_WITHOUT_KEY_SQL = <<<'SQL'
        SELECT COUNT(*) AS rows_left
        FROM mail_delivery_events
        WHERE idempotency_key IS NULL OR idempotency_key = ''
        SQL;

    public function up(): void
    {
        // Prüfung vor dem verengenden Schritt: Danach steht '' in der Spalte,
        // und welche Rückmeldung welche war, sagt der Datenbestand nicht mehr.
        $this->assertEveryEventHasItsKey();

        $this->table('mail_delivery_events')
            ->changeColumn('idempotency_key', 'string', ['limit' => 190, 'null' => false])
            ->update();
    }

    public function down(): void
    {
        // Keine Zählung nötig: Es geht kein Wert verloren, nur die Zusicherung.
        $this->table('mail_delivery_events')
            ->changeColumn('idempotency_key', 'string', [
                'limit' => 190,
                'null' => true,
                'default' => null,
            ])
            ->update();
    }

    private function assertEveryEventHasItsKey(): void
    {
        $rowsLeft = (int) ($this->fetchRow(self::ROWS_WITHOUT_KEY_SQL)['rows_left'] ?? 0);
        if ($rowsLeft === 0) {
            return;
        }

        throw new RuntimeException(sprintf(
            'NOT NULL auf mail_delivery_events.idempotency_key nicht gesetzt: %d Rückmeldung(en) '
            . 'ohne Schlüssel. Diese zuerst bewusst selbst nachtragen oder entfernen - aus welcher '
            . 'Nutzlast der Schlüssel zu bilden wäre, steht in `raw_payload`, und das MODIFY würde '
            . 'den leeren Wert stillschweigend durch "" ersetzen und sie damit zu Dubletten machen.',
            $rowsLeft
        ));
    }
}
