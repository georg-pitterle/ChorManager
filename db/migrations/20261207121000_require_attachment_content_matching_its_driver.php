<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Der Treiber eines Anhangs und der Ort seines Inhalts müssen zusammenpassen.
 *
 * Seit 20261201120000 sind `storage_path` und `file_content` beide nullbar -
 * sie müssen es sein, weil je Treiber nur eine der beiden Spalten trägt. Was
 * fehlte, war die Zusicherung, dass die *passende* gefüllt ist. Zwei Zeilen
 * waren damit anlegbar, die vollständig aussehen und keinen Inhalt haben:
 *
 * - `storage_driver = local` ohne `storage_path`: `AttachmentStore` kommt über
 *   `existingPath()` nicht hinaus und meldet den Anhang als fehlend (404).
 * - `storage_driver = database` ohne `file_content`: `read()` gibt für NULL die
 *   leere Zeichenkette zurück - der Anhang geht mit 0 Byte hinaus, am Mailversand
 *   ohne jede Meldung.
 *
 * Beides kann heute kein Codepfad erzeugen; geschrieben wird immer beides
 * zusammen (`AttachmentStore::store()`, `MoveAttachmentsToDiskCommand`,
 * `DevSeedService`). Die Zusicherung hält das fest, statt es vom Zufall
 * abhängig zu machen - und gilt auch für einen eingespielten Dump, den kein
 * PHP-Code gesehen hat. Muster und Begründung wie
 * `chk_audience_filters_single_owner` aus 20261004090400. Gefunden im
 * Review-Lauf 97, so entschieden in der Nacharbeit dazu.
 *
 * `sha256` bleibt bewusst draußen: `FileBackupService::currentEntries()` rechnet
 * eine fehlende Prüfsumme absichtlich aus der Datei nach, statt den Anhang
 * auszulassen. Diese Spalte verpflichtend zu machen hieße, diese Nachsicht
 * gleichzeitig zu entfernen - eine zweite Entscheidung, die hier nicht
 * mitgetroffen wird.
 */
final class RequireAttachmentContentMatchingItsDriver extends AbstractMigration
{
    private const CONSTRAINT = 'chk_attachments_content_matches_driver';

    /**
     * Zählt die Anhänge, deren Inhalt nicht dort liegt, wo ihr Treiber ihn
     * ansagt. Steht als Konstante bereit, damit `DestructiveMigrationGuardTest`
     * genau die Anweisung prüfen kann, die hier auch läuft.
     */
    public const MISMATCHED_ROWS_SQL = <<<'SQL'
        SELECT COUNT(*) AS mismatched
        FROM attachments
        WHERE (storage_driver = 'local' AND storage_path IS NULL)
           OR (storage_driver = 'database' AND file_content IS NULL)
        SQL;

    public function up(): void
    {
        // Prüfung vor der Zusicherung: MariaDB weist das ALTER bei einer
        // unpassenden Zeile von selbst ab, aber mit einer Meldung, die nur den
        // Namen der Zusicherung nennt. Die Zählung sagt stattdessen, wie viele
        // Anhänge zu richten sind - und dass ihr Inhalt fehlt, nicht ihre Form.
        $mismatched = (int) ($this->fetchRow(self::MISMATCHED_ROWS_SQL)['mismatched'] ?? 0);

        if ($mismatched > 0) {
            throw new RuntimeException(sprintf(
                'Zusicherung nicht angelegt: Bei %d Anhang/Anhängen liegt der Inhalt nicht dort, '
                    . 'wo der Treiber ihn ansagt - eine Zeile auf der Platte ohne storage_path oder '
                    . 'eine in der Datenbank ohne file_content. Diesen Anhängen fehlt der Inhalt; '
                    . 'sie gehören zuerst bewusst selbst gerichtet oder entfernt.',
                $mismatched
            ));
        }

        $this->execute(
            'ALTER TABLE attachments ADD CONSTRAINT ' . self::CONSTRAINT . ' CHECK ('
            . "(storage_driver = 'local' AND storage_path IS NOT NULL)"
            . " OR (storage_driver = 'database' AND file_content IS NOT NULL)"
            . ')'
        );
    }

    public function down(): void
    {
        // Keine Prüfung nötig: Der Rückbau nimmt nur die Zusicherung weg, keine
        // Zeile und keinen Wert.
        $this->execute('ALTER TABLE attachments DROP CONSTRAINT ' . self::CONSTRAINT);
    }
}
