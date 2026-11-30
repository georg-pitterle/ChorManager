<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Attachment;
use App\Services\Storage\AttachmentUsageProvider;
use App\Services\Storage\DatabaseUsageProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Anhänge auf der Platte erscheinen als eigener Bereich "Anhänge" - nicht in der
 * Dateiablage, deren Zahlen zum Kontingent passen müssen, und nicht mehr unter
 * "Datenbank", wo nur noch der Altbestand mit BLOB steht.
 */
final class AttachmentUsageProviderFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        Bootstrap::setupTestDatabase();
        Bootstrap::getCapsule()?->connection()->beginTransaction();
        Attachment::query()->delete();
    }

    protected function tearDown(): void
    {
        $connection = Bootstrap::getCapsule()?->connection();
        if ($connection !== null && $connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }

    public function testLocalAttachmentsAreSummedByArea(): void
    {
        $this->onDisk('song', 100);
        $this->onDisk('song', 100);
        $this->onDisk('task', 50);
        $this->inDatabase('task', 7);

        $usage = (new AttachmentUsageProvider())->usage();

        $this->assertSame('attachments', $usage->key);
        $this->assertSame(250, $usage->bytes);
        $this->assertSame(3, $usage->count);
        $this->assertSame('Lieder', $usage->child('attachments.song')?->label);
        $this->assertSame(200, $usage->child('attachments.song')?->bytes);
        $this->assertSame(2, $usage->child('attachments.song')?->count);
        $this->assertSame(50, $usage->child('attachments.task')?->bytes);
    }

    public function testDatabaseAreaCountsOnlyAttachmentsStillInTheDatabase(): void
    {
        $this->onDisk('task', 50);
        $this->inDatabase('task', 7);

        $task = (new DatabaseUsageProvider())->usage()->child('database.attachments')?->child('database.attachments.task');

        $this->assertSame(7, $task?->bytes);
        $this->assertSame(1, $task?->count);
    }

    public function testMeasuringNeverNamesTheFileContent(): void
    {
        $this->onDisk('task', 10);
        $connection = Bootstrap::getCapsule()?->connection();
        $this->assertNotNull($connection);
        $connection->enableQueryLog();
        $connection->flushQueryLog();

        (new AttachmentUsageProvider())->usage();

        $statements = array_column($connection->getQueryLog(), 'query');
        $connection->disableQueryLog();
        foreach ($statements as $statement) {
            $this->assertStringNotContainsString('file_content', (string) $statement);
        }
    }

    private function onDisk(string $entityType, int $bytes): void
    {
        Attachment::create([
            'entity_type' => $entityType,
            'entity_id' => 1,
            'filename' => bin2hex(random_bytes(6)) . '.bin',
            'original_name' => 'datei.bin',
            'mime_type' => 'application/octet-stream',
            'file_size' => $bytes,
            'storage_driver' => Attachment::DRIVER_LOCAL,
            'storage_path' => 'ab/cd/' . bin2hex(random_bytes(16)),
            'sha256' => str_repeat('0', 64),
        ]);
    }

    private function inDatabase(string $entityType, int $bytes): void
    {
        Attachment::create([
            'entity_type' => $entityType,
            'entity_id' => 1,
            'filename' => bin2hex(random_bytes(6)) . '.bin',
            'original_name' => 'datei.bin',
            'mime_type' => 'application/octet-stream',
            'file_size' => $bytes,
            'file_content' => str_repeat('x', $bytes),
        ]);
    }
}
