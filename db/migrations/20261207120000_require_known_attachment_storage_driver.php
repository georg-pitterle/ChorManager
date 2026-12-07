<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * `attachments.storage_driver` wird ein ENUM.
 *
 * Die Spalte kam in 20261201120000 als freies `varchar(20)` dazu, während die
 * Nachbarspalte `delivery_mode` derselben Tabelle längst ein ENUM ist. Gleicher
 * Befund und gleiche Begründung wie bei `attendance.status` in 20261022120000
 * und `song_resources.resource_type` in 20261029120000: Die Anwendung nennt
 * ihre Werte über `Attachment::DRIVER_DATABASE` und `DRIVER_LOCAL`, die
 * Datenbank nahm aber jede Zeichenkette an.
 *
 * Was ein falscher Wert anrichtet, ist hier schlimmer als eine leere Liste:
 * `AttachmentStore::isDatabase()` wirft bei unbekanntem Treiber, womit jeder
 * Zugriff auf den Anhang als 500 endet - laut genug. Still ist die andere
 * Seite: `FileBackupService::currentEntries()` sammelt nur Zeilen mit
 * `storage_driver = local`, und der Dump führt die Zeile mit leerem
 * `file_content`. Die Datei fiele damit aus dem Backup, ohne dass irgendwo
 * etwas fehlt. Gefunden im Review-Lauf 97, so entschieden in der Nacharbeit
 * dazu.
 *
 * `file_versions.storage_driver` bleibt bewusst ein freies `varchar(20)`: Dort
 * wählt `FileStorageRegistry` den Treiber, und die Klasse ist mit ihrem
 * variadischen Konstruktor ausdrücklich für mehrere gebaut. Bei den Anhängen
 * ist der Satz dagegen geschlossen - `AttachmentStore` kennt die zwei Fälle
 * fest verdrahtet, ohne Registry, und ein dritter Treiber wäre dort ohnehin
 * Codearbeit. Kommt er, nennt ihn eine eigene Migration zusammen mit den
 * Konstanten in `Attachment`.
 */
final class RequireKnownAttachmentStorageDriver extends AbstractMigration
{
    /** Die zulässigen Werte, wie `Attachment::DRIVER_*` sie nennt. */
    private const DRIVERS = "'database', 'local'";

    /**
     * Zählt die Anhänge mit einem Treiber außerhalb der beiden.
     *
     * Steht als Konstante bereit, damit `DestructiveMigrationGuardTest` genau
     * die Anweisung prüfen kann, die hier auch läuft - gleiches Muster wie
     * `RequireKnownSongResourceType::UNKNOWN_TYPES_SQL`.
     */
    public const UNKNOWN_DRIVERS_SQL = <<<'SQL'
        SELECT COUNT(*) AS unknown_drivers
        FROM attachments
        WHERE storage_driver NOT IN ('database', 'local')
        SQL;

    public function up(): void
    {
        // Prüfung vor dem verengenden Schritt: Einen Wert, den das ENUM nicht
        // kennt, weist das ALTER nicht ab, sondern macht ihn je nach Modus zur
        // leeren Zeichenkette. Der Anhang hinge dann an keinem Treiber mehr und
        // wäre über keine Leseseite mehr erreichbar.
        $unknown = (int) ($this->fetchRow(self::UNKNOWN_DRIVERS_SQL)['unknown_drivers'] ?? 0);

        if ($unknown > 0) {
            throw new RuntimeException(sprintf(
                'Umstellung abgebrochen: %d Anhang/Anhänge tragen einen Treiber außerhalb von '
                    . 'database und local. Das ENUM würde ihn zur leeren Zeichenkette machen. '
                    . 'Diese Zeilen zuerst bewusst selbst richten.',
                $unknown
            ));
        }

        // Vorgabe bleibt `database`: Eine Zeile aus einem alten Dump trägt den
        // Treiber nicht, und als Altbestand gelesen ist sie richtig eingeordnet.
        $this->execute(
            'ALTER TABLE attachments MODIFY storage_driver '
            . 'ENUM(' . self::DRIVERS . ') NOT NULL DEFAULT \'database\''
        );
    }

    public function down(): void
    {
        // Keine Prüfung nötig: Der Rückbau weitet die Spalte und nimmt jeden
        // Wert mit, der im ENUM stand.
        $this->execute(
            'ALTER TABLE attachments MODIFY storage_driver VARCHAR(20) NOT NULL DEFAULT \'database\''
        );
    }
}
