<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Song;
use App\Services\AttachmentStore;
use App\Services\DevSeedService;
use App\Services\Files\LocalFileStorage;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Unit\Bootstrap;

/**
 * Der Seed legt Anhänge wie ein Upload auf die Platte - bis auf genau einen
 * Lied-Anhang, der bewusst als Altbestand in der Datenbank bleibt, damit der
 * Umzugsbefehl und das Lesen alter Dumps in ddev ausprobierbar bleiben.
 */
final class DevSeedAttachmentsOnDiskFeatureTest extends TestCase
{
    private string $storageDir;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        Attachment::query()->delete();
        $this->storageDir = sys_get_temp_dir() . '/seed-attachments-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        if (is_dir($this->storageDir)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->storageDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->storageDir);
        }

        parent::tearDown();
    }

    public function testSongAttachmentsLandOnDiskExceptExactlyOneLegacyRow(): void
    {
        $songs = [$this->song('Erstes Lied'), $this->song('Zweites Lied')];
        $seed = $this->seedService();

        $this->invoke($seed, 'seedSongAttachments', [$songs, 4]);
        // Ein zweiter Lauf aktualisiert, legt aber keinen zweiten Altbestand an.
        $this->invoke($seed, 'seedSongAttachments', [$songs, 4]);

        $this->assertSame(1, Attachment::query()->where('storage_driver', Attachment::DRIVER_DATABASE)->count());
        $store = new AttachmentStore(new LocalFileStorage($this->storageDir));
        $local = Attachment::query()->where('storage_driver', Attachment::DRIVER_LOCAL)->get();
        $this->assertGreaterThanOrEqual(3, $local->count());
        foreach ($local as $attachment) {
            $this->assertNull($attachment->file_content);
            $this->assertSame((int) $attachment->file_size, strlen($store->read($attachment)));
        }
        $this->assertCount($local->count(), $this->storedFiles(), 'Ein Update räumt die alte Datei weg.');
    }

    /**
     * Eine einzige Stelle im Seed schreibt noch `file_content` - der bewusste
     * Altbestand. Jede weitere fiele hier auf.
     */
    public function testOnlyTheLegacyHelperWritesFileContent(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Services/DevSeedService.php');

        $this->assertSame(1, substr_count($source, "'file_content' =>"));
    }

    private function seedService(): DevSeedService
    {
        $seed = (new ReflectionClass(DevSeedService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(DevSeedService::class, 'fileStorage'))
            ->setValue($seed, new LocalFileStorage($this->storageDir));
        (new \ReflectionProperty(DevSeedService::class, 'report'))->setValue($seed, [
            'warnings' => [],
            'counts' => ['song_attachments' => 0],
        ]);

        return $seed;
    }

    /**
     * @param list<mixed> $arguments
     */
    private function invoke(DevSeedService $seed, string $method, array $arguments): void
    {
        (new \ReflectionMethod(DevSeedService::class, $method))->invoke($seed, ...$arguments);
    }

    private function song(string $title): Song
    {
        return Song::create(['title' => $title]);
    }

    /**
     * @return list<string>
     */
    private function storedFiles(): array
    {
        if (!is_dir($this->storageDir)) {
            return [];
        }
        $files = [];
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->storageDir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($items as $item) {
            if ($item->isFile()) {
                $files[] = $item->getPathname();
            }
        }

        return $files;
    }
}
