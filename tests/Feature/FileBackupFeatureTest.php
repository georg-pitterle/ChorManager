<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\FileFolderShare as Share;
use App\Models\FileVersion;
use App\Models\StoredFile;
use App\Services\AttachmentStore;
use App\Services\BackupService;
use App\Services\Files\FileAccessService;
use App\Services\Files\FileActor;
use App\Services\Files\FileBackupService;
use App\Services\Files\FileFolderService;
use App\Services\Files\FileQuotaService;
use App\Services\Files\FileService;
use App\Services\Files\FileStorageRegistry;
use App\Services\SessionInvalidationService;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\Unit\Services\Fakes\FakeDumpRunner;

/**
 * Dateien der Dateiverwaltung gehören ins Backup. Gesichert wird inkrementell in
 * einen Pool neben den Dumps; jedes Backup hält ein Manifest mit Pfad und Prüfsumme.
 */
class FileBackupFeatureTest extends TestCase
{
    use FileFixtures;

    private string $backupDir;
    private FakeDumpRunner $dumpRunner;
    private int $clock = 1_800_000_000;
    private FileService $files;
    private FileActor $actor;
    private \App\Models\FileFolder $folder;

    protected function setUp(): void
    {
        $this->setUpFileFixtures();
        $this->backupDir = sys_get_temp_dir() . '/files-backup-' . bin2hex(random_bytes(6));
        $this->dumpRunner = new FakeDumpRunner();

        $access = new FileAccessService();
        $quota = new FileQuotaService($access, 0);
        $this->files = new FileService(
            $access,
            new FileFolderService($access, $quota, new NullLogger()),
            $quota,
            new FileStorageRegistry($this->storage()),
            new NullLogger(),
            1 << 20,
            5
        );

        $member = $this->createMember();
        $this->folder = $this->createFolder('Sicherung');
        $this->share($this->folder, 'user', (int) $member->id, Share::LEVEL_EDIT);
        $this->actor = $this->actor($member);
    }

    protected function tearDown(): void
    {
        self::removeDirectory($this->backupDir);
        $this->tearDownFileFixtures();
    }

    private function backups(bool $withFiles = true, ?\Psr\Log\LoggerInterface $logger = null): BackupService
    {
        return new BackupService(
            $this->dumpRunner,
            new NullLogger(),
            $this->backupDir,
            0,
            0,
            true,
            'db_test',
            'test',
            null,
            new SessionInvalidationService(),
            fn (): int => $this->clock++,
            $withFiles ? new FileBackupService($this->storage(), $logger ?? new NullLogger()) : null
        );
    }

    private function upload(string $name, string $content): StoredFile
    {
        $stream = (new StreamFactory())->createStream($content);

        return $this->files->upload($this->actor, $this->folder, new UploadedFile($stream, $name, 'text/plain', 1))->file;
    }

    private function pathOf(StoredFile $file): string
    {
        return (string) FileVersion::findOrFail($file->current_version_id)->storage_path;
    }

    /** Pfade der Versionen, die diese Test-Transaktion angelegt hat. */
    private function poolHas(string $path): bool
    {
        return is_file($this->backupDir . '/files/' . $path);
    }

    public function testBackupWritesManifestAndCopiesFilesIntoPool(): void
    {
        $file = $this->upload('Noten.pdf', 'Inhalt A');

        $meta = $this->backups()->create(BackupService::TYPE_MANUAL, null);

        $this->assertGreaterThanOrEqual(1, $meta['files_count']);
        $this->assertFileExists($this->backupDir . '/' . $meta['id'] . '.files.json');
        $this->assertTrue($this->poolHas($this->pathOf($file)));
    }

    public function testSecondBackupDoesNotCopyAgain(): void
    {
        $file = $this->upload('Noten.pdf', 'Inhalt A');
        $service = $this->backups();
        $service->create(BackupService::TYPE_MANUAL, null);
        $poolFile = $this->backupDir . '/files/' . $this->pathOf($file);
        touch($poolFile, 1_000_000_000);
        clearstatcache();

        $service->create(BackupService::TYPE_MANUAL, null);
        clearstatcache();

        $this->assertSame(1_000_000_000, filemtime($poolFile));
    }

    public function testRestoreBringsBackMissingStoredFile(): void
    {
        $file = $this->upload('Noten.pdf', 'Inhalt A');
        $path = $this->pathOf($file);
        $service = $this->backups();
        $meta = $service->create(BackupService::TYPE_MANUAL, null);
        $this->storage()->delete($path);

        $service->restore($meta['id']);

        $this->assertSame(1, $this->dumpRunner->restoreCallCount);
        $this->assertSame('Inhalt A', $this->storage()->read($path));
    }

    public function testDamagedPoolAbortsBeforeDatabaseIsTouched(): void
    {
        $file = $this->upload('Noten.pdf', 'Inhalt A');
        $service = $this->backups();
        $meta = $service->create(BackupService::TYPE_MANUAL, null);
        file_put_contents($this->backupDir . '/files/' . $this->pathOf($file), 'verfälscht');

        try {
            $service->restore($meta['id']);
            $this->fail('Verfälschte Pool-Datei nicht bemerkt.');
        } catch (\RuntimeException) {
            $this->assertSame(0, $this->dumpRunner->restoreCallCount);
        }

        unlink($this->backupDir . '/files/' . $this->pathOf($file));
        $this->expectException(\RuntimeException::class);
        $service->restore($meta['id']);
    }

    public function testDeletingBackupsCollectsOnlyUnreferencedPoolFiles(): void
    {
        $first = $this->upload('eins.txt', 'eins');
        $service = $this->backups();
        $a = $service->create(BackupService::TYPE_MANUAL, null);
        $second = $this->upload('zwei.txt', 'zwei');
        $b = $service->create(BackupService::TYPE_MANUAL, null);

        $service->delete($a['id']);
        $this->assertTrue($this->poolHas($this->pathOf($first)), 'Backup B braucht die Datei noch.');
        $this->assertTrue($this->poolHas($this->pathOf($second)));

        $service->delete($b['id']);
        $this->assertFalse($this->poolHas($this->pathOf($first)));
        $this->assertFalse($this->poolHas($this->pathOf($second)));
    }

    public function testDeletingBackupSparesFilesOfBackupStillInProgress(): void
    {
        $service = $this->backups();
        $this->upload('alt.txt', 'alt');
        $old = $service->create(BackupService::TYPE_MANUAL, null);
        $fresh = $this->upload('neu.txt', 'neu');

        // Ein zweites Backup hat seine Dateien schon im Pool, das Manifest fehlt noch.
        $inProgress = new FileBackupService($this->storage(), new NullLogger());
        $inProgress->prepare($this->backupDir);

        $service->delete($old['id']);

        $this->assertTrue($this->poolHas($this->pathOf($fresh)));
    }

    public function testLegacyBackupWithoutManifestStillRestores(): void
    {
        $meta = $this->backups(false)->create(BackupService::TYPE_MANUAL, null);
        $this->assertArrayNotHasKey('files_count', $meta);

        $this->backups()->restore($meta['id']);

        $this->assertSame(1, $this->dumpRunner->restoreCallCount);
    }

    public function testMissingStoredFileIsSkippedInsteadOfBreakingEveryBackup(): void
    {
        $lost = $this->upload('weg.txt', 'weg');
        $kept = $this->upload('da.txt', 'da');
        $this->storage()->delete($this->pathOf($lost));

        $meta = $this->backups()->create(BackupService::TYPE_MANUAL, null);

        $this->assertSame(1, $meta['files_missing']);
        $this->assertTrue($this->poolHas($this->pathOf($kept)));
    }

    public function testLocalAttachmentIsInManifestAndPool(): void
    {
        [, $path, $sha256] = $this->attachmentOnDisk('Noten auf der Platte');

        $meta = $this->backups()->create(BackupService::TYPE_MANUAL, null);

        $manifest = json_decode(
            (string) file_get_contents($this->backupDir . '/' . $meta['id'] . '.files.json'),
            true
        );
        $this->assertContains($path, array_column($manifest['files'], 'storage_path'));
        $this->assertTrue($this->poolHas($path));
        $this->assertSame($sha256, hash_file('sha256', $this->backupDir . '/files/' . $path));
    }

    /**
     * Über den Code entsteht keine Zeile auf der Platte ohne Prüfsumme. Kommt
     * doch eine vor (Handkorrektur, Fremdimport), darf der Anhang nicht still
     * aus dem Backup fallen: Die Prüfsumme wird aus der Datei nachgerechnet.
     */
    public function testLocalAttachmentWithoutChecksumIsStillBackedUp(): void
    {
        [$id, $path, $sha256] = $this->attachmentOnDisk('ohne Prüfsumme');
        Attachment::query()->whereKey($id)->update(['sha256' => null]);

        $meta = $this->backups()->create(BackupService::TYPE_MANUAL, null);

        $manifest = json_decode(
            (string) file_get_contents($this->backupDir . '/' . $meta['id'] . '.files.json'),
            true
        );
        $entries = array_column($manifest['files'], 'sha256', 'storage_path');
        $this->assertSame($sha256, $entries[$path] ?? null);
        $this->assertTrue($this->poolHas($path));
    }

    /**
     * Wird ein Anhang gelöscht, während ein Backup läuft, kann seine Zeile
     * schon im Dump stehen. Die Datei bleibt deshalb liegen und ist vorgemerkt;
     * finalize() nimmt sie in den Pool und löscht sie erst danach.
     */
    public function testFileDeletedDuringBackupIsKeptForTheBackupAndRemovedAfterwards(): void
    {
        [$id, $path] = $this->attachmentOnDisk('während des Backups gelöscht');
        $deferred = new \App\Services\Files\DeferredFileDeletes($this->backupDir);
        $attachments = new \App\Services\EntityAttachmentService(
            new NullLogger(),
            new AttachmentStore($this->storage(), $deferred)
        );
        $service = $this->backups();

        // Ein anderer Vorgang hält die Sperre (eigener Dateizeiger wie ein
        // zweiter Prozess); in dieser Zeit wird der Anhang gelöscht.
        (new \App\Services\BackupLock($this->backupDir))->run(function () use ($attachments, $id, $path): void {
            $attachments->deleteForEntity('task', 1, $id);
            $this->assertTrue($this->storage()->exists($path), 'Während des Backups bleibt die Datei liegen.');
        });

        $meta = $service->create(BackupService::TYPE_MANUAL, null);

        $manifest = json_decode(
            (string) file_get_contents($this->backupDir . '/' . $meta['id'] . '.files.json'),
            true
        );
        $this->assertContains($path, array_column($manifest['files'], 'storage_path'));
        $this->assertTrue($this->poolHas($path), 'Im Pool für einen Dump, der die Zeile noch enthält.');
        $this->assertFalse($this->storage()->exists($path), 'Nach dem Backup aus der Ablage entfernt.');
        $this->assertSame([], $deferred->take(), 'Die Vormerkliste ist abgearbeitet.');
    }

    public function testRestoreWritesMissingAttachmentFile(): void
    {
        [, $path] = $this->attachmentOnDisk('Wiederherstellen');
        $service = $this->backups();
        $meta = $service->create(BackupService::TYPE_MANUAL, null);
        $this->storage()->delete($path);

        $service->restore($meta['id']);

        $this->assertSame('Wiederherstellen', $this->storage()->read($path));
    }

    public function testDatabaseAttachmentNotInManifest(): void
    {
        $this->upload('Noten.pdf', 'Inhalt A');
        Attachment::create([
            'entity_type' => 'task',
            'entity_id' => 1,
            'filename' => 'alt.pdf',
            'original_name' => 'alt.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 3,
            'file_content' => 'alt',
        ]);

        $meta = $this->backups()->create(BackupService::TYPE_MANUAL, null);

        $manifest = json_decode(
            (string) file_get_contents($this->backupDir . '/' . $meta['id'] . '.files.json'),
            true
        );
        $this->assertSame(['local'], array_values(array_unique(array_column($manifest['files'], 'storage_driver'))));
        $this->assertSame(1, $meta['files_count'], 'Nur die Datei der Dateiablage, kein BLOB.');
    }

    /**
     * Ein verlorener Anhang darf nicht jedes weitere Backup verhindern - aber
     * still bleiben darf er auch nicht: Fehler statt Warnung, mit Herkunft und
     * ID, ohne Namen.
     */
    public function testMissingAttachmentFileLogsErrorWithOrigin(): void
    {
        [$id, $path] = $this->attachmentOnDisk('verloren');
        $this->storage()->delete($path);
        $handler = new TestHandler();

        $meta = $this->backups(true, new Logger('test', [$handler]))->create(BackupService::TYPE_MANUAL, null);

        $this->assertSame(1, $meta['files_missing']);
        $missing = array_values(array_filter(
            $handler->getRecords(),
            static fn ($record): bool => ($record->context['event'] ?? null) === 'backup.files.missing'
        ));
        $this->assertCount(1, $missing);
        $this->assertSame(Level::Error, $missing[0]->level);
        $this->assertSame('attachment', $missing[0]->context['origin']);
        $this->assertSame($id, $missing[0]->context['attachment_id']);
    }

    /**
     * @return array{0: int, 1: string, 2: string}
     */
    private function attachmentOnDisk(string $content): array
    {
        $source = (string) tempnam(sys_get_temp_dir(), 'backup-attachment-');
        file_put_contents($source, $content);
        $stored = (new AttachmentStore($this->storage()))->store($source);
        unlink($source);

        $attachment = Attachment::create([
            'entity_type' => 'task',
            'entity_id' => 1,
            'filename' => 'anhang.pdf',
            'original_name' => 'anhang.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => $stored['size'],
            'storage_driver' => Attachment::DRIVER_LOCAL,
            'storage_path' => $stored['storage_path'],
            'sha256' => $stored['sha256'],
        ]);

        return [(int) $attachment->id, $stored['storage_path'], $stored['sha256']];
    }

    public function testContainerWiresFileBackupIntoBackupService(): void
    {
        $builder = new \DI\ContainerBuilder();
        (require dirname(__DIR__, 2) . '/src/Settings.php')($builder);
        (require dirname(__DIR__, 2) . '/src/Dependencies.php')($builder);
        $container = $builder->build();
        $container->set(\Illuminate\Database\Capsule\Manager::class, \Tests\Unit\Bootstrap::getCapsule());

        $service = $container->get(BackupService::class);

        $property = new \ReflectionProperty(BackupService::class, 'fileBackup');
        $this->assertInstanceOf(FileBackupService::class, $property->getValue($service));
    }

    public function testContainerPassesAllKnownMailKeyIdsToBackupService(): void
    {
        $builder = new \DI\ContainerBuilder();
        (require dirname(__DIR__, 2) . '/src/Settings.php')($builder);
        (require dirname(__DIR__, 2) . '/src/Dependencies.php')($builder);
        $container = $builder->build();
        $container->set(\Illuminate\Database\Capsule\Manager::class, \Tests\Unit\Bootstrap::getCapsule());

        $known = $container->get(\App\Services\MailCredentialCryptoService::class)->knownKeyIds();
        $service = $container->get(BackupService::class);

        $property = new \ReflectionProperty(BackupService::class, 'acceptedMailKeyIds');
        $this->assertCount(2, $known, 'Aktiver Schlüssel in v3 und v2.');
        $this->assertSame($known, $property->getValue($service));
    }

    private const IMPORT_ID = 'backup_manual_20260101T000000Z_0badc0de';

    private static function poolPath(string $seed): string
    {
        $hash = md5($seed);

        return substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . '/' . $hash;
    }

    /**
     * @param array<string, string> $contents storage_path => Inhalt
     * @param array<string, string> $hashes   abweichende Prüfsummen je Pfad
     */
    private static function manifestJson(string $backupId, array $contents, array $hashes = []): string
    {
        $files = [];
        foreach ($contents as $path => $content) {
            $files[] = [
                'storage_driver' => 'local',
                'storage_path' => $path,
                'size' => strlen($content),
                'sha256' => $hashes[$path] ?? hash('sha256', $content),
            ];
        }

        return (string) json_encode(['version' => 1, 'backup_id' => $backupId, 'files' => $files]);
    }

    /** @param array<string, string> $contents */
    private static function opener(array $contents): \Closure
    {
        return static function (string $path) use ($contents) {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $contents[$path]);
            rewind($stream);

            return $stream;
        };
    }

    private function writePool(string $path, string $content): void
    {
        $target = $this->backupDir . '/files/' . $path;
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0750, true);
        }
        file_put_contents($target, $content);
    }

    private function importer(): FileBackupService
    {
        if (!is_dir($this->backupDir)) {
            mkdir($this->backupDir, 0750, true);
        }

        return new FileBackupService($this->storage(), new NullLogger());
    }

    public function testImportFilesWritesMissingFilesAndManifest(): void
    {
        $contents = [self::poolPath('a') => 'Inhalt A', self::poolPath('b') => 'Inhalt B'];
        $manifest = self::manifestJson(self::IMPORT_ID, $contents);

        $this->importer()->importFiles($this->backupDir, self::IMPORT_ID, $manifest, self::opener($contents));

        foreach ($contents as $path => $content) {
            $this->assertSame($content, file_get_contents($this->backupDir . '/files/' . $path));
        }
        $this->assertSame($manifest, file_get_contents($this->backupDir . '/' . self::IMPORT_ID . '.files.json'));
    }

    public function testImportFilesKeepsIdenticalPoolFileWithoutRewriting(): void
    {
        $path = self::poolPath('a');
        $this->importer();
        $this->writePool($path, 'Inhalt A');
        touch($this->backupDir . '/files/' . $path, 1_000_000_000);
        clearstatcache();

        $this->importer()->importFiles(
            $this->backupDir,
            self::IMPORT_ID,
            self::manifestJson(self::IMPORT_ID, [$path => 'Inhalt A']),
            self::opener([$path => 'Inhalt A'])
        );
        clearstatcache();

        $this->assertSame(1_000_000_000, filemtime($this->backupDir . '/files/' . $path));
    }

    public function testImportFilesRejectsPoolConflictAndLeavesPoolFileUntouched(): void
    {
        $path = self::poolPath('a');
        $this->importer();
        $this->writePool($path, 'alt');

        try {
            $this->importer()->importFiles(
                $this->backupDir,
                self::IMPORT_ID,
                self::manifestJson(self::IMPORT_ID, [$path => 'neu']),
                self::opener([$path => 'neu'])
            );
            $this->fail('Pool-Konflikt nicht bemerkt.');
        } catch (\RuntimeException) {
        }

        $this->assertSame('alt', file_get_contents($this->backupDir . '/files/' . $path));
        $this->assertFileDoesNotExist($this->backupDir . '/' . self::IMPORT_ID . '.files.json');
    }

    public function testImportFilesRejectsHashMismatchAndRemovesOnlyNewlyWrittenFiles(): void
    {
        $good = self::poolPath('gut');
        $bad = self::poolPath('schlecht');
        $existing = self::poolPath('vorher');
        $this->importer();
        $this->writePool($existing, 'vorher');
        $contents = [$existing => 'vorher', $good => 'gut', $bad => 'schlecht'];

        try {
            $this->importer()->importFiles(
                $this->backupDir,
                self::IMPORT_ID,
                self::manifestJson(self::IMPORT_ID, $contents, [$bad => hash('sha256', 'anders')]),
                self::opener($contents)
            );
            $this->fail('Falsche Prüfsumme nicht bemerkt.');
        } catch (\RuntimeException) {
        }

        $this->assertFileDoesNotExist($this->backupDir . '/files/' . $good);
        $this->assertFileDoesNotExist($this->backupDir . '/files/' . $bad);
        $this->assertSame('vorher', file_get_contents($this->backupDir . '/files/' . $existing));
        $this->assertFileDoesNotExist($this->backupDir . '/' . self::IMPORT_ID . '.files.json');
    }

    public function testImportFilesRejectsManifestOfAnotherBackupId(): void
    {
        $path = self::poolPath('a');

        $this->expectException(\RuntimeException::class);
        $this->importer()->importFiles(
            $this->backupDir,
            self::IMPORT_ID,
            self::manifestJson('backup_manual_20260101T000000Z_ffffffff', [$path => 'A']),
            self::opener([$path => 'A'])
        );
    }

    public function testImportFilesRejectsInvalidPathInManifest(): void
    {
        $this->expectException(\RuntimeException::class);
        try {
            $this->importer()->importFiles(
                $this->backupDir,
                self::IMPORT_ID,
                self::manifestJson(self::IMPORT_ID, ['../x' => 'A']),
                self::opener(['../x' => 'A'])
            );
        } finally {
            $this->assertFileDoesNotExist($this->backupDir . '/x');
        }
    }
}
