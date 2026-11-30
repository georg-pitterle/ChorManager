<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Commands\MoveAttachmentsToDiskCommand;
use App\Models\Attachment;
use App\Services\AttachmentStore;
use App\Services\BackupLock;
use App\Services\Files\LocalFileStorage;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Unit\Bootstrap;

/**
 * `bin/move_attachments_to_disk.php` zieht Anhänge aus der Datenbank auf die
 * Platte: prüfend, stückweise, wiederholbar, unter der Backup-Sperre.
 */
final class MoveAttachmentsToDiskCommandTest extends TestCase
{
    private const ENTITY_TYPE = 'test_move';

    private string $storageDir;
    private string $backupDir;
    private AttachmentStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        // Nur die Zeilen dieses Tests: Der Befehl arbeitet sonst auch fremden
        // Altbestand der Testdatenbank ab.
        Capsule::table('attachments')->where('storage_driver', Attachment::DRIVER_DATABASE)->delete();
        $suffix = bin2hex(random_bytes(6));
        $this->storageDir = sys_get_temp_dir() . '/move-attachments-' . $suffix;
        $this->backupDir = sys_get_temp_dir() . '/move-attachments-backup-' . $suffix;
        $this->store = new AttachmentStore(new LocalFileStorage($this->storageDir));
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        self::removeDirectory($this->storageDir);
        self::removeDirectory($this->backupDir);

        parent::tearDown();
    }

    public function testMovesBlobsToDisk(): void
    {
        $first = $this->blob('erster Inhalt');
        $second = $this->blob('zweiter Inhalt');

        $tester = $this->runCommand([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('umgezogen: 2', $tester->getDisplay());
        foreach ([$first => 'erster Inhalt', $second => 'zweiter Inhalt'] as $id => $content) {
            $attachment = Attachment::query()->findOrFail($id);
            $this->assertSame(Attachment::DRIVER_LOCAL, $attachment->storage_driver);
            $this->assertSame(hash('sha256', $content), $attachment->sha256);
            $this->assertNull($attachment->file_content);
            $this->assertSame($content, $this->store->read($attachment));
        }
    }

    public function testDryRunChangesNothing(): void
    {
        $id = $this->blob('bleibt');

        $tester = $this->runCommand(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(Attachment::DRIVER_DATABASE, Attachment::query()->findOrFail($id)->storage_driver);
        $this->assertSame([], $this->storedFiles());
    }

    public function testSecondRunMovesNothing(): void
    {
        $this->blob('einmal');
        $this->runCommand([]);

        $tester = $this->runCommand([]);

        $this->assertStringContainsString('umgezogen: 0', $tester->getDisplay());
        $this->assertCount(1, $this->storedFiles());
    }

    public function testLengthMismatchLeavesRowAndNoFile(): void
    {
        $id = $this->blob('stimmt nicht', 999);

        $tester = $this->runCommand([]);

        $this->assertStringContainsString('fehlgeschlagen: 1', $tester->getDisplay());
        $attachment = Attachment::query()->findOrFail($id);
        $this->assertSame(Attachment::DRIVER_DATABASE, $attachment->storage_driver);
        $this->assertSame('stimmt nicht', $attachment->file_content);
        $this->assertSame([], $this->storedFiles());
    }

    /**
     * Die Datei wird nach dem Ablegen zurückgelesen und gegen den BLOB
     * geprüft. Kommt etwas anderes zurück (defekter Datenträger, volles
     * Volume), bleibt die Zeile in der Datenbank, und die kaputte Datei wird
     * entfernt.
     */
    public function testChecksumMismatchLeavesRowAndNoFile(): void
    {
        $id = $this->blob('unversehrt');
        $this->store = new AttachmentStore(new CorruptingFileStorage(new LocalFileStorage($this->storageDir)));

        $tester = $this->runCommand([]);

        $this->assertStringContainsString('fehlgeschlagen: 1', $tester->getDisplay());
        $attachment = Attachment::query()->findOrFail($id);
        $this->assertSame(Attachment::DRIVER_DATABASE, $attachment->storage_driver);
        $this->assertSame('unversehrt', $attachment->file_content);
        $this->assertSame([], $this->storedFiles());
    }

    /**
     * Wird ein Anhang während des Laufs gelöscht, ist das kein Fehlschlag:
     * Es gibt nichts mehr umzuziehen. Er zählt als übersprungen und setzt den
     * Rückgabewert nicht auf FAILURE.
     */
    public function testRowDeletedDuringTheRunIsSkippedNotFailed(): void
    {
        $command = new MoveAttachmentsToDiskCommand($this->store, new BackupLock($this->backupDir), new NullLogger());
        $moveOne = new \ReflectionMethod($command, 'moveOne');

        $this->assertSame('gone', $moveOne->invoke($command, 987654321, 5));
        $this->assertSame([], $this->storedFiles());
    }

    public function testLimitStopsAfterN(): void
    {
        $this->blob('a');
        $this->blob('b');
        $this->blob('c');

        $tester = $this->runCommand(['--limit' => '2']);

        $this->assertStringContainsString('umgezogen: 2', $tester->getDisplay());
        $this->assertStringContainsString('verbleibend: 1', $tester->getDisplay());
    }

    public function testAbortsWhenBackupLockIsHeld(): void
    {
        $id = $this->blob('gesperrt');

        $tester = (new BackupLock($this->backupDir))->run(fn (): CommandTester => $this->runCommand([]));

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame(Attachment::DRIVER_DATABASE, Attachment::query()->findOrFail($id)->storage_driver);
        $this->assertSame([], $this->storedFiles());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runCommand(array $options): CommandTester
    {
        $command = new MoveAttachmentsToDiskCommand($this->store, new BackupLock($this->backupDir), new NullLogger());
        $tester = new CommandTester($command);
        $tester->execute($options);

        return $tester;
    }

    private function blob(string $content, ?int $fileSize = null): int
    {
        return (int) Attachment::create([
            'entity_type' => self::ENTITY_TYPE,
            'entity_id' => 1,
            'filename' => bin2hex(random_bytes(8)) . '_x.pdf',
            'original_name' => 'x.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => $fileSize ?? strlen($content),
            'file_content' => $content,
        ])->id;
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
