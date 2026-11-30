<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Attachment;
use App\Services\AttachmentContentMissingException;
use App\Services\AttachmentStore;
use App\Services\Files\LocalFileStorage;
use PHPUnit\Framework\TestCase;

/**
 * Der AttachmentStore ist die eine Stelle, die weiß, wo ein Anhang liegt: auf
 * der Platte (`local`) oder als Altbestand in der Datenbank (`database`).
 */
final class AttachmentStoreTest extends TestCase
{
    private string $baseDir;
    private AttachmentStore $store;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/attachment-store-test-' . bin2hex(random_bytes(6));
        $this->store = new AttachmentStore(new LocalFileStorage($this->baseDir));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->baseDir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->baseDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->baseDir);
    }

    public function testStoreReturnsPathHashAndSize(): void
    {
        $stored = $this->store->store($this->tempFile('Hallo Chor'));

        $this->assertTrue(LocalFileStorage::isValidPath($stored['storage_path']));
        $this->assertSame(hash('sha256', 'Hallo Chor'), $stored['sha256']);
        $this->assertSame(10, $stored['size']);
    }

    public function testReadsLocalAttachment(): void
    {
        $stored = $this->store->store($this->tempFile('Hallo Chor'));
        $attachment = $this->attachment(Attachment::DRIVER_LOCAL, $stored['storage_path'], null);

        $this->assertSame('Hallo Chor', $this->store->read($attachment));
        $this->assertSame(10, $this->store->size($attachment));
        $stream = $this->store->readStream($attachment);
        $this->assertSame('Hallo Chor', stream_get_contents($stream));
        fclose($stream);
    }

    public function testReadsDatabaseAttachment(): void
    {
        $attachment = $this->attachment(Attachment::DRIVER_DATABASE, null, 'abcdef');

        $this->assertSame('abcdef', $this->store->read($attachment));
        $this->assertSame(6, $this->store->size($attachment));
        $stream = $this->store->readStream($attachment);
        $this->assertSame('abcdef', stream_get_contents($stream));
        fclose($stream);
    }

    public function testSha256HashesTheStoredContent(): void
    {
        $stored = $this->store->store($this->tempFile('Hallo Chor'));

        $this->assertSame(
            hash('sha256', 'Hallo Chor'),
            $this->store->sha256($this->attachment(Attachment::DRIVER_LOCAL, $stored['storage_path'], null))
        );
        $this->assertSame(
            hash('sha256', 'abcdef'),
            $this->store->sha256($this->attachment(Attachment::DRIVER_DATABASE, null, 'abcdef'))
        );
    }

    public function testMissingLocalFileThrows(): void
    {
        $attachment = $this->attachment(Attachment::DRIVER_LOCAL, 'ab/cd/' . str_repeat('0', 32), null);
        $attachment->id = 42;

        try {
            $this->store->read($attachment);
            $this->fail('Eine fehlende Datei muss gemeldet werden.');
        } catch (AttachmentContentMissingException $exception) {
            $this->assertSame(42, $exception->attachmentId);
        }
    }

    /**
     * Ein nur mit den Metadaten geladenes Modell kennt seinen Ablageort nicht.
     * Als Altbestand behandelt, ginge es als leere Datei mit 200 hinaus - ein
     * Programmierfehler muss laut auffallen.
     */
    public function testAttachmentWithoutLoadedDriverThrows(): void
    {
        $attachment = new Attachment();
        $attachment->forceFill(['id' => 7, 'file_size' => 10]);

        $this->expectException(\LogicException::class);

        $this->store->read($attachment);
    }

    /**
     * Wird die Datei zwischen Prüfung und Öffnen gelöscht, ist das dieselbe
     * Lage wie eine fehlende Datei - und soll als 404 enden, nicht als 500.
     */
    public function testFileVanishingAfterTheCheckCountsAsMissing(): void
    {
        $local = new LocalFileStorage($this->baseDir);
        $stored = (new AttachmentStore($local))->store($this->tempFile('gleich weg'));
        $vanishing = new class ($local) implements \App\Services\Files\FileStorage {
            public function __construct(private readonly LocalFileStorage $inner)
            {
            }

            public function name(): string
            {
                return $this->inner->name();
            }

            public function put(string $sourcePath): string
            {
                return $this->inner->put($sourcePath);
            }

            public function writeAt(string $storagePath, $stream): void
            {
                $this->inner->writeAt($storagePath, $stream);
            }

            public function read(string $storagePath): string
            {
                $this->inner->delete($storagePath);

                return $this->inner->read($storagePath);
            }

            public function readStream(string $storagePath)
            {
                $this->inner->delete($storagePath);

                return $this->inner->readStream($storagePath);
            }

            public function readRange(string $storagePath, int $start, int $length): string
            {
                return $this->inner->readRange($storagePath, $start, $length);
            }

            public function size(string $storagePath): int
            {
                return $this->inner->size($storagePath);
            }

            public function exists(string $storagePath): bool
            {
                return $this->inner->exists($storagePath);
            }

            public function localPath(string $storagePath): ?string
            {
                return $this->inner->localPath($storagePath);
            }

            public function delete(string $storagePath): void
            {
                $this->inner->delete($storagePath);
            }
        };
        $attachment = $this->attachment(Attachment::DRIVER_LOCAL, $stored['storage_path'], null);
        $attachment->id = 11;

        $this->expectException(AttachmentContentMissingException::class);

        (new AttachmentStore($vanishing))->readStream($attachment);
    }

    public function testUnknownDriverThrows(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->store->read($this->attachment('s3', 'ab/cd/' . str_repeat('0', 32), null));
    }

    public function testDeleteFileIgnoresDatabaseAndMissing(): void
    {
        $this->store->deleteFile(Attachment::DRIVER_DATABASE, null);
        $this->store->deleteFile(Attachment::DRIVER_LOCAL, 'ab/cd/' . str_repeat('0', 32));

        $stored = $this->store->store($this->tempFile('weg damit'));
        $this->store->deleteFile(Attachment::DRIVER_LOCAL, $stored['storage_path']);

        $this->assertFileDoesNotExist($this->baseDir . '/' . $stored['storage_path']);
    }

    private function tempFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'att');
        $this->assertNotFalse($path);
        file_put_contents($path, $content);

        return $path;
    }

    private function attachment(string $driver, ?string $path, ?string $content): Attachment
    {
        $attachment = new Attachment();
        $attachment->forceFill([
            'storage_driver' => $driver,
            'storage_path' => $path,
            'file_content' => $content,
            'file_size' => $content === null ? 0 : strlen($content),
        ]);

        return $attachment;
    }
}
