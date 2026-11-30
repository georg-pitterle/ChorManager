<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Anhänge liegen künftig auf der Platte statt als BLOB in der Datenbank
 * (docs/superpowers/specs/2026-11-29-attachments-on-disk-design.md).
 *
 * `storage_driver` sagt je Zeile, wo der Inhalt liegt: `database` (Altbestand,
 * Vorgabe - auch für Zeilen aus einem alten Dump) oder `local` (Speicher der
 * Dateiablage unter `storage_path`). `sha256` braucht das Backup-Manifest.
 * `file_content` wird nullbar, weil Zeilen auf der Platte keinen BLOB mehr haben.
 */
final class AddStorageColumnsToAttachments extends AbstractMigration
{
    /**
     * Was der Rückbau unerreichbar machen würde: jeden Anhang, der nicht mehr in
     * der Datenbank liegt. Die Abfrage steht als Konstante, damit
     * `DestructiveMigrationGuardTest` genau die prüft, die auch läuft.
     */
    public const OFF_DATABASE_SQL =
        "SELECT COUNT(*) AS off_database FROM attachments WHERE storage_driver <> 'database'";

    public function up(): void
    {
        $this->table('attachments')
            ->addColumn('storage_driver', 'string', [
                'limit' => 20,
                'null' => false,
                'default' => 'database',
                'after' => 'delivery_mode',
            ])
            ->addColumn('storage_path', 'string', [
                'limit' => 80,
                'null' => true,
                'default' => null,
                'after' => 'storage_driver',
            ])
            ->addColumn('sha256', 'char', [
                'limit' => 64,
                'null' => true,
                'default' => null,
                'after' => 'storage_path',
            ])
            ->changeColumn('file_content', 'blob', [
                'limit' => \Phinx\Db\Adapter\MysqlAdapter::BLOB_LONG,
                'null' => true,
                'default' => null,
            ])
            ->addIndex(['storage_driver'], ['name' => 'idx_attachments_storage_driver'])
            ->update();
    }

    public function down(): void
    {
        $offDatabase = (int) ($this->fetchRow(self::OFF_DATABASE_SQL)['off_database'] ?? 0);
        if ($offDatabase > 0) {
            throw new RuntimeException(sprintf(
                'Es liegen %d Anhang/Anhänge auf der Platte. Ein Rückbau würde sie unerreichbar machen.',
                $offDatabase
            ));
        }

        $this->table('attachments')
            ->removeIndexByName('idx_attachments_storage_driver')
            ->removeColumn('sha256')
            ->removeColumn('storage_path')
            ->removeColumn('storage_driver')
            ->changeColumn('file_content', 'blob', [
                'limit' => \Phinx\Db\Adapter\MysqlAdapter::BLOB_LONG,
                'null' => false,
            ])
            ->update();
    }
}
