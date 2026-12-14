<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Ein Name gehört in einem Ordner nur einer Datei und einem Unterordner.
 *
 * Gesichert hat das bisher allein die Anwendung: `FileService::upload()` sucht
 * vor dem Anlegen nach dem Namen, `FileFolderService::assertNameFree()` tut
 * dasselbe für Ordner. Beides ist ein Blick und danach ein Schreibvorgang - zwei
 * gleichzeitige Uploads desselben Namens kommen beide am Blick vorbei und legen
 * zwei gleich benannte Zeilen an. Danach entscheidet die Reihenfolge der
 * Datenbank, welche davon `->first()` erwischt: Ersetzen, Umbenennen und Löschen
 * treffen dann eine beliebige der beiden.
 *
 * Dieselbe Lücke wurde für `roles.name` (20261123120000), `event_types.name`
 * (20261123130000) und `sponsor_packages.name` (20261130120000) in der Datenbank
 * geschlossen. Die Dateiablage war die letzte Stelle, an der nur die Anwendung
 * aufpasste; gefunden im rotierenden Review-Lauf 104.
 *
 * Geprüft wird hier an der Anwendung vorbei, direkt an der Datenbank - genau der
 * Weg, den das Rennen nimmt. Die Zusicherung der Anwendung prüfen die
 * Dateiablage-Tests daneben.
 */
final class FileNameIsUniquePerFolderFeatureTest extends TestCase
{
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

    public function testTwoFilesInOneFolderCannotShareAName(): void
    {
        $folder = $this->makeFolder();
        $this->makeFile($folder, 'Satzung.pdf');

        $this->expectException(QueryException::class);
        $this->makeFile($folder, 'Satzung.pdf');
    }

    /**
     * Die Spalte trägt `utf8mb4_unicode_ci`, und `FileService::upload()` sucht
     * mit derselben Kollation. Datenbank und Anwendung müssen deshalb auch bei
     * der Groß- und Kleinschreibung dasselbe sagen, sonst weist die eine ab, was
     * die andere durchlässt.
     */
    public function testTheNameCollidesRegardlessOfCase(): void
    {
        $folder = $this->makeFolder();
        $this->makeFile($folder, 'Satzung.pdf');

        $this->expectException(QueryException::class);
        $this->makeFile($folder, 'satzung.pdf');
    }

    public function testTheSameNameIsFreeInAnotherFolder(): void
    {
        $first = $this->makeFolder();
        $second = $this->makeFolder();

        $this->makeFile($first, 'Satzung.pdf');
        $this->makeFile($second, 'Satzung.pdf');

        $this->assertSame(2, $this->countFiles('Satzung.pdf'));
    }

    /**
     * Der Papierkorb behält den Namen seiner Zeilen, und
     * `FileTrashService::restoreFile()` sucht beim Wiederherstellen erst einen
     * freien. Ein eindeutiger Schlüssel über `name` allein hätte damit den
     * Papierkorb lahmgelegt: Die gelöschte Zeile belegte den Namen weiter, und
     * eine neue Datei desselben Namens wäre nicht mehr anzulegen.
     */
    public function testAFileInTheTrashDoesNotBlockItsName(): void
    {
        $folder = $this->makeFolder();
        $trashed = $this->makeFile($folder, 'Satzung.pdf');

        Capsule::table('files')->where('id', $trashed)->update(['deleted_at' => '2026-12-14 03:00:00']);

        $fresh = $this->makeFile($folder, 'Satzung.pdf');

        $this->assertNotSame($trashed, $fresh);
        $this->assertSame(2, $this->countFiles('Satzung.pdf'));
    }

    /**
     * Mehrere gleich benannte Zeilen im Papierkorb bleiben erlaubt. Sonst wäre
     * schon das Löschen nicht mehr durchzuführen, sobald jemand dieselbe Datei
     * zweimal hintereinander anlegt und wegwirft.
     */
    public function testTheTrashHoldsSeveralFilesOfTheSameName(): void
    {
        $folder = $this->makeFolder();

        foreach ([1, 2, 3] as $round) {
            $id = $this->makeFile($folder, 'Satzung.pdf');
            Capsule::table('files')->where('id', $id)->update(['deleted_at' => '2026-12-14 03:0' . $round . ':00']);
        }

        $this->assertSame(3, $this->countFiles('Satzung.pdf'));
    }

    public function testTwoSubfoldersOfOneFolderCannotShareAName(): void
    {
        $parent = $this->makeFolder();
        $this->makeFolder($parent, 'Protokolle');

        $this->expectException(QueryException::class);
        $this->makeFolder($parent, 'Protokolle');
    }

    /**
     * Die Wurzelordner tragen `parent_id = NULL`, und MySQL hält zwei NULL in
     * einem eindeutigen Schlüssel für verschieden - ein Schlüssel über
     * `parent_id` allein ließe also ausgerechnet die Teamordner frei.
     * `FileFolderService::assertNameFree()` prüft sie dagegen mit
     * `whereNull('parent_id')` sehr wohl.
     */
    public function testTwoRootFoldersCannotShareAName(): void
    {
        $name = 'Vorstand ' . bin2hex(random_bytes(4));
        $this->makeFolder(null, $name);

        $this->expectException(QueryException::class);
        $this->makeFolder(null, $name);
    }

    public function testARootFolderInTheTrashDoesNotBlockItsName(): void
    {
        $name = 'Vorstand ' . bin2hex(random_bytes(4));
        $trashed = $this->makeFolder(null, $name);

        Capsule::table('file_folders')->where('id', $trashed)->update(['deleted_at' => '2026-12-14 03:00:00']);

        $fresh = $this->makeFolder(null, $name);

        $this->assertNotSame($trashed, $fresh);
    }

    /**
     * Ein Unterordner darf heißen wie ein Teamordner - der Schlüssel gilt je
     * Elternordner, nicht über die ganze Tabelle.
     */
    public function testASubfolderMayCarryTheNameOfARootFolder(): void
    {
        $name = 'Vorstand ' . bin2hex(random_bytes(4));
        $root = $this->makeFolder(null, $name);

        $this->makeFolder($root, $name);

        $this->assertSame(
            2,
            Capsule::table('file_folders')->where('name', $name)->count()
        );
    }

    private function makeFolder(?int $parentId = null, ?string $name = null): int
    {
        return (int) Capsule::table('file_folders')->insertGetId([
            'parent_id' => $parentId,
            'name' => $name ?? 'Ordner ' . bin2hex(random_bytes(6)),
            'created_at' => '2026-12-14 03:00:00',
        ]);
    }

    private function makeFile(int $folderId, string $name): int
    {
        return (int) Capsule::table('files')->insertGetId([
            'folder_id' => $folderId,
            'name' => $name,
            'size' => 1024,
            'mime_type' => 'application/pdf',
            'created_at' => '2026-12-14 03:00:00',
        ]);
    }

    private function countFiles(string $name): int
    {
        return Capsule::table('files')->where('name', $name)->count();
    }
}
