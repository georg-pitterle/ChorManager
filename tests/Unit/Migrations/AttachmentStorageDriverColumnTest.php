<?php

declare(strict_types=1);

namespace Tests\Unit\Migrations;

use App\Models\Attachment;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * `attachments.storage_driver` sagt, wo der Inhalt eines Anhangs liegt, und die
 * Datenbank lässt nur die zwei Werte zu, die `AttachmentStore` auch bedienen
 * kann - zusammen mit der Zusicherung, dass der genannte Ort wirklich gefüllt
 * ist.
 *
 * Vorher war die Spalte ein freies `varchar(20)`. Ein Schreibfehler an einer
 * Schreibstelle hätte zwei Dinge auf einmal angerichtet: Jeder Zugriff auf den
 * Anhang endet als 500 (`AttachmentStore::isDatabase()` wirft bei unbekanntem
 * Treiber), und `FileBackupService::currentEntries()` sammelt nur Zeilen mit
 * `storage_driver = local` - die Datei fiele damit still aus dem Backup,
 * während ihre Zeile mit leerem `file_content` im Dump steht. Gefunden im
 * Review-Lauf 97 (db/migrations), so entschieden in der Nacharbeit dazu.
 *
 * Die Prüfung sitzt bewusst hier und nicht nur im Modell: Geschrieben wird auch
 * aus `bin/move_attachments_to_disk.php` und dem Seed, und ein Restore spielt
 * einen Dump ein, den kein PHP-Code gesehen hat.
 */
final class AttachmentStorageDriverColumnTest extends TestCase
{
    private const ENTITY_ID = 987655;

    /** Derselbe Aufbau, den `LocalFileStorage::put()` vergibt: `ab/cd/<32 Hex>`. */
    private const STORAGE_PATH = 'ab/cd/0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testUnknownDriverIsRejected(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);

        $this->insertAttachment([
            'storage_driver' => 's3',
            'storage_path' => self::STORAGE_PATH,
            'file_content' => null,
        ]);
    }

    public function testRowOnDiskWithoutPathIsRejected(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);

        // Ohne Pfad gibt es die Datei nirgends: Der Anhang käme als "Inhalt
        // fehlt" (404) zurück, obwohl die Zeile vollständig aussieht.
        $this->insertAttachment([
            'storage_driver' => Attachment::DRIVER_LOCAL,
            'storage_path' => null,
            'file_content' => null,
        ]);
    }

    public function testRowInDatabaseWithoutContentIsRejected(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);

        // Ohne BLOB liefert der Altbestand einen Anhang mit 0 Byte aus -
        // `AttachmentStore::read()` gibt für NULL die leere Zeichenkette zurück.
        $this->insertAttachment([
            'storage_driver' => Attachment::DRIVER_DATABASE,
            'storage_path' => null,
            'file_content' => null,
        ]);
    }

    public function testBothFittingShapesAreAccepted(): void
    {
        $onDisk = $this->insertAttachment([
            'storage_driver' => Attachment::DRIVER_LOCAL,
            'storage_path' => self::STORAGE_PATH,
            'sha256' => str_repeat('a', 64),
            'file_content' => null,
        ]);

        $inDatabase = $this->insertAttachment([
            'storage_driver' => Attachment::DRIVER_DATABASE,
            'storage_path' => null,
            'file_content' => 'pdf',
        ]);

        $this->assertSame(
            Attachment::DRIVER_LOCAL,
            Capsule::table('attachments')->where('id', $onDisk)->value('storage_driver')
        );
        $this->assertSame(
            Attachment::DRIVER_DATABASE,
            Capsule::table('attachments')->where('id', $inDatabase)->value('storage_driver')
        );
    }

    /**
     * Eine Zeile auf der Platte darf ohne Prüfsumme bleiben: `FileBackupService`
     * rechnet eine fehlende absichtlich nach, statt den Anhang auszulassen.
     */
    public function testRowOnDiskMayStayWithoutChecksum(): void
    {
        $id = $this->insertAttachment([
            'storage_driver' => Attachment::DRIVER_LOCAL,
            'storage_path' => self::STORAGE_PATH,
            'sha256' => null,
            'file_content' => null,
        ]);

        $this->assertNull(Capsule::table('attachments')->where('id', $id)->value('sha256'));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function insertAttachment(array $overrides): int
    {
        return (int) Capsule::table('attachments')->insertGetId(array_merge([
            'entity_type' => 'newsletter',
            'entity_id' => self::ENTITY_ID,
            'filename' => bin2hex(random_bytes(4)) . '_probe.pdf',
            'original_name' => 'probe.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 3,
        ], $overrides));
    }
}
