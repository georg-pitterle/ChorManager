<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\FileFolderShare as Share;
use App\Services\Files\FileAccessService;
use App\Services\Files\FileActor;
use App\Services\Files\FileFolderService;
use App\Services\Files\FileManagementException;
use App\Services\Files\FileQuotaService;
use App\Services\Files\FileService;
use App\Services\Files\FileShareService;
use App\Services\Files\FileStorageRegistry;
use App\Services\Files\FileTrashService;
use App\Models\FileFolder;
use App\Models\StoredFile;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/**
 * Weist die Dateiablage eine Aktion wegen zu niedriger Stufe ab, steht die
 * Abweisung als `files.access_denied` im Protokoll - auf jedem der vier Wege,
 * die sie treffen können.
 *
 * Anlass ist Antwort B aus Review-Lauf 98: Protokolliert hat die Abweisung nur
 * FileFolderService::requireLevel(). FileService::findWithFileLevel(),
 * FileShareService::requireManage() und FileTrashService::requireContainerLevel()
 * warfen dasselbe FileManagementException::forbidden() still. Wer zu wenig
 * Rechte hatte und es trotzdem versuchte, hinterließ auf drei von vier Wegen
 * nichts - und die eine Zeile, die es schon gab, bewachte kein Test.
 */
final class FileAccessDenialIsLoggedFeatureTest extends TestCase
{
    use FileFixtures;
    use TestHttpHelpers;

    private TestHandler $handler;
    private FileFolderService $folders;
    private FileService $files;
    private FileShareService $shares;
    private FileTrashService $trash;

    protected function setUp(): void
    {
        $this->setUpFileFixtures();

        [$logger, $handler] = $this->logger();
        $this->handler = $handler;

        $access = new FileAccessService();
        $quota = new FileQuotaService($access, 0);
        $registry = new FileStorageRegistry($this->storage());
        $this->folders = new FileFolderService($access, $quota, $logger);
        $this->files = new FileService($access, $this->folders, $quota, $registry, $logger, 1 << 20, 5);
        $this->shares = new FileShareService($access, $this->folders, $logger);
        $this->trash = new FileTrashService($access, $this->files, $registry, $logger, 30);
    }

    protected function tearDown(): void
    {
        $this->tearDownFileFixtures();
    }

    /**
     * Ein Ordner, auf den der Rückgabewert nur lesen darf, und eine Datei darin,
     * die ein Bearbeiter hochgeladen hat.
     *
     * @return array{0: FileActor, 1: FileFolder, 2: StoredFile}
     */
    private function readerWithFile(): array
    {
        $editor = $this->actor($this->createMember('Bearbeiter'));
        $reader = $this->createMember('Leser');
        $root = $this->createFolder('Wurzel');
        $this->share($root, 'user', $editor->userId, Share::LEVEL_EDIT);
        $this->share($root, 'user', (int) $reader->id, Share::LEVEL_READ);

        $stream = (new StreamFactory())->createStream('Inhalt');
        $file = $this->files->upload(
            $editor,
            $root,
            new UploadedFile($stream, 'Noten.txt', 'text/plain', 6)
        )->file;

        return [$this->actor($reader), $root, $file];
    }

    public function testRenamingAFolderWithoutTheLevelIsLogged(): void
    {
        [$reader, $root] = $this->readerWithFile();

        $this->expectException(FileManagementException::class);

        try {
            $this->folders->rename($reader, $root, 'Neuer Name');
        } finally {
            $record = $this->recordFor($this->handler, 'files.access_denied');
            self::assertNotNull($record, 'Das Umbenennen ohne Stufe muss protokolliert werden.');
            self::assertSame((int) $root->id, $record->context['folder_id']);
            self::assertSame(Share::LEVEL_EDIT, $record->context['required_level']);
            self::assertSame(Share::LEVEL_READ, $record->context['actual_level']);
            self::assertSame($reader->userId, $record->context['user_id']);
        }
    }

    public function testEditingAFileWithoutTheLevelIsLogged(): void
    {
        [$reader, , $file] = $this->readerWithFile();

        try {
            $this->files->findWithFileLevel($reader, (int) $file->id, Share::LEVEL_EDIT);
            self::fail('Lesen allein darf keine Bearbeiten-Stufe liefern.');
        } catch (FileManagementException $exception) {
            self::assertSame(403, $exception->status);
        }

        $record = $this->recordFor($this->handler, 'files.access_denied');
        self::assertNotNull($record, 'Die Abweisung an der Datei muss protokolliert werden.');
        self::assertSame((int) $file->id, $record->context['file_id']);
        self::assertSame(Share::LEVEL_EDIT, $record->context['required_level']);
        self::assertSame(Share::LEVEL_READ, $record->context['actual_level']);
        self::assertSame($reader->userId, $record->context['user_id']);
    }

    public function testSettingFileSharesWithoutManageIsLogged(): void
    {
        [$reader, , $file] = $this->readerWithFile();

        try {
            $this->shares->setShares($reader, $file, []);
            self::fail('Freigaben setzen verlangt die Verwaltungsstufe.');
        } catch (FileManagementException $exception) {
            self::assertSame(403, $exception->status);
        }

        $record = $this->recordFor($this->handler, 'files.access_denied');
        self::assertNotNull($record, 'Die Abweisung beim Freigeben muss protokolliert werden.');
        self::assertSame((int) $file->id, $record->context['file_id']);
        self::assertSame(Share::LEVEL_MANAGE, $record->context['required_level']);
        self::assertSame(Share::LEVEL_READ, $record->context['actual_level']);
    }

    public function testPurgingFromTheTrashWithoutManageIsLogged(): void
    {
        $editor = $this->actor($this->createMember('Bearbeiter'));
        $reader = $this->createMember('Leser');
        $root = $this->createFolder('Wurzel');
        $this->share($root, 'user', $editor->userId, Share::LEVEL_EDIT);
        $this->share($root, 'user', (int) $reader->id, Share::LEVEL_READ);
        $stream = (new StreamFactory())->createStream('Inhalt');
        $file = $this->files->upload(
            $editor,
            $root,
            new UploadedFile($stream, 'Noten.txt', 'text/plain', 6)
        )->file;
        $this->files->trashFile($editor, $file);

        try {
            $this->trash->purgeFile($this->actor($reader), (int) $file->id);
            self::fail('Endgültig löschen verlangt die Verwaltungsstufe.');
        } catch (FileManagementException $exception) {
            self::assertSame(403, $exception->status);
        }

        $record = $this->recordFor($this->handler, 'files.access_denied');
        self::assertNotNull($record, 'Die Abweisung im Papierkorb muss protokolliert werden.');
        self::assertSame((int) $root->id, $record->context['folder_id']);
        self::assertSame(Share::LEVEL_MANAGE, $record->context['required_level']);
        self::assertSame(Share::LEVEL_READ, $record->context['actual_level']);
        self::assertSame((int) $reader->id, $record->context['user_id']);
    }

    /**
     * Gegenprobe: Wer den Ordner gar nicht sieht, bekommt 404 und keine Zeile -
     * sonst stünde im Protokoll, dass es den Ordner gibt.
     */
    public function testAnInvisibleFolderIsNotLoggedAsDenial(): void
    {
        $this->createFolder('Fremd');
        $outsider = $this->actor($this->createMember('Fremder'));
        $folder = $this->createFolder('Wurzel');

        try {
            $this->folders->rename($outsider, $folder, 'Neuer Name');
            self::fail('Ein unsichtbarer Ordner darf sich nicht umbenennen lassen.');
        } catch (FileManagementException $exception) {
            self::assertSame(404, $exception->status);
        }

        self::assertFalse($this->hasEvent($this->handler, 'files.access_denied'));
    }
}
