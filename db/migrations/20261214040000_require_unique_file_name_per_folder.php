<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Der Name einer Datei und eines Unterordners wird je Ordner eindeutig.
 *
 * Gesichert hat das bisher allein die Anwendung: `FileService::upload()` sucht
 * vor dem Anlegen nach dem Namen, `FileFolderService::assertNameFree()` tut
 * dasselbe für Ordner. Beides ist ein Blick und danach ein Schreibvorgang - zwei
 * gleichzeitige Uploads desselben Namens kommen beide am Blick vorbei. Danach
 * liegen zwei gleich benannte Zeilen im selben Ordner, und welche davon
 * `->first()` erwischt, entscheidet die Datenbank: Ersetzen, Umbenennen und
 * Löschen treffen eine beliebige der beiden.
 *
 * Dieselbe Lücke wurde für `roles.name` (20261123120000), `event_types.name`
 * (20261123130000) und `sponsor_packages.name` (20261130120000) geschlossen; die
 * Dateiablage war die letzte Stelle, an der nur die Anwendung aufpasste.
 * Gefunden im rotierenden Review-Lauf 104, entschieden in der Nacharbeit dazu.
 *
 * ## Warum nicht einfach UNIQUE(folder_id, name)
 *
 * Weil beide Tabellen weich löschen. Eine Zeile im Papierkorb behält ihren
 * Namen, und `FileTrashService::restoreFile()` sucht beim Wiederherstellen erst
 * einen freien. Ein Schlüssel über `name` hätte den Namen also an die gelöschte
 * Zeile gebunden: Eine neue Datei gleichen Namens wäre nicht mehr anzulegen,
 * solange die alte im Papierkorb liegt - und dort liegt sie, bis jemand ihn
 * leert.
 *
 * Der Schlüssel greift deshalb über eine generierte Spalte, die nur für lebende
 * Zeilen einen Wert trägt: `name_live` ist `name`, solange `deleted_at` leer
 * ist, und sonst NULL. MySQL hält zwei NULL in einem eindeutigen Schlüssel für
 * verschieden, also fallen die Zeilen im Papierkorb von selbst heraus - beliebig
 * viele gleich benannte dürfen dort liegen, lebende nicht.
 *
 * ## Warum file_folders eine zweite Spalte braucht
 *
 * Die Teamordner sind die Wurzel und tragen `parent_id = NULL`. Dieselbe
 * NULL-Regel, die den Papierkorb freistellt, hätte damit ausgerechnet sie
 * freigestellt: Zwei gleich benannte Teamordner wären durchgegangen, obwohl
 * `assertNameFree()` sie mit `whereNull('parent_id')` sehr wohl prüft.
 * `parent_scope` setzt deshalb 0 an die Stelle der fehlenden Eltern.
 *
 * ## Was stehen bleibt
 *
 * Die bestehenden Schlüssel `folder_id (folder_id, name)` und
 * `parent_id (parent_id, name)` aus 20260929090000 bleiben: Die Anwendung sucht
 * mit `name`, nicht mit `name_live`, und diese Abfragen trägt weiterhin nur der
 * alte Schlüssel.
 *
 * Generierte Spalten sind `VIRTUAL`, kosten also keinen Platz in der Zeile und
 * werden beim Lesen berechnet. Geschrieben werden sie nie - die Modelle führen
 * sie nicht in `$fillable`, und `mysqldump` lässt sie aus der Werteliste heraus,
 * ein Backup spielt also unverändert zurück.
 */
final class RequireUniqueFileNamePerFolder extends AbstractMigration
{
    /**
     * Die Namen, die in einem Ordner mehr als einmal leben.
     *
     * `private` wie bei den drei Namensschlüsseln aus dem November und aus
     * demselben Grund: Hier steht kein Datenverlust bevor. Wäre das Prädikat
     * falsch, verweigerte MySQL den Index von selbst; die Zählung macht daraus
     * nur eine Meldung, die sagt, was zu bereinigen ist. Zusammengeführt wird
     * nichts - welche der beiden Zeilen die gewollte ist, sagt der Datenbestand
     * nicht.
     */
    private const DUPLICATE_FILE_NAMES_SQL = <<<'SQL'
        SELECT folder_id, name, COUNT(*) AS copies
        FROM files
        WHERE deleted_at IS NULL
        GROUP BY folder_id, name
        HAVING copies > 1
        ORDER BY folder_id, name
        SQL;

    private const DUPLICATE_FOLDER_NAMES_SQL = <<<'SQL'
        SELECT COALESCE(parent_id, 0) AS parent_scope, name, COUNT(*) AS copies
        FROM file_folders
        WHERE deleted_at IS NULL
        GROUP BY parent_scope, name
        HAVING copies > 1
        ORDER BY parent_scope, name
        SQL;

    private const FILE_INDEX = 'uq_files_folder_name';
    private const FOLDER_INDEX = 'uq_file_folders_parent_name';

    public function up(): void
    {
        // Prüfung vor dem verengenden Schritt: Steht ein Name doppelt, bricht
        // das ALTER mit "Duplicate entry" ab und nennt nur das erste Paar. Die
        // Zählung nennt alle auf einmal, damit sie in einem Zug zu bereinigen
        // sind statt in so vielen Anläufen, wie es Doppelungen gibt.
        $this->assertNoDuplicates(
            $this->fetchAll(self::DUPLICATE_FILE_NAMES_SQL),
            'files',
            'folder_id'
        );
        $this->assertNoDuplicates(
            $this->fetchAll(self::DUPLICATE_FOLDER_NAMES_SQL),
            'file_folders',
            'parent_scope'
        );

        $this->execute(
            'ALTER TABLE files ADD COLUMN name_live VARCHAR(255) '
            . 'GENERATED ALWAYS AS (IF(deleted_at IS NULL, name, NULL)) VIRTUAL'
        );
        $this->table('files')
            ->addIndex(['folder_id', 'name_live'], ['unique' => true, 'name' => self::FILE_INDEX])
            ->update();

        // Kein NOT NULL an parent_scope: MariaDB weist es an einer generierten
        // Spalte ab. COALESCE sorgt ohnehin dafür, dass nie NULL darin steht.
        $this->execute(
            'ALTER TABLE file_folders '
            . 'ADD COLUMN parent_scope INT UNSIGNED GENERATED ALWAYS AS (COALESCE(parent_id, 0)) VIRTUAL, '
            . 'ADD COLUMN name_live VARCHAR(255) '
            . 'GENERATED ALWAYS AS (IF(deleted_at IS NULL, name, NULL)) VIRTUAL'
        );
        $this->table('file_folders')
            ->addIndex(['parent_scope', 'name_live'], ['unique' => true, 'name' => self::FOLDER_INDEX])
            ->update();
    }

    public function down(): void
    {
        // Keine Zählung nötig: Die drei Spalten sind berechnet, sie tragen
        // nichts, was nicht in `name`, `parent_id` und `deleted_at` stehen
        // bliebe. Der Rückbau nimmt nur die Zusicherung zurück.
        $this->table('files')
            ->removeIndexByName(self::FILE_INDEX)
            ->removeColumn('name_live')
            ->update();

        $this->table('file_folders')
            ->removeIndexByName(self::FOLDER_INDEX)
            ->removeColumn('name_live')
            ->removeColumn('parent_scope')
            ->update();
    }

    /**
     * @param array<int, array<string, mixed>> $duplicates
     */
    private function assertNoDuplicates(array $duplicates, string $table, string $scopeColumn): void
    {
        if ($duplicates === []) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Eindeutiger Schlüssel auf %s nicht angelegt: %s kommen mehrfach vor. Diese Zeilen '
            . 'zuerst bewusst selbst umbenennen - welche davon die gewollte ist, sagt der '
            . 'Datenbestand nicht.',
            $table,
            implode(', ', array_map(
                static fn (array $row): string => sprintf(
                    '"%s" in %s %d (%dx)',
                    (string) $row['name'],
                    $scopeColumn,
                    (int) $row[$scopeColumn],
                    (int) $row['copies']
                ),
                $duplicates
            ))
        ));
    }
}
