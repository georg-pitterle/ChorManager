<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Attachment;
use App\Services\AttachmentStore;
use App\Services\EntityAttachmentService;
use App\Services\Files\LocalFileStorage;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/**
 * Anhänge liegen auf der Platte, nicht als BLOB in der Datenbank
 * (docs/superpowers/specs/2026-11-29-attachments-on-disk-design.md).
 */
final class AttachmentStoredOnDiskFeatureTest extends TestCase
{
    private const ENTITY_TYPE = 'test_on_disk';

    private string $baseDir;
    private AttachmentStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Unit\Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        $this->baseDir = sys_get_temp_dir() . '/attachments-on-disk-' . bin2hex(random_bytes(6));
        $this->store = new AttachmentStore(new LocalFileStorage($this->baseDir));
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        self::removeDirectory($this->baseDir);

        parent::tearDown();
    }

    public function testUploadLandsOnDisk(): void
    {
        $content = '%PDF-1.4 Test';

        $result = $this->service()->storeUploads($this->uploadedFile('Probenplan.pdf', $content), self::ENTITY_TYPE, 1);

        $this->assertSame(1, $result['stored']);
        $attachment = Attachment::query()->findOrFail($result['ids'][0]);
        $this->assertSame(Attachment::DRIVER_LOCAL, $attachment->storage_driver);
        $this->assertTrue(LocalFileStorage::isValidPath((string) $attachment->storage_path));
        $this->assertSame(hash('sha256', $content), $attachment->sha256);
        $this->assertSame(strlen($content), (int) $attachment->file_size);
        $this->assertNull($attachment->file_content);
        $this->assertSame($content, $this->store->read($attachment));
    }

    /**
     * Ein echter Upload liegt schon als Datei vor. Er wird von dort abgelegt,
     * ohne zweite Kopie, und nicht gelöscht - die Upload-Datei gehört PHP.
     */
    public function testUploadFromAFileIsStoredWithoutTouchingTheUploadFile(): void
    {
        $uploadPath = (string) tempnam(sys_get_temp_dir(), 'php-upload-');
        file_put_contents($uploadPath, '%PDF-1.4 aus Datei');
        $upload = new UploadedFile($uploadPath, 'Datei.pdf', 'application/pdf', 18, UPLOAD_ERR_OK);

        try {
            $result = $this->service()->storeUploads($upload, self::ENTITY_TYPE, 1);

            $this->assertSame(1, $result['stored']);
            $attachment = Attachment::query()->findOrFail($result['ids'][0]);
            $this->assertSame('%PDF-1.4 aus Datei', $this->store->read($attachment));
            $this->assertFileExists($uploadPath, 'Die Upload-Datei räumt PHP weg, nicht der Dienst.');
        } finally {
            @unlink($uploadPath);
        }
    }

    public function testRejectedUploadLeavesNoFile(): void
    {
        $result = $this->service()->storeUploads(
            $this->uploadedFile('zu-gross.pdf', '%PDF-1.4 abgelehnt'),
            self::ENTITY_TYPE,
            1,
            null,
            static fn (): array => ['valid' => false, 'reason' => 'too_large', 'error' => 'Zu groß.']
        );

        $this->assertSame(0, $result['stored']);
        $this->assertSame(0, Attachment::query()->where('entity_type', self::ENTITY_TYPE)->count());
        $this->assertSame([], $this->storedFiles());
    }

    /**
     * Bricht das Anlegen der Zeile ab, nachdem die Datei schon auf der Platte
     * liegt, darf sie dort nicht verwaist zurückbleiben.
     */
    public function testFailedInsertRemovesFile(): void
    {
        try {
            $this->service()->storeUploads(
                $this->uploadedFile('kaputt.pdf', '%PDF-1.4 kaputt'),
                self::ENTITY_TYPE,
                1,
                static fn (): array => ['delivery_mode' => 'gibt-es-nicht']
            );
            $this->fail('Ein ungültiger Wert muss das Anlegen der Zeile scheitern lassen.');
        } catch (\Throwable) {
            // erwartet
        }

        $this->assertSame([], $this->storedFiles());
    }

    private function service(): EntityAttachmentService
    {
        return new EntityAttachmentService(new NullLogger(), $this->store);
    }

    private function uploadedFile(string $clientFilename, string $content): UploadedFile
    {
        return new UploadedFile(
            (new StreamFactory())->createStream($content),
            $clientFilename,
            'application/pdf',
            strlen($content),
            UPLOAD_ERR_OK
        );
    }

    /**
     * @return list<string>
     */
    private function storedFiles(): array
    {
        if (!is_dir($this->baseDir)) {
            return [];
        }
        $files = [];
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->baseDir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($items as $item) {
            if ($item->isFile()) {
                $files[] = $item->getPathname();
            }
        }

        return $files;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
