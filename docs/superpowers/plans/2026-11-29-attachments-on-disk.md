# Anhänge auf der Platte – Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Anhänge liegen künftig im Speicher der Dateiablage statt als BLOB in `attachments.file_content`; der Bestand zieht per Befehl um, und das Backup sichert sie dedupliziert über den Pool `files/`.

**Architecture:** Ein neuer Dienst `AttachmentStore` ist die einzige Stelle, die weiß, wo ein Anhang liegt (`local` über `LocalFileStorage`, `database` als lesbarer Altbestand). Upload, Auslieferung, Mail-Anhang, WebDAV, Löschen, Backup, Umzugsbefehl und Seed gehen über ihn. Keine Einstellung in der `.env`, kein Rückweg.

**Tech Stack:** PHP 8.4, Slim 4, Eloquent (Capsule), Phinx, PHPUnit, Symfony Console, ddev.

**Spec:** `docs/superpowers/specs/2026-11-29-attachments-on-disk-design.md`

## Global Constraints

- Treiberwerte: `database` (Default, Altbestand) und `local` (= `LocalFileStorage::NAME`).
- Neue Spalten an `attachments`: `storage_driver varchar(20) NOT NULL DEFAULT 'database'`, `storage_path varchar(80) NULL`, `sha256 char(64) NULL`; `file_content` wird `longblob NULL`; Index auf `storage_driver`.
- Kein Rückweg, keine `ATTACHMENT_*`-Variable in `.env`/`Settings.php`.
- Ablage im selben Verzeichnis wie die Dateiablage (`settings['files']['storage_path']` / `FILES_STORAGE_PATH`), unabhängig von `FEATURE_FILES`.
- Weder Dateinamen noch Personennamen in Pfaden oder Protokollzeilen; Protokoll nur mit `attachment_id`, `storage_path`, Zählungen.
- Bezeichner englisch, Kommentare/Meldungen/Testbeschreibungen deutsch mit echten Umlauten (`instructions/naming.md`).
- Schema nur per Phinx (`/phinx-migration`), Kette endet mit `->update()`.
- Tests über `/writing-tests` und `/test-runs`: gefiltert laufen lassen, volle Suite (`ddev composer test`) einmal am Schluss.
- Vor jedem Commit `ddev composer phpcs` (bei Twig zusätzlich `ddev composer twigcs`); Commits auf dem Feature-Branch, am Ende ein Squash (`/git-commit`).
- Nach jedem Task die Checkboxen hier abhaken, im selben Commit (AGENT.md → Pläne).

## Review Focus

1. **Upload mit Abbruch nach `put()`** (z. B. Datenbankfehler beim `create`): Es darf keine verwaiste Datei bleiben. → Test in Task 2.
2. **Anhang-Datei fehlt auf der Platte** (Volume falsch gemountet, Datei von Hand gelöscht): Auslieferung antwortet 404 statt 500 oder leerer Datei, Protokoll `attachment.content.missing`. → Test in Task 3.
3. **Range über das Dateiende hinaus oder `bytes=-500`** an einer `local`-Datei: dieselbe Antwort wie heute bei BLOBs (416 bzw. Suffix-Bereich). → Test in Task 3.
4. **Umzug, während die Backup-Sperre belegt ist**: Der Befehl bricht sauber ab und ändert nichts. → Test in Task 6.
5. **Restore eines Dumps von vor der Umstellung**: BLOB-Zeilen sind danach mit Default `database` sofort lesbar. → Test in Task 3 (Zeile ohne neue Spalten = Default `database` wird ausgeliefert).

---

### Task 1: Schema, Modell und `AttachmentStore`

**Files:**
- Create: `db/migrations/20261201120000_add_storage_columns_to_attachments.php` (Plan nannte 20261130120000 - inzwischen belegt)
- Create: `src/Services/AttachmentStore.php`
- Create: `src/Services/AttachmentContentMissingException.php`
- Modify: `src/Models/Attachment.php` (`$fillable`, neue Konstante `CONTENT_COLUMNS`, `$hidden` um `storage_path`, `sha256`)
- Modify: `src/Dependencies.php` (Bindung `AttachmentStore`)
- Modify: `tests/bootstrap.php` (eigenes `FILES_STORAGE_PATH` je Testlauf)
- Modify: `tests/Feature/DestructiveMigrationGuardTest.php`
- Test: `tests/Unit/Services/AttachmentStoreTest.php`

**Interfaces:**
- Produces:
  - `Attachment::DRIVER_DATABASE = 'database'`, `Attachment::DRIVER_LOCAL = 'local'`
  - `Attachment::CONTENT_COLUMNS` = `METADATA_COLUMNS` + `storage_driver`, `storage_path`, `sha256` (ohne `file_content`)
  - `final class AttachmentStore`
    - `__construct(FileStorage $disk)`
    - `static fromEnvironment(): self` — `LocalFileStorage` aus `EnvHelper::read('FILES_STORAGE_PATH', <gleicher Default wie Settings.php>)`; für die Stellen, die Dienste heute mit `new` ohne Container bauen
    - `store(string $sourcePath): array{storage_path: string, sha256: string, size: int}`
    - `size(Attachment $a): int`
    - `readStream(Attachment $a)` → `resource`
    - `readRange(Attachment $a, int $start, int $length): string`
    - `read(Attachment $a): string`
    - `deleteFile(?string $driver, ?string $storagePath): void` — nur bei `local`, idempotent
  - `final class AttachmentContentMissingException extends \RuntimeException` (trägt `attachmentId`)

- [x] **Step 1: Migration schreiben** (`/phinx-migration`): Spalten laut Global Constraints, `->update()` am Kettenende. `down()` mit Wächter: `SELECT COUNT(*) FROM attachments WHERE storage_driver <> 'database'` > 0 → `RuntimeException` mit „Es liegen %d Anhang/Anhänge auf der Platte. Ein Rückbau würde sie unerreichbar machen.“, danach `MODIFY file_content longblob NOT NULL` und Spalten entfernen. `ddev exec ./vendor/bin/phinx migrate` → grün.
- [x] **Step 2: Wächter-Test** in `DestructiveMigrationGuardTest` nach Muster der vorhandenen Einträge (`require_once` + `use`): Zeile mit `storage_driver='local'` → `down()` wirft, Zeile bleibt.
- [x] **Step 3: `tests/bootstrap.php`:** `FILES_STORAGE_PATH` auf `sys_get_temp_dir() . '/chormanager-test-files-' . <Worker-Token oder getmypid()>` setzen (`putenv`, `$_ENV`, `$_SERVER`, wie bei `FEATURE_OFFICE`), damit `AttachmentStore::fromEnvironment()` in Tests nie `var/files` beschreibt.
- [x] **Step 4: Failing tests** `AttachmentStoreTest` (Temp-Verzeichnis je Test, Muster `LocalFileStorageTest`):
  - `testStoreReturnsPathHashAndSize`: `store()` einer Datei mit Inhalt `"Hallo Chor"` → `storage_path` passt auf `LocalFileStorage::isValidPath`, `sha256 === hash('sha256', 'Hallo Chor')`, `size === 10`.
  - `testReadsLocalAttachment`: `Attachment` mit `storage_driver=local`, `storage_path` aus `store()` → `read()` = Inhalt, `size()` = 10, `readRange($a, 2, 3) === 'llo'`.
  - `testReadsDatabaseAttachment`: `storage_driver=database`, `file_content='abcdef'` → `read()==='abcdef'`, `readRange($a,1,2)==='bc'`, `size()===6`.
  - `testMissingLocalFileThrows`: `local` mit gültigem, aber nicht vorhandenem Pfad → `AttachmentContentMissingException`.
  - `testUnknownDriverThrows`: `storage_driver='s3'` → `\RuntimeException`.
  - `testDeleteFileIgnoresDatabaseAndMissing`: `deleteFile('database', null)` und `deleteFile('local', <fehlend>)` werfen nicht; `deleteFile('local', $path)` entfernt die Datei.
- [x] **Step 5: Run** `ddev php vendor/bin/phpunit --filter AttachmentStoreTest` → FAIL (Klasse fehlt).
- [x] **Step 6: Implementieren** `AttachmentStore`, Exception, Modell-Änderungen, Bindung in `Dependencies.php` (`new AttachmentStore($c->get(LocalFileStorage::class))`). `readStream` für `database` über `php://temp` mit dem BLOB.
- [x] **Step 7: Run** `ddev php vendor/bin/phpunit --filter 'AttachmentStoreTest|DestructiveMigrationGuardTest|BlobAttributesAreHiddenTest|SecretColumnsStayHiddenTest'` → PASS.
- [x] **Step 8: Commit** – „Anhänge: Spalten für den Ablageort und AttachmentStore“.

### Task 2: Upload schreibt auf die Platte

**Files:**
- Modify: `src/Services/EntityAttachmentService.php` (`__construct`, `storeUploads`)
- Test: `tests/Feature/AttachmentStoredOnDiskFeatureTest.php`
- Anpassen: Tests, die nach einem Upload `file_content` prüfen (`grep -rl file_content tests`), z. B. `AttachmentLongFilenameFeatureTest`, `SongLibraryWriteFlowFeatureTest`, `TaskFeatureTest`, `FinanceBusinessLogicTest`

**Interfaces:**
- Consumes: `AttachmentStore::store()`, `::deleteFile()`, `Attachment::DRIVER_LOCAL`
- Produces: `EntityAttachmentService::__construct(LoggerInterface $logger, ?AttachmentStore $store = null)` — `null` → `AttachmentStore::fromEnvironment()`; bestehende `new EntityAttachmentService($logger)`-Aufrufer bleiben gültig.

- [x] **Step 1: Failing tests** `AttachmentStoredOnDiskFeatureTest` (DB-Transaktion je Test, `AttachmentStore` auf Temp-Verzeichnis injiziert):
  - `testUploadLandsOnDisk`: `storeUploads()` mit `UploadedFile` (Inhalt `"%PDF-1.4 Test"`) → Zeile hat `storage_driver='local'`, `storage_path` gesetzt, `sha256 === hash('sha256', $inhalt)`, `file_size === strlen($inhalt)`, `file_content IS NULL`; `$store->read($attachment) === $inhalt`.
  - `testRejectedUploadLeavesNoFile`: Validierung lehnt ab → keine Zeile, Temp-Ablage leer.
  - `testFailedInsertRemovesFile`: `$extraColumns` liefert eine unbekannte Spalte, sodass `Attachment::create` wirft → Ausnahme fliegt, Ablageverzeichnis enthält keine Datei.
- [x] **Step 2: Run** `--filter AttachmentStoredOnDiskFeatureTest` → FAIL.
- [x] **Step 3: Implementieren:** Inhalt nicht mehr per `getContents()` lesen; Upload in eine temporäre Datei (`tempnam` + `moveTo` oder Stream-Kopie), Größe per `filesize`, MIME wie bisher, dann `store()`; `Attachment::create` mit `storage_driver`, `storage_path`, `sha256`, ohne `file_content`; `try/catch` um `create` → `deleteFile()` und erneut werfen; temporäre Datei im `finally` löschen.
- [x] **Step 4: Run** `--filter 'AttachmentStoredOnDisk|Attachment|SongLibrary|TaskFeature|FinanceBusinessLogic|Newsletter.*Attachment'` → PASS (betroffene Tests auf `$store->read()` statt `file_content` umgestellt, Aussage unverändert).
- [x] **Step 5: Commit** – „Anhänge: neue Uploads landen auf der Platte“.

### Task 3: Auslieferung, Mail-Anhang und WebDAV lesen über den Store

**Files:**
- Modify: `src/Services/AttachmentResponseFactory.php`
- Modify: `src/Controllers/AttachmentController.php` (`loadContent`, `notFound`-Pfad)
- Modify: `src/Services/NewsletterAttachmentService.php` (`attachedFiles`, Konstruktor)
- Modify: `src/Services/WebdavTreeService.php` (`loadFile`)
- Modify: `src/Controllers/WebdavController.php` (fehlende Datei → 404)
- Test: `tests/Unit/Services/AttachmentResponseFactoryTest.php` (erweitern), `tests/Feature/AttachmentStoredOnDiskFeatureTest.php` (erweitern)

**Interfaces:**
- Consumes: `AttachmentStore::size/readStream/readRange/read`, `AttachmentContentMissingException`, `Attachment::CONTENT_COLUMNS`
- Produces:
  - `AttachmentResponseFactory::__construct(?AttachmentStore $store = null)` (`null` → `fromEnvironment()`); `download()`/`inline()` unverändert in der Signatur, werfen `AttachmentContentMissingException`.
  - `NewsletterAttachmentService::__construct(?AttachmentStore $store = null)`

- [x] **Step 1: Failing tests:**
  - `AttachmentResponseFactoryTest::testStreamsLocalAttachment`: `download()` einer `local`-Zeile → Body = Inhalt, `Content-Length` = Größe.
  - `::testLocalRangeReturnsExactSlice`: `inline(..., 'bytes=2-4')` → 206, Body `substr($inhalt, 2, 3)`, `Content-Range: bytes 2-4/<size>`.
  - `::testLocalRangeBeyondEndIs416` und `::testLocalSuffixRange` (`bytes=-3` → letzte drei Bytes) — Review Focus 3.
  - `::testDatabaseAttachmentStillServed`: Zeile nur mit `file_content`, `storage_driver` per Default → Body korrekt — Review Focus 5.
  - `AttachmentStoredOnDiskFeatureTest::testMissingFileAnswers404`: `local`-Zeile, Datei gelöscht, Download über `AttachmentController` → 404; Logger-Spy sieht `attachment.content.missing` mit `attachment_id`, ohne `original_name` — Review Focus 2.
  - `::testNewsletterAttachedFilesReadFromDisk`: `attachedFiles()` liefert für eine `local`-Zeile den Inhalt.
  - `::testWebdavServesLocalSong`: Muster `WebdavFeatureTest`, Song-Anhang `local` → GET liefert Inhalt.
- [x] **Step 2: Run** `--filter 'AttachmentResponseFactoryTest|AttachmentStoredOnDisk'` → FAIL.
- [x] **Step 3: Implementieren:** Factory nach Muster `FileResponseFactory` (voll: `readStream` → Body-Stream; Range: `readRange`; `parseRangeHeader()` bleibt). `AttachmentController::loadContent()` lädt nur `CONTENT_COLUMNS` (kein BLOB-Select mehr nötig, die Factory holt den Inhalt) und fängt `AttachmentContentMissingException` → 404 + Protokoll `attachment.content.missing` (`warning`). `attachedFiles()` und `WebdavTreeService::loadFile()` laden `CONTENT_COLUMNS` bzw. lesen über den Store; `WebdavController` antwortet bei fehlender Datei 404. `Dependencies.php`: Factory und Newsletter-Dienst bekommen den Store aus dem Container.
- [x] **Step 4: Run** `--filter 'AttachmentResponseFactory|AttachmentStoredOnDisk|AttachmentAccess|Webdav|Newsletter.*Attachment|Download'` → PASS.
- [x] **Step 5: Commit** – „Anhänge: Auslieferung streamt und liest über den AttachmentStore“.

### Task 4: Jeder Löschweg entfernt auch die Datei

**Files:**
- Modify: `src/Services/EntityAttachmentService.php` (`deleteForEntity`, `deleteManyForEntity`, `deleteAllForEntities`, neue `deleteAttachment`)
- Modify: `src/Controllers/FinanceController.php` (~1116), `src/Controllers/TaskController.php` (~825)
- Test: `tests/Feature/AttachmentDeleteRemovesFileFeatureTest.php`

**Interfaces:**
- Consumes: `AttachmentStore::deleteFile()`
- Produces: `EntityAttachmentService::deleteAttachment(Attachment $attachment): void` (für die Controller, die schon ein geladenes Modell haben)

- [x] **Step 1: Failing tests** (je Weg: Upload über `storeUploads`, dann löschen, dann `is_file` der Ablage prüfen = false):
  - `testDeleteForEntityRemovesFile`, `testDeleteManyRemovesFiles`, `testDeleteAllForEntitiesRemovesFiles` (drei Anhänge an zwei Entitäten),
  - `testEntityCleanupRemovesFiles` (über `EntityCleanupService`, z. B. Lied löschen),
  - `testFinanceAttachmentDeleteRemovesFile`, `testTaskAttachmentDeleteRemovesFile` (über die Controller, Muster `BuildsControllers`),
  - `testDatabaseRowDeleteStillWorks`: `database`-Zeile löschen wirft nicht.
- [x] **Step 2: Run** `--filter AttachmentDeleteRemovesFile` → FAIL.
- [x] **Step 3: Implementieren:** jeweils erst `id`, `storage_driver`, `storage_path` laden (bei vielen Zeilen `chunkById`), Zeilen löschen, danach `deleteFile()` je Zeile. Controller rufen `deleteAttachment()`; bestehende Sperren (Kassabuch-Journal) bleiben davor.
- [x] **Step 4: Run** `--filter 'AttachmentDelete|EntityCleanup|SongAttachmentBulkDelete|Finance|TaskFeature'` → PASS.
- [x] **Step 5: Commit** – „Anhänge: Löschen entfernt auch die Datei auf der Platte“.

### Task 5: Anhänge gehören zum Backup

**Files:**
- Modify: `src/Services/Files/FileBackupService.php` (`currentEntries`, `copyAll`)
- Test: `tests/Feature/FileBackupFeatureTest.php` (erweitern)

**Interfaces:**
- Consumes: Spalten aus Task 1
- Produces: Manifest-Einträge unverändert im Format `{storage_driver, storage_path, size, sha256}`; interner Zusatz `origin` (`file_version` | `attachment`) und `id` nur für das Protokoll, nicht im Manifest.

- [x] **Step 1: Failing tests** in `FileBackupFeatureTest`:
  - `testLocalAttachmentIsInManifestAndPool`: Anhang per `AttachmentStore::store()` + Zeile `local` → nach `BackupService::create('manual')` steht `storage_path` in `<id>.files.json`, Pool-Datei existiert mit gleichem `sha256`.
  - `testRestoreWritesMissingAttachmentFile`: Ablage-Datei löschen, `restore()` → Datei wieder da, Inhalt gleich.
  - `testDatabaseAttachmentNotInManifest`: `database`-Zeile erscheint nicht im Manifest.
  - `testMissingAttachmentFileLogsErrorWithOrigin`: Ablage-Datei vor dem Backup löschen → Backup gelingt, Metadaten `files_missing === 1`, Logger-Spy: Level `error`, `event=backup.files.missing`, `origin=attachment`, `attachment_id` gesetzt.
- [x] **Step 2: Run** `--filter FileBackupFeatureTest` → FAIL.
- [x] **Step 3: Implementieren:** `currentEntries()` vereinigt `file_versions` und `attachments WHERE storage_driver='local'` (`file_size AS size`), Zeilen ohne gültigen Pfad oder ohne `sha256` überspringen; `copyAll()` protokolliert fehlende Dateien mit `error` und `origin`/ID. Die Anzeige „N fehlend“ in `templates/backups/index.twig` existiert bereits.
- [x] **Step 4: Run** `--filter 'FileBackup|BackupService|BackupPackage|ImportBackup|CreateBackupCommand'` → PASS.
- [x] **Step 5: Commit** – „Backup: Anhänge auf der Platte im Datei-Pool sichern“.

### Task 6: Umzugsbefehl

**Files:**
- Create: `src/Commands/MoveAttachmentsToDiskCommand.php`
- Create: `bin/move_attachments_to_disk.php`
- Modify: `src/Dependencies.php`
- Test: `tests/Feature/MoveAttachmentsToDiskCommandTest.php`

**Interfaces:**
- Consumes: `AttachmentStore::store/read/deleteFile`, `BackupLock::run(\Closure)`, `BackupLockedException`
- Produces: Befehl `attachments:move-to-disk`, Optionen `--dry-run`, `--limit=N`, `--batch=50`; Rückgabe `Command::SUCCESS`, bei belegter Sperre `Command::FAILURE`.

- [x] **Step 1: Failing tests** (`CommandTester`, Store auf Temp-Verzeichnis, `BackupLock` auf Temp-Backup-Verzeichnis):
  - `testMovesBlobsToDisk`: zwei `database`-Zeilen → danach `local`, `storage_path`/`sha256` gesetzt, `file_content IS NULL`, `$store->read()` = alter Inhalt; Ausgabe enthält „umgezogen: 2“.
  - `testDryRunChangesNothing`: Zeilen bleiben `database`, Ablage leer.
  - `testSecondRunMovesNothing`: zweiter Lauf → „umgezogen: 0“.
  - `testLengthMismatchLeavesRowAndNoFile`: `file_size` absichtlich falsch → Zeile bleibt `database` mit BLOB, Ablage leer, „fehlgeschlagen: 1“.
  - `testLimitStopsAfterN`: drei Zeilen, `--limit=2` → zwei umgezogen, „verbleibend: 1“.
  - `testAbortsWhenBackupLockIsHeld`: Sperre in einem Closure halten, darin den Befehl starten → `FAILURE`, nichts geändert — Review Focus 4.
- [x] **Step 2: Run** `--filter MoveAttachmentsToDiskCommandTest` → FAIL.
- [x] **Step 3: Implementieren** nach Muster `RotateMailCredentialKeyCommand` (Ausgabe, Protokoll `attachment.move.started|moved|failed|completed`) und `CreateBackupCommand` (Sperre). Ablauf je Zeile laut Spec Punkt 6: BLOB in Temp-Datei, Länge gegen `file_size`, `store()`, zurücklesen und `sha256` vergleichen, `UPDATE … WHERE id=? AND storage_driver='database' AND file_size=?` in einer Transaktion (0 Zeilen → Datei löschen, als fehlgeschlagen zählen), bei Fehler Datei löschen und weiter. Am Ende Hinweis: „Die Tabelle schrumpft auf der Platte erst nach OPTIMIZE TABLE attachments.“ `bin/move_attachments_to_disk.php` wie `bin/create_backup.php` inkl. `RootPrivilegeDrop::enforceForCli()`.
- [x] **Step 4: Run** `--filter MoveAttachmentsToDisk` → PASS; Handlauf `ddev php bin/move_attachments_to_disk.php --dry-run` zeigt die Seed-Zeile aus Task 8 (falls Task 8 noch offen: nach Task 8 nachholen).
- [x] **Step 5: Commit** – „Anhänge: Befehl zum Umzug des Bestands auf die Platte“.

### Task 7: Speicherübersicht

**Files:**
- Create: `src/Services/Storage/AttachmentUsageProvider.php`
- Modify: `src/Services/Storage/DatabaseUsageProvider.php` (`attachments()` nur noch `database`-Zeilen)
- Modify: `src/Dependencies.php` (Provider immer registrieren, unabhängig von `FEATURE_FILES`)
- Test: `tests/Feature/AttachmentUsageProviderFeatureTest.php`, `tests/Feature/DatabaseUsageProviderFeatureTest.php` (anpassen)

**Interfaces:**
- Produces: `AttachmentUsageProvider implements StorageUsageProvider`, `key()='attachments'`, `label()='Anhänge'`, Kinder `attachments.<entity_type>` mit den Labels aus `DatabaseUsageProvider::ATTACHMENT_LABELS` (Konstante dafür öffentlich machen oder in eine gemeinsame Stelle ziehen).

- [x] **Step 1: Failing tests:** `local`-Anhänge an `song` (2 × 100 B) und `task` (1 × 50 B) → Provider liefert 250 B gesamt, Kinder „Lieder“ 200 B/2 und „Aufgaben“ 50 B/1. `DatabaseUsageProvider` zählt dieselben `local`-Zeilen nicht mehr unter „Anhänge“, eine `database`-Zeile weiterhin. Abfragen ohne `file_content`.
- [x] **Step 2: Run** `--filter 'AttachmentUsageProvider|DatabaseUsageProvider'` → FAIL.
- [x] **Step 3: Implementieren**, Registrierung in `StorageUsageService` vor `DatabaseUsageProvider`. `VarDirectoryUsageProvider` schließt `storage_path` schon aus — nichts doppelt.
- [x] **Step 4: Run** `--filter 'UsageProvider|StorageUsage'` → PASS; Sichtprüfung der Seite headless im ddev-Container (Memory: fensterlos).
- [x] **Step 5: Commit** – „Speicherübersicht: Anhänge auf der Platte als eigener Bereich“.

### Task 8: Seed

**Files:**
- Modify: `src/Services/DevSeedService.php` (alle `Attachment::create` mit `file_content`, ~2325, 2353, 4374, 4450, 4627, 4676, 5031, 5395)
- Test: `tests/Unit/Services/DevSeedAttachmentFixturesTest.php` bzw. `tests/Feature/DevSeedBackupCoverageFeatureTest.php` (erweitern)

**Interfaces:**
- Consumes: `AttachmentStore::store()` (Fixture-Inhalt in Temp-Datei schreiben, dann `store()`)

- [x] **Step 1: Failing test:** nach `reset-and-seed` sind alle Seed-Anhänge bis auf genau einen `local` mit vorhandener Datei; genau einer ist `database` mit BLOB.
- [x] **Step 2: Run** gefiltert → FAIL.
- [x] **Step 3: Implementieren:** private Hilfsmethode `createSeedAttachment(array $columns, string $content): Attachment`, die alle Stellen nutzen; für **einen** Lied-Anhang `storage_driver=database` mit `file_content` und Kommentar „bewusst in der Datenbank: Altbestand für den Umzugsbefehl und das Lesen alter Dumps ausprobierbar halten“. Reset leert die Ablage bereits.
- [x] **Step 4: Run** gefiltert → PASS; `ddev exec APP_ENV=development ALLOW_DEV_SEED=1 php bin/dev_seed.php --mode=reset-and-seed` mit `BACKUP_DIR` umgelenkt (Memory: Seed-Reset leert Backup-Pool), danach `ddev php bin/move_attachments_to_disk.php --dry-run` → „würde umziehen: 1“. `/dev-seed-completeness` prüfen.
- [x] **Step 5: Commit** – „Seed: Anhänge auf der Platte, einer bewusst in der Datenbank“.

### Task 9: Betrieb, Doku, Abschluss

**Files:**
- Modify: `dist/README.md` (Abschnitt Umzug, alte Dumps, kein Zurückrollen auf altes Image, `file_data` enthält jetzt Anhänge)
- Modify: `.claude/skills/prod-ops/SKILL.md` (Ablauf Live; Hinweis `crypt-nc:files/` wird nie bereinigt)
- Modify: `src/Services/Files/FileStorage.php` (Kommentar verweist auf die neue Spec)
- Delete: `docs/attachment-storage-backends.md`

- [x] **Step 1: README** – Ablauf auf dem Host: Deploy → `docker exec chorkuma-chormanager-app-1 php bin/create_backup.php --type=manual` → `php bin/move_attachments_to_disk.php --dry-run` → ohne `--dry-run` → `OPTIMIZE TABLE attachments` (über den mysql-Aufruf aus dem Abschnitt Backup) → nächstes Backup prüfen (Dump-Größe, `files_count`). Warnung: Zurückrollen auf ein Image vor der Umstellung liefert neue Anhänge leer aus; nur zusammen mit einem Backup von vor dem Deploy.
- [x] **Step 2: prod-ops-Skill** – dieselben Schritte als Befehlsgerüst; Fakt „Anhänge liegen in `_file_data`“; Hinweis zum rclone-Skript (`files/` auf Nextcloud wächst mit gelöschten Anhängen, Bereinigung eigener Schritt); `BACKUP_MAX_AUTO` kann danach steigen (Georgs Entscheidung).
- [x] **Step 3:** Alten Plan löschen (`git rm docs/attachment-storage-backends.md`), Verweise darauf suchen (`grep -rn attachment-storage-backends`) und umstellen.
- [x] **Step 4: Volle Suite** `ddev composer test`, `ddev composer phpcs`, `ddev composer twigcs` → grün; Schärfeprobe laut Spec (Datei-Löschen im Service, Prüfsummenvergleich im Umzug, Anhänge in `currentEntries()`, Range-Ausschnitt je einmal sabotieren → rot, zurücknehmen → grün) und Ergebnis notieren.
- [x] **Step 5: Commit** – „Anhänge auf der Platte: Betrieb und Doku“; danach `/feature-finish` → `/git-commit` (Squash nach `main`, kein Push).
