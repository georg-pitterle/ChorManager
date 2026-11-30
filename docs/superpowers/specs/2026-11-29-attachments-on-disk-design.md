# Anhänge auf der Platte statt in der Datenbank

Stand: 2026-11-29. Ersetzt `docs/attachment-storage-backends.md` (Plan vom 2026-09-03, WebDAV/Nextcloud).

## Warum

Jeder Anhang liegt heute als `longblob` in `attachments.file_content`. Auf Live sind das rund
310 MB, davon 296 MB Lieder-Anhänge (Noten, Audio). Jeder nächtliche Dump schleppt diese Bytes
komplett mit, dadurch ist ein Dump ~390 MB groß. Die Folgen auf Live (Stand 2026-11-29):

- Auf dem Webserver passen wegen des Platzes nur 2 automatische Backups (`BACKUP_MAX_AUTO`).
- Die Kopie außer Haus auf Nextcloud (14 Tage) hält dieselben ~300 MB fünfzehnmal vor; die Quota
  lief voll, Uploads scheiterten tagelang unbemerkt.
- Jede Bereichsanfrage des Audio-Players lädt die ganze Datei in den PHP-Speicher
  (`AttachmentResponseFactory::inline()`).

Die Dateiablage (`src/Services/Files/`) löst genau das schon: Dateien liegen auf der Platte unter
zufälligen, unveränderlichen Pfaden, und `FileBackupService` legt sie im Backup in einen
gemeinsamen Pool `files/`, in dem jede Datei nur einmal liegt. Die Anhänge sollen denselben Weg
gehen.

**Erfolg:** Ein nächtlicher Dump auf Live ist nur noch ein Bruchteil von heute groß (erwartet
deutlich unter 100 MB), die Anhänge liegen einmal im Pool, Audio wird gestreamt.

## Ziele

- Neue Anhänge landen immer auf der Platte, im Speicher der Dateiablage (`LocalFileStorage`).
- Ein Befehl zieht den Bestand aus der Datenbank auf die Platte, prüfend, stückweise, wiederholbar.
- Anhänge auf der Platte gehören zum Backup über den Pool `files/` und werden beim Restore
  wiederhergestellt.
- Auslieferung streamt und beantwortet Bereichsanfragen mit genau dem Ausschnitt.
- Löschen eines Anhangs auf jedem Weg (einzeln, mehrere, alle einer Entität, Entität gelöscht)
  entfernt auch die Datei.

## Nicht-Ziele

- **Kein Rückweg** in die Datenbank, keine Einstellung in der `.env` (Entscheidung Georg:
  Einbahn). Die Datenbank ist nur noch Lesequelle für Altbestand.
- Kein WebDAV/Nextcloud-Treiber. Die Naht `FileStorage` lässt ihn später zu.
- Keine Änderung an Rechten: `AttachmentAccessRegistry` und `authorize()` im
  `AttachmentController` bleiben, ausgeliefert wird weiter durch die App.
- Kein Umbau der Dateiablage selbst, ihr Kontingent (`FILES_TOTAL_QUOTA_MB`) zählt weiter nur
  `file_versions`.
- Die Spalte `file_content` wird **nicht** entfernt (siehe Altbestand).

## Anti-Ziele (wäre ein Fehlschlag, auch wenn es läuft)

- Ein Anhang ist zu irgendeinem Zeitpunkt nicht abrufbar, auch nicht mitten im Umzug.
- Ein Backup enthält die Datenbankzeile eines Anhangs, aber nicht seine Datei — ein Restore wäre
  dann still unvollständig.
- Eine Datei wird gelöscht, die ein anderer Anhang oder eine Dateiversion noch braucht.
- Ein Dateiname oder Personenname gerät in einen Pfad auf der Platte oder in eine Protokollzeile.

## Ansätze

1. **Einbahn auf die Platte, Datenbank nur noch lesbar (gewählt).** Neue Uploads gehen auf die
   Platte, ein Befehl zieht den Bestand um, BLOB-Zeilen bleiben lesbar. Wenig Code, kein
   Konfigurationszweig, deckt das Ziel vollständig.
2. **Umschaltbar (`ATTACHMENT_DRIVER=database|local`) mit Umzug in beide Richtungen**, wie im
   alten Plan. Mehr Code und Tests für einen Rückweg, für den es keinen Anlass gibt. Verworfen.
3. **WebDAV/Nextcloud als Ablage** (alter Plan). Nimmt die Anhänge aus dem Backup heraus, statt
   sie dedupliziert hineinzunehmen; das Backup-Problem wäre nur verschoben. Verworfen.

## Wie es heute funktioniert (relevant)

- Schreiben: nur noch `EntityAttachmentService::storeUploads()` legt Anhänge an
  (`Attachment::create()`, Zeile ~177). Es liest den Upload komplett in einen String.
  Außerdem legt `DevSeedService` an mehreren Stellen Anhänge direkt mit `file_content` an.
- Lesen des Inhalts: `AttachmentResponseFactory` (Download/Inline, Range per `substr`),
  `NewsletterAttachmentService::attachedFiles()` (Anhang an der Mail),
  `WebdavTreeService` (Zeile ~78, „die einzige Stelle, die `file_content` anfasst“ für den
  WebDAV-Baum).
- Löschen: `EntityAttachmentService::deleteForEntity()`, `deleteManyForEntity()`,
  `deleteAllForEntities()` als Query-Builder-Bulk-Delete (keine Model-Events);
  `FinanceController` (Zeile ~1116) und `TaskController` (Zeile ~825) per `$attachment->delete()`;
  `EntityCleanupService` über `deleteAllForEntities()`.
- Dateiablage: `FileStorage`-Interface, `LocalFileStorage` (Pfad `ab/cd/<32 Hex>`, `put()` kopiert
  unter neuen Zufallspfad, `writeAt()` für Restore, `readStream`, `readRange`, `localPath`,
  `delete` idempotent), `FileStorageRegistry`, `FileResponseFactory` (streamt, Range über
  `readRange`). Basis: `FILES_STORAGE_PATH`, auf Live im Volume `file_data`, unabhängig von
  `FEATURE_FILES` gebunden (`Dependencies.php` ~810).
- Backup: `FileBackupService::currentEntries()` liest nur `file_versions`
  (`storage_driver`, `storage_path`, `size`, `sha256`). `prepare/finalize` schreiben den Pool und
  `<id>.files.json`, `forget()` räumt unreferenzierte Pool-Dateien, `restore()` schreibt fehlende
  Dateien per `writeAt()` zurück. `BackupService::restore()` lässt danach die Migrationen laufen.
- Speicherübersicht: `DatabaseUsageProvider` zeigt „Anhänge“ samt Aufteilung nach Bereich unter
  „Datenbank“; `FileStorageUsageProvider` zeigt die Dateiablage aus `file_versions`.
- Seed-Reset leert bereits alle Pfade in `LocalFileStorage` (`DevSeedService::resetSeedData()`).

## Entwurf

### 1. Schema (Phinx, über `/phinx-migration`)

Neue Migration an `attachments`:

- `storage_driver` `varchar(20) NOT NULL DEFAULT 'database'` — Werte `database` | `local`
  (`LocalFileStorage::NAME`).
- `storage_path` `varchar(80) NULL` — Pfad in `LocalFileStorage`.
- `sha256` `char(64) NULL` — Prüfsumme der Datei; das Backup-Manifest braucht sie.
- `file_content` → `longblob NULL`.
- Index auf `storage_driver`.

`down()` nimmt das zurück und braucht einen **Wächter**: liegt noch eine Zeile mit
`storage_driver <> 'database'` vor, bricht er mit klarer deutscher Meldung ab (Muster
`20260820120000_require_finance_account_on_finances.php`), denn ohne Rückweg-Befehl gingen diese
Anhänge verloren. Eintrag in `DestructiveMigrationGuardTest` nach dessen Muster.

`Attachment`: neue Spalten in `$fillable`; `storage_path` und `sha256` gehören **nicht** in
`METADATA_COLUMNS`-Ausgaben nach außen (`$hidden`). Für die Auslieferung wird die ganze Zeile
geladen: Eine `database`-Zeile braucht ihren BLOB, eine `local`-Zeile hat keinen. (Umgesetzt;
eine eigene Spaltenliste ohne `file_content` hätte den Altbestand leer ausgeliefert.)

### 2. Eine Stelle für den Inhalt

Neuer Dienst, z. B. `App\Services\AttachmentContent` (Name dem Builder überlassen), die einzige
Stelle, die weiß, wo ein Anhang liegt:

- `size(Attachment)`, `readStream(Attachment)`, `sha256(Attachment)` (Gegenprobe im Umzug, ohne
  die Datei in den Speicher zu laden), `read(Attachment)` (nur wo ein String unvermeidlich ist,
  z. B. Mail-Anhang).
- `local` → über `FileStorageRegistry::for('local')`.
- `database` → wie heute aus `file_content` (Altbestand; Optimierung nicht nötig).
- Fehlt die Datei auf der Platte, wirft er eine eigene Ausnahme; die Auslieferung macht daraus 404
  und protokolliert `attachment.content.missing` mit `attachment_id`, ohne Namen.

Umzustellen auf diesen Dienst: `AttachmentResponseFactory` (ganzer Anhang als Stream, ein
Bereich blockweise aus dem Stream in die Antwort; `parseRangeHeader()` bleibt),
`NewsletterAttachmentService`, `WebdavTreeService`.

### 3. Schreiben

`EntityAttachmentService::storeUploads()`:

- Datei nicht mehr in einen String lesen. Upload in eine temporäre Datei bringen (oder deren Pfad
  nutzen), Größe und MIME prüfen wie bisher, `sha256` per `hash_file`, dann
  `LocalFileStorage::put($tempPath)` und die Zeile mit `storage_driver='local'`, `storage_path`,
  `sha256`, `file_content=NULL` anlegen.
- Reihenfolge: erst Datei, dann Zeile. Scheitert das Anlegen der Zeile, wird die eben geschriebene
  Datei wieder gelöscht.
- Temporäre Datei wird in jedem Fall entfernt.

### 4. Löschen

Alle Löschwege laufen über `EntityAttachmentService`:

- `deleteForEntity`, `deleteManyForEntity`, `deleteAllForEntities`: erst `id`, `storage_driver`,
  `storage_path` der betroffenen Zeilen laden, Zeilen löschen, danach die Dateien der
  `local`-Zeilen per `FileStorage::delete()` (idempotent). Große Mengen in Blöcken.
- Reihenfolge Zeile vor Datei: ein Abbruch dazwischen hinterlässt höchstens eine verwaiste Datei,
  nie eine Zeile ohne Datei.
- `FinanceController::deleteAttachment` und `TaskController` (direkte `->delete()`-Aufrufe) gehen
  über den Service. Bestehende Sperren (z. B. Kassabuch-Journal) bleiben, wo sie sind.
- Jeder Anhang hat seinen eigenen Pfad (`put()` vergibt immer einen neuen), Dateiversionen haben
  eigene Pfade — Löschen trifft also nie eine geteilte Datei. Ältere Backups behalten ihre Kopie im
  Pool; das ist gewollt.

Umgesetzt zusätzlich: Dateien gehen erst, wenn ihre Zeilen sicher weg sind. Der Ablageort
wird je Block unter Zeilensperre nachgelesen (kein Wettlauf mit dem Umzug); in einer offenen
Transaktion wird das Löschen über den Transaktionsmanager (in `Dependencies.php` gesetzt) an
den Commit der äußersten Transaktion gehängt und bei Rollback verworfen.

### 5. Backup

`FileBackupService::currentEntries()` nimmt zusätzlich alle `attachments` mit
`storage_driver='local'` auf (`storage_path`, `file_size` als `size`, `sha256`). Manifest-Format,
`prepare/finalize/forget/verify/restore`, Paket-Download und Import bleiben unverändert, weil sie nur
mit Pfaden arbeiten. Doppelte Pfade sind ausgeschlossen (eigene Zufallspfade).

Der Dump selbst enthält für `local`-Zeilen nur noch Metadaten — das ist der Gewinn.

**Löschen während eines Backups** (umgesetzt): Eine Anhang-Zeile, die gelöscht wird, während
ein Backup läuft, kann schon im Dump stehen. Ihre Datei bleibt deshalb liegen und wird in
`<BACKUP_DIR>/.deferred-file-deletes` vorgemerkt (`DeferredFileDeletes`); `finalize()` nimmt
sie in Pool und Manifest und löscht sie erst danach.

**Fehlende Datei beim Backup** (Entscheidung Claude): `copyAll()` überspringt eine fehlende Datei
heute mit einer Warnung (`backup.files.missing`). Das Backup scheitert deswegen weiterhin **nicht**:
Ein einzelner verlorener Anhang darf nicht alle künftigen Backups blockieren. Damit es aber nicht
still bleibt (Anti-Ziel), wird die Meldung auf `error` angehoben und trägt `storage_path` und die
Herkunft (`file_version` | `attachment`) samt ID, nie einen Namen; das Backup-Ergebnis
(`.json`/Rückgabe von `finalize()`) zählt die fehlenden Dateien (`missing`), und die
Backup-Übersicht zeigt diese Zahl, wenn sie größer als 0 ist. Eine Loki-Alert-Regel auf das Event
ist ein Betriebsschritt (Grafana), kein Code.

### 6. Umzug des Bestands

Befehl `src/Commands/MoveAttachmentsToDiskCommand.php` + `bin/move_attachments_to_disk.php`,
Aufbau wie `RotateMailCredentialKeyCommand` / `bin/rotate_mail_key.php` (`CliBootstrap`,
`chunkById`, strukturierte Protokollzeilen, wechselt als root auf `www-data` wie
`bin/create_backup.php`, damit die Dateien der App gehören).

Optionen: `--dry-run`, `--limit=N`, `--batch=50`.

Der Befehl nimmt für seinen ganzen Lauf die bestehende Backup-Sperre (Muster `CreateBackupCommand`
/ `ImportBackupCommand`; Entscheidung Claude). Grund: Ein Restore zwischen `put()` und dem
Umschreiben der Zeile könnte eine Zeile mit derselben `id`, aber anderem Inhalt zurückbringen, die
dann auf eine fremde Datei zeigen würde. Ist die Sperre belegt, bricht der Befehl mit klarer
Meldung ab. Zusätzlich prüft Schritt 3 im `WHERE` neben `storage_driver='database'` auch
`file_size` gegen die gemessene Länge.

Je Zeile mit `storage_driver='database'`:

1. BLOB in eine temporäre Datei schreiben, `sha256` und Länge bilden; Länge gegen `file_size`
   prüfen (Abweichung: Zeile auslassen, als fehlgeschlagen zählen, protokollieren).
2. `put()` in `LocalFileStorage`, die abgelegte Datei zurücklesen und `sha256` vergleichen.
3. In einer Transaktion: `storage_driver='local'`, `storage_path`, `sha256` setzen,
   `file_content=NULL` — nur wenn die Zeile noch `database` ist (`WHERE storage_driver='database'`),
   sonst Datei wieder löschen.
4. Bei jedem Fehler: neue Datei löschen, Zeile unverändert lassen, weiter mit der nächsten.

Wiederholbar: ein zweiter Lauf findet nichts mehr. Abbruch mittendrin ist folgenlos. Ausgabe am
Ende: umgezogen, fehlgeschlagen, verbleibend, plus Hinweis, dass die Tabelle erst nach
`OPTIMIZE TABLE attachments` auf der Platte schrumpft (der Dump schrumpft sofort). Den
`OPTIMIZE` führt der Befehl nicht selbst aus.

Während des Umzugs bleibt jeder Anhang abrufbar: bis zum Umschreiben der Zeile liest der
Inhaltsdienst aus der Datenbank, danach von der Platte.

### 7. Altbestand und alte Dumps

Ein Restore eines Dumps von vor der Umstellung bringt BLOB-Zeilen zurück; die Migration ergänzt die
Spalten mit Default `database`. Diese Anhänge sind sofort wieder lesbar. Wer sie wieder auf der
Platte haben will, lässt den Umzugsbefehl erneut laufen — kein automatischer Lauf beim Restore.

**Kein Zurückrollen auf ein altes Image** (folgt aus „Einbahn“): Ein Image von vor der Umstellung
liest nur `file_content` und würde jeden seither hochgeladenen Anhang leer ausliefern. Das wird
hingenommen; `dist/README.md` und der prod-ops-Skill bekommen einen deutlichen Warnhinweis. Ein
Zurückrollen ginge nur zusammen mit dem Einspielen eines Backups von vor dem Deploy.

### 8. Speicherübersicht

- `DatabaseUsageProvider`: „Anhänge“ zeigt nur noch, was tatsächlich als BLOB in der Datenbank
  liegt (nach dem Umzug fast nichts mehr).
- Anhänge auf der Platte erscheinen in einem eigenen Bereich „Anhänge“ mit derselben Aufteilung
  nach Bereich (Lieder, Kassabuch …), berechnet aus `file_size` der `local`-Zeilen — nicht in der
  „Dateiablage“, deren Zahlen zum Kontingent passen müssen. Genaue Einordnung in die Übersicht
  (eigener Provider oder Kind eines bestehenden Bereichs) entscheidet der Builder nach dem Muster
  der bestehenden Provider.

### 9. Seed

`DevSeedService` legt Anhänge über denselben Weg wie Uploads an (Datei + Zeile mit `local`), nicht
mehr mit `file_content`. Damit zeigt die Entwicklungsumgebung das neue Verhalten. Damit der
Umzugsbefehl und das Lesen von Altbestand in ddev ausprobierbar bleiben, legt der Seed zusätzlich
**einen** Anhang bewusst als `database`-Zeile an (mit Kommentar, warum). Reset räumt die Platte
bereits.

### 10. Betrieb und Doku

- `dist/README.md`: Abschnitt zum Umzug (Befehl, `--dry-run` zuerst, danach
  `OPTIMIZE TABLE attachments`), Hinweis zu alten Dumps (Punkt 7), Hinweis, dass `file_data` jetzt
  auch die Anhänge enthält.
- `.claude/skills/prod-ops/SKILL.md`: Ablauf für Live (Deploy → Sicherung → Befehl mit
  `--dry-run` → Befehl → `OPTIMIZE` → nächstes Backup prüfen); Hinweis, dass im rclone-Skript
  Dateien unter `crypt-nc:files/` nie gelöscht werden (gelöschte Anhänge bleiben dort liegen) —
  Bereinigung ist ein eigener Schritt, nicht Teil dieses Vorhabens.
- `docs/attachment-storage-backends.md` wird gelöscht; diese Spec ersetzt ihn. Den Verweis im
  Kommentar von `FileStorage.php` auf diese Spec umstellen.
- Danach kann Georg auf Live `BACKUP_MAX_AUTO` anheben — seine Entscheidung, nicht Teil des
  Codes.

## Tests (TDD, über `/writing-tests`)

Schwerpunkte, jeder Test zuerst rot:

- Upload legt Datei auf die Platte, Zeile mit `local`, `storage_path`, `sha256`, ohne
  `file_content`; abgelehnter Upload hinterlässt keine Datei.
- Download und Inline aus `local` liefern exakt den Inhalt; Range liefert 206 mit genau dem
  Ausschnitt; `database`-Zeile liefert weiter korrekt; fehlende Datei → 404.
- Jeder Löschweg (einzeln, mehrere, alle einer Entität, Entität gelöscht über
  `EntityCleanupService`, Finance, Task) entfernt auch die Datei.
- Mail-Anhang im Newsletter und WebDAV-Baum lesen aus `local`.
- Backup: `local`-Anhänge stehen im Manifest und im Pool; Restore schreibt eine fehlende
  Anhang-Datei zurück.
- Umzugsbefehl: zieht um und leert `file_content`; `--dry-run` ändert nichts; zweiter Lauf zieht
  nichts mehr um; Längenabweichung lässt die Zeile stehen; Mischbestand.
- Wächter im `down()` der Migration.
- Bestehende Tests, die `file_content` direkt setzen oder lesen (Liste: `grep -rl file_content
  tests`), auf den neuen Weg anpassen, ohne ihre Aussage zu verlieren.
- Schärfeprobe: Datei-Löschen im Service, Prüfsummenvergleich im Umzug, Anhänge in
  `currentEntries()` und Range-Ausschnitt je einmal sabotieren und rot sehen.

## Dem Builder überlassen

- Klassen- und Methodennamen des Inhaltsdienstes, Einordnung in `Dependencies.php`.
- Wie der Upload in eine temporäre Datei kommt (`moveTo` vs. Stream-Metadaten).
- Blockgrößen beim Löschen und im Umzug.
- Genaue Einordnung der Anhänge in die Speicherübersicht (Punkt 8).

## Gesetzte Entscheidungen von Claude (zur Prüfung)

- Gemeinsamer Speicher mit der Dateiablage (`FILES_STORAGE_PATH`), kein eigenes Verzeichnis.
- `file_content` bleibt als nullable Spalte für Altbestand und alte Dumps.
- Kein automatischer Umzug beim Restore und kein automatisches `OPTIMIZE TABLE`.
- Anhänge zählen nicht ins Kontingent der Dateiablage.
- Ein Seed-Anhang bleibt bewusst in der Datenbank.
- Die Bereinigung verwaister Dateien auf Nextcloud ist nicht Teil dieses Vorhabens.
- Fehlende Datei beim Backup: Backup läuft weiter, aber Meldung auf `error`, Zählung im Ergebnis
  und Anzeige in der Backup-Übersicht (Punkt 5).
- Umzugsbefehl nimmt die Backup-Sperre (Punkt 6).
- Zurückrollen auf ein altes Image wird nicht unterstützt, nur dokumentiert (Punkt 7).
