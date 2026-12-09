<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Attachment;
use App\Services\AttachmentStore;
use App\Services\EntityAttachmentService;
use App\Services\Files\FileAccessService;
use App\Services\Files\FileQuotaService;
use App\Services\Files\LocalFileStorage;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/**
 * Anhänge zählen gegen das Gesamtkontingent - und werden davon auch gebremst.
 *
 * Seit Antwort 2 aus Review-Lauf 92 zählt FileQuotaService::totalUsedBytes()
 * die Anhänge auf der Platte mit; sie liegen im selben Volume wie die
 * Dateiablage. Gebremst wurde davon aber nur die Dateiablage: assertFits()
 * rief allein FileService und FileFolderService. War das Volume voll, war die
 * Dateiablage gesperrt, während Anhänge weiter hochgeladen wurden und weiter
 * füllten - genau die Hälfte, die die Platte volllaufen lässt, lief gegen
 * keine Grenze (Antwort 1A aus Review-Lauf 99).
 */
final class AttachmentTotalQuotaFeatureTest extends TestCase
{
    private const ENTITY_TYPE = 'test_total_quota';

    private string $baseDir;
    private AttachmentStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Unit\Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        // Fremde Anhänge zählen in totalUsedBytes() mit und verschöben jede
        // Grenze dieses Tests.
        Attachment::query()->delete();

        $this->baseDir = sys_get_temp_dir() . '/attachment-quota-' . bin2hex(random_bytes(6));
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

    public function testUploadPassesWhileThereIsRoom(): void
    {
        $result = $this->service(1000)->storeUploads(
            $this->uploadedFile('Probenplan.pdf', '%PDF-1.4 passt'),
            self::ENTITY_TYPE,
            1
        );

        $this->assertSame(1, $result['stored']);
        $this->assertNull($result['error']);
    }

    /**
     * Der schon vorhandene Anhang füllt das Kontingent - der nächste kommt
     * nicht mehr durch, obwohl er für sich genommen klein genug wäre.
     */
    public function testUploadIsRejectedWhenTheSharedStorageIsFull(): void
    {
        $this->existingAttachment(500);

        $result = $this->service(500)->storeUploads(
            $this->uploadedFile('Zu-spaet.pdf', '%PDF-1.4 zu spät'),
            self::ENTITY_TYPE,
            1
        );

        $this->assertSame(0, $result['stored']);
        $this->assertSame(FileQuotaService::TOTAL_EXHAUSTED_MESSAGE, $result['error']);
        $this->assertSame(
            1,
            Attachment::query()->where('entity_type', self::ENTITY_TYPE)->count(),
            'Nur der vorhandene Anhang bleibt - der abgewiesene schreibt keine Zeile.'
        );
        $this->assertSame([], $this->storedFiles(), 'Und keine Datei auf der Platte.');
    }

    /**
     * Ohne gesetztes Gesamtkontingent (`0`) wird nichts geprüft - dieselbe
     * Bedeutung wie in assertFits().
     */
    public function testWithoutATotalQuotaNothingIsChecked(): void
    {
        $this->existingAttachment(10_000_000);

        $result = $this->service(0)->storeUploads(
            $this->uploadedFile('Ohne-Grenze.pdf', '%PDF-1.4 ohne Grenze'),
            self::ENTITY_TYPE,
            1
        );

        $this->assertSame(1, $result['stored']);
        $this->assertNull($result['error']);
    }

    /**
     * Ein volles Volume ist ein Betriebsproblem und muss im Protokoll stehen -
     * sonst merkt es erst der nächste, dem ein Upload scheitert.
     */
    public function testTheRejectionIsLogged(): void
    {
        $this->existingAttachment(500);
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<string, mixed>}> */
            public array $lines = [];

            public function log($level, $message, array $context = []): void
            {
                $this->lines[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        $this->service(500, $logger)->storeUploads(
            $this->uploadedFile('Zu-spaet.pdf', '%PDF-1.4 zu spät'),
            self::ENTITY_TYPE,
            1
        );

        $events = array_column(array_column($logger->lines, 'context'), 'event');
        $this->assertContains('files.quota.exhausted', $events);
    }

    private function service(int $totalQuotaBytes, ?AbstractLogger $logger = null): EntityAttachmentService
    {
        return new EntityAttachmentService(
            $logger ?? new NullLogger(),
            $this->store,
            new FileQuotaService(new FileAccessService(), $totalQuotaBytes, $logger ?? new NullLogger())
        );
    }

    /**
     * Ein Anhang, der Platz belegt - ohne Datei auf der Platte, weil nur die
     * Spalte `file_size` gezählt wird.
     */
    private function existingAttachment(int $sizeBytes): Attachment
    {
        return Attachment::create([
            'entity_type' => self::ENTITY_TYPE,
            'entity_id' => 1,
            'filename' => 'vorhanden.pdf',
            'original_name' => 'vorhanden.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => $sizeBytes,
            'storage_driver' => Attachment::DRIVER_LOCAL,
            'storage_path' => 'aa/' . bin2hex(random_bytes(8)),
            'sha256' => hash('sha256', 'vorhanden'),
        ]);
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
