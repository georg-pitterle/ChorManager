<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\FileFolder;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Der Vorfahre eines Ordners bleibt auch dann ansprechbar, wenn er im
 * Papierkorb liegt.
 *
 * `FileFolder` arbeitet mit SoftDeletes, und ein gelöschter Ordner behält seine
 * Unterordner unverändert - so steht es im Klassenkommentar, und so kommen sie
 * mit ihm zurück. Ohne `withTrashed()` an `parent()` antwortet ein solcher
 * Unterordner auf die Frage nach seinem Vorfahren trotzdem mit `null`, und
 * genau das ist im Dateibereich die Aussage "Teamordner": Nur dort gilt ein
 * Kontingent, und nur dort legt jemand mit "Dateiverwaltung verwalten" neue
 * Wurzeln an (`FileFolder::isRoot()`). Die Beziehung widerspräche damit
 * `parent_id`, das weiter auf den Vorfahren zeigt.
 *
 * Dieselbe Grenze und dieselbe Begründung wie bei `StoredFile::folder()` und
 * `FileVersion::file()`, die beide aus genau diesem Grund `withTrashed()`
 * tragen: Die Zugehörigkeit ist Struktur, die Löschung ein eigenes Merkmal
 * daneben. Auch `FileAccessService::folderTree()` liest den Baum über
 * `FileFolder::withTrashed()` und führt die Löschung als eigenes Feld.
 *
 * Die Freigaben sind davon ausgenommen und tragen bewusst kein
 * `withTrashed()`: `FileShare::file()` und `FileFolderShare::folder()` sollen
 * für ein gelöschtes Ziel leer bleiben, sonst führte eine Freigabe in den
 * Papierkorb.
 */
final class FileFolderParentIncludesTrashedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
    }

    public function testEinUnterordnerNenntSeinenVorfahrenAuchAusDemPapierkorb(): void
    {
        $suffix = bin2hex(random_bytes(4));

        $root = FileFolder::create(['parent_id' => null, 'name' => 'Wurzel ' . $suffix]);
        $child = FileFolder::create(['parent_id' => (int) $root->id, 'name' => 'Unterordner ' . $suffix]);

        try {
            $root->delete();

            $reloaded = FileFolder::find($child->id);
            self::assertInstanceOf(FileFolder::class, $reloaded);
            self::assertSame((int) $root->id, (int) $reloaded->parent_id);

            $parent = $reloaded->parent;

            self::assertInstanceOf(
                FileFolder::class,
                $parent,
                'parent() muss den Vorfahren auch dann liefern, wenn er im Papierkorb liegt - '
                    . 'sonst steht ein begrabener Unterordner als Teamordner da.'
            );
            self::assertSame((int) $root->id, (int) $parent->id);
            self::assertFalse($reloaded->isRoot(), 'Ein Unterordner bleibt ein Unterordner.');
        } finally {
            FileFolder::withTrashed()->whereKey($child->id)->forceDelete();
            FileFolder::withTrashed()->whereKey($root->id)->forceDelete();
        }
    }
}
