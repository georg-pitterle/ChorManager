# Programmplaner Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ein Feature-Modul „Programme“, mit dem pro Termin der Konzertablauf (Projektlieder, externe Lieder, Rede, Pause, Umbau, Sonstiges) geplant und als Planungs-PDF sowie Programmheft (PDF und Text) ausgegeben wird.

**Architecture:** Zwei neue Tabellen `programs` (eine Zeile je Termin, fester Projektbezug) und `program_items` (geordnete Punkte). Fachlogik in `ProgramService` (Anlegen, Kopieren, Punkte, Reihenfolge, Abgleich) und der reinen Klasse `ProgramTimeline` (Dauern, Beginnzeiten, Summe). `ProgramController` mit Twig-Seiten, SortableJS zum Umsortieren, Exporte über die bestehende `PdfCanvas`-Schicht. Modul hinter `FEATURE_PROGRAMS`, alles hinter dem neuen Recht `can_manage_programs`.

**Tech Stack:** PHP 8 / Slim 4 / Eloquent / Twig / Phinx / MySQL, PHPUnit (+ paratest), SortableJS (lokal, `public/js/vendor/sortable.min.js`), tc-lib-pdf über `App\Services\Pdf\PdfCanvas`.

**Spec:** `docs/superpowers/specs/2026-12-14-concert-program-planner-design.md`

## Arbeitsort

- Eine andere Session arbeitet gerade im Haupt-Checkout (`feature/poll-reminder-e2e`, mit nicht
  committeten Änderungen). **Nicht dort arbeiten.** Umsetzung in einem eigenen Worktree auf dem
  Branch `feature/concert-program-planner`, abgezweigt von `main`
  (`superpowers:using-git-worktrees`).
- Spec und Plan liegen vorerst im Scratchpad. Beim ersten Commit im Worktree beide nach
  `docs/superpowers/specs/2026-12-14-concert-program-planner-design.md` bzw.
  `docs/superpowers/plans/2026-12-16-concert-program-planner.md` kopieren und mitcommitten; ab da
  werden die Checkboxen dort abgehakt (AGENT.md „Pläne“).
- Ein Branch, am Themenende ein Squash nach `main` (`/git-commit`). Kein Push.

## Global Constraints

- Bezeichner englisch, UI-Texte, Kommentare, Testbeschreibungen, Commit-Nachrichten deutsch mit echten Umlauten (`instructions/naming.md`).
- Schema nur über Phinx-Migrationen (`/phinx-migration`); Typspalten als ENUM wie `require_known_song_resource_type`.
- PSR-12, Zeilenlänge 130: `ddev composer phpcs`; Twig: `ddev composer twigcs`.
- Logging über `LoggerInterface`, JSON, stabiler `event`-Key: `program.created`, `program.copied`, `program.deleted`, `program.project_changed`.
- Keine externen Assets; SortableJS aus `public/js/vendor/sortable.min.js`.
- CSRF bei allen POSTs wie im übrigen Projekt.
- Modul-Standard aus: `FEATURE_PROGRAMS=false` in `.env.example`, `dist/.env.example`, `dist/docker-compose.prod.yml`; in `.env` (Dev) `true`.
- Recht: Schlüssel `can_manage_programs`, Label **„Konzertprogramme verwalten“**, Gruppe „Kommunikation & Planung“, `module => 'programs'`.
- Typen und Anzeige: `song` Lied, `external_song` Lied (extern), `speech` Rede/Moderation, `break` Pause, `changeover` Umbau, `other` Sonstiges.
- Häkchen „im Programmheft“ Voreinstellung: an bei `song`, `external_song`, `speech`, `break`; aus bei `changeover`, `other`.
- Fehlende Dauer heißt in der Oberfläche „nicht angegeben“.
- Kein Hilfethema (nur auf Anforderung). Tests gefiltert laufen lassen, volle Suite einmal am Schluss.

## Review Focus

1. **Umsortieren mit fremden, fehlenden oder doppelten IDs** (manipulierter POST, veraltete Seite in zweitem Tab) – Erwartung: 422, Reihenfolge unverändert. Test in Task 4 und 5.
2. **Dauer-Eingaben wie `3:75`, `-1`, `abc`, `3,5`, leer** – Erwartung: `3:75`/`-1`/`abc` abgewiesen mit Meldung, leer = nicht angegeben, `3` = 3 Minuten. Test in Task 2.
3. **Lied wird nach dem Einplanen aus dem Projekt genommen oder gelöscht** – Erwartung: Punkt bleibt, Zeile markiert, Titel bleibt lesbar; ein *neuer* Liedpunkt mit projektfremdem Lied wird abgewiesen. Test in Task 4.
4. **Kopie aus einem Programm eines anderen Projekts** – Erwartung: alle Punkte inkl. externer Lieder kopiert, projektfremde Lieder im Abgleich markiert, Quelle unverändert. Test in Task 4.
5. **Ganztägiger Termin bzw. Punkt ohne Dauer mitten im Ablauf** – Erwartung: keine Beginn-Spalte bei ganztägig; nach dem ersten Punkt ohne Dauer nur „—“; Summe nennt Anzahl ohne Dauer. Test in Task 4 (`ProgramTimelineTest`).

---

## Dateien

| Datei | Verantwortung |
|---|---|
| `db/migrations/20261216100000_add_can_manage_programs_to_roles.php` | Rechtespalte |
| `db/migrations/20261216101000_add_duration_seconds_to_songs.php` | Dauer am Lied |
| `db/migrations/20261216102000_create_programs_tables.php` | `programs`, `program_items` |
| `src/Models/Program.php`, `src/Models/ProgramItem.php` | Eloquent-Modelle, Typkonstanten |
| `src/Util/DurationFormat.php` | `m:ss` parsen/formatieren, Summe „1:32 h“ |
| `src/Services/Programs/ProgramService.php` | Anlegen, Kopieren, Punkte, Reihenfolge, Abgleich, Projektwechsel |
| `src/Services/Programs/ProgramTimeline.php` | Beginnzeiten, Summe, Zahl ohne Dauer (rein, ohne DB) |
| `src/Services/Programs/ProgramValidationException.php` | Validierungsfehler mit deutscher Meldung |
| `src/Services/Programs/ProgramBookletFormatter.php` | Programmheft als Zeilen/Klartext (rein) |
| `src/Services/Programs/ProgramPdfService.php` | Planungs- und Programmheft-PDF über `PdfCanvas` |
| `src/Controllers/ProgramController.php` | HTTP |
| `templates/programs/index.twig`, `create.twig`, `show.twig`, `_item_form.twig` | Seiten |
| `public/js/program-planner.js` | SortableJS, Hoch/Runter, Reihenfolge senden, Text kopieren |
| Geändert: `Settings.php`, `Routes.php`, `Dependencies.php`, `RoleMiddleware.php`, `RolePermissionCatalog.php`, `Role.php`, `RoleController.php`, `AuthController.php`, `NavigationBuilder.php`, `DevSeedService.php`, `EventController.php`, `SongLibraryController.php`, `Song.php`, `templates/roles/index.twig`, `templates/roles/_overview.twig`, `public/js/roles.js`, `templates/events/detail.twig`, `templates/songs/create.twig`, `templates/songs/detail.twig`, `.env.example`, `dist/.env.example`, `dist/docker-compose.prod.yml`, `README.md`, `.env` | |

---

### Task 1: Modulschalter und Recht `can_manage_programs`

**Files:**
- Create: `db/migrations/20261216100000_add_can_manage_programs_to_roles.php` (Muster `20261103120000_add_can_manage_polls_to_roles.php`, Spalte `TINYINT(1) NOT NULL DEFAULT 0 AFTER can_manage_polls`)
- Modify: alle Stellen, an denen `can_manage_polls` bzw. `FEATURE_POLLS` steht (Liste: `grep -rn "can_manage_polls\|FEATURE_POLLS" --exclude-dir=vendor --exclude-dir=node_modules`), außer Poll-spezifischen Klassen, Hilfe und E2E-Daten der Umfragen
- Test: `tests/Feature/ProgramFeatureFlagTest.php`, `tests/Feature/RoleManageProgramsFeatureTest.php`, Eintrag in `tests/Unit/Services/RolePermissionCatalogTest.php` und `tests/Unit/Services/SessionAuthServicePermissionMappingTest.php`

**Interfaces:**
- Produces: `settings['modules']['programs']` (bool); Session-Schlüssel `can_manage_programs`; RoleMiddleware-Gate `requiresProgramManagement` (Meldung „Zugriff verweigert: Sie haben keine Berechtigung, Konzertprogramme zu verwalten.“); Seed-Rollen mit `can_manage_programs` wie `can_manage_polls` (1 bei den Rollen, die dort 1 haben).

- [x] **Step 1: Failing tests schreiben** – `ProgramFeatureFlagTest` spiegelt `PollFeatureFlagTest` für `FEATURE_PROGRAMS`/`'programs'` (Settings-Regex, `.env.example`, `dist/.env.example`, `FEATURE_PROGRAMS: ${FEATURE_PROGRAMS:-false}` in `dist/docker-compose.prod.yml`, README-Zeile `` `FEATURE_PROGRAMS=true` ``, `RolePermissionCatalog::moduleGates()['can_manage_programs'] === 'programs'`). `RoleManageProgramsFeatureTest` spiegelt `RoleManagePollsFeatureTest` (buildPermissionFlags 1/0, Erhalt bei abgeschaltetem Modul, `id="can_manage_programs"`/`id="edit_can_manage_programs"` im Template, `edit_can_manage_programs` in `roles.js`, Gate `requiresProgramManagement`, `'can_manage_programs' => 1` im Erst-Admin des `AuthController`).
- [x] **Step 2: Laufen lassen, Fehlschlag sehen** – `ddev exec php vendor/bin/phpunit --filter 'ProgramFeatureFlag|RoleManagePrograms|RolePermissionCatalog|SessionAuthServicePermissionMapping'` → FAIL.
- [x] **Step 3: Migration anlegen und ausführen** (`/phinx-migration`), dann die Stellen ergänzen. README-Tabelle: `| Konzertprogramme | \`FEATURE_PROGRAMS=true\` | Konzertablauf pro Termin planen, Programmheft und Planungs-PDF. |`
- [x] **Step 4: Tests grün** – derselbe Befehl → PASS.
- [x] **Step 5: Commit** – `feat(programs): Modulschalter und Recht „Konzertprogramme verwalten“` (inkl. Spec und Plan in `docs/superpowers/`).

### Task 2: Dauer am Lied

**Files:**
- Create: `db/migrations/20261216101000_add_duration_seconds_to_songs.php` (`duration_seconds INT UNSIGNED NULL AFTER publisher`), `src/Util/DurationFormat.php`
- Modify: `src/Models/Song.php` (fillable, cast int), `src/Controllers/SongLibraryController.php` (createSong ~154, updateSong ~202), `templates/songs/create.twig`, `templates/songs/detail.twig` (Feld „Dauer“, Platzhalter `m:ss`, Hilfetext „z. B. 3:30 oder 4“), `src/Services/DevSeedService.php::seedSongs` (Dauer an etwa zwei Dritteln, Rest `null`)
- Test: `tests/Unit/Util/DurationFormatTest.php`, Ergänzung im bestehenden Song-Library-Feature-Test (Datei per `grep -l "createSong" tests/Feature`)

**Interfaces:**
- Produces:
  - `DurationFormat::parse(string $input): ?int` – Sekunden; `''` → `null`; wirft `InvalidArgumentException` mit Meldung „Dauer bitte als Minuten:Sekunden angeben, z. B. 3:30.“
  - `DurationFormat::format(?int $seconds): string` – `210` → `'3:30'`, `null` → `'nicht angegeben'`, `3720` → `'62:00'`
  - `DurationFormat::total(int $seconds): string` – `5520` → `'1:32 h'`, `1800` → `'30 min'`
  - `DurationFormat::MAX_SECONDS = 35999` (unter 10 h)

- [x] **Step 1: Failing tests** – `DurationFormatTest`: `parse('3:30') === 210`, `parse('4') === 240`, `parse(' 0:45 ') === 45`, `parse('') === null`; wirft bei `'3:75'`, `'-1'`, `'abc'`, `'3,5'`, `'600:00'`; `format`/`total` mit obigen Werten. Feature: Lied mit `duration` `'3:30'` speichern → `songs.duration_seconds = 210`; mit `'3:75'` → Fehlermeldung, Lied unverändert; leer → `null`.
- [x] **Step 2: Fehlschlag sehen** – `ddev exec php vendor/bin/phpunit --filter 'DurationFormat|<SongLibraryTestKlasse>'` → FAIL.
- [x] **Step 3: Migration, `DurationFormat`, Controller, Templates, Seed.** Ganze Minuten `\d{1,3}`, sonst `\d{1,3}:[0-5]\d`.
- [x] **Step 4: Tests grün.**
- [x] **Step 5: Commit** – `feat(repertoire): Dauer am Lied`.

### Task 3: Schema und Modelle

**Files:**
- Create: `db/migrations/20261216102000_create_programs_tables.php`, `src/Models/Program.php`, `src/Models/ProgramItem.php`
- Test: `tests/Feature/ProgramSchemaFeatureTest.php`

Schema exakt wie Spec, Abschnitt „Datenmodell“:
- `programs`: `id`, `event_id` INT NOT NULL UNIQUE FK `events` ON DELETE CASCADE, `project_id` INT NULL FK `projects` ON DELETE SET NULL, `created_by_user_id` INT NULL FK `users` ON DELETE SET NULL, `created_at`, `updated_at`.
- `program_items`: `id`, `program_id` NOT NULL FK CASCADE, `position` INT UNSIGNED NOT NULL, `type` ENUM('song','external_song','speech','break','changeover','other') NOT NULL, `song_id` NULL FK `songs` ON DELETE SET NULL, `title` VARCHAR(255) NULL, `composer` VARCHAR(255) NULL, `arranger` VARCHAR(255) NULL, `performers` VARCHAR(255) NULL, `duration_seconds` INT UNSIGNED NULL, `notes` TEXT NULL, `show_in_booklet` TINYINT(1) NOT NULL DEFAULT 1, Index `(program_id, position)`.

**Interfaces:**
- Produces:
  - `Program`: `event()`, `project()`, `items()` (hasMany, `orderBy('position')`).
  - `ProgramItem`: Konstanten `TYPE_SONG`, `TYPE_EXTERNAL_SONG`, `TYPE_SPEECH`, `TYPE_BREAK`, `TYPE_CHANGEOVER`, `TYPE_OTHER`; `TYPES` (Liste); `TYPE_LABELS` (Typ → deutsche Anzeige aus Global Constraints); `static defaultShowInBooklet(string $type): bool`; `song()`; `displayTitle(): string` (aktueller Liedtitel, sonst `title`); `displayComposer(): ?string`, `displayArranger(): ?string` (bei `song` aus `songs`, sonst eigene Spalten); `effectiveDurationSeconds(): ?int` (bei `song` die des Lieds, sonst eigene).

- [x] **Step 1: Failing tests** – `ProgramSchemaFeatureTest`: Termin löschen löscht Programm und Punkte; Lied löschen setzt `song_id` auf `null`, Punkt bleibt; Projekt löschen setzt `programs.project_id` auf `null`, Programm bleibt; zweites Programm am selben Termin → `QueryException`; `defaultShowInBooklet` je Typ wie Global Constraints; `displayTitle()` liefert nach Liedlöschung den gespeicherten Titel, sonst den aktuellen Liedtitel.
- [x] **Step 2: Fehlschlag sehen** – `--filter ProgramSchema` → FAIL.
- [x] **Step 3: Migration ausführen, Modelle anlegen.**
- [x] **Step 4: Tests grün.**
- [x] **Step 5: Commit** – `feat(programs): Tabellen für Programme und Programmpunkte`.

### Task 4: Fachlogik – ProgramService und ProgramTimeline

**Files:**
- Create: `src/Services/Programs/ProgramService.php`, `src/Services/Programs/ProgramTimeline.php`, `src/Services/Programs/ProgramValidationException.php`
- Test: `tests/Unit/Services/Programs/ProgramTimelineTest.php`, `tests/Feature/ProgramServiceFeatureTest.php` (mit Trait `tests/Feature/ProgramFixtures.php`: `makeProgramProject()`, `makeProgramEvent(?Project, bool $allDay = false)`, `makeProgramSong(string $title, ?int $duration, ?Project $assignTo)`, `programSession(User, bool $canManage)`)

**Interfaces:**
- Consumes: Modelle aus Task 3, `DurationFormat` aus Task 2, `Event::scopeForProject`/`audienceFilters.conditions` (Kategorie `AudienceFilterCondition::CATEGORY_PROJECT`).
- Produces (`ProgramService`, Konstruktor `(LoggerInterface $logger)`):
  - `START_EMPTY = 'empty'`, `START_ALL_SONGS = 'all_songs'`, `START_COPY = 'copy'`
  - `suggestedProjectId(Event $event): ?int` – genau ein Projekt in der Zielgruppe → dessen ID, sonst `null`
  - `create(Event $event, int $projectId, string $start, ?int $copyFromProgramId, int $userId): Program` – wirft `ProgramValidationException` bei vorhandenem Programm, unbekanntem Projekt/Start/Quelle. `all_songs`: Projektlieder alphabetisch nach Titel. `copy`: alle Punkte mit allen Feldern, Quelle unverändert. Loggt `program.created` bzw. `program.copied` (`program_id`, `event_id`, `source_program_id`).
  - `addItem(Program $program, array $input): ProgramItem` – Eingabe-Schlüssel `type`, `song_id`, `title`, `composer`, `arranger`, `performers`, `duration` (Text für `DurationFormat::parse`), `notes`, `show_in_booklet` (fehlt → `defaultShowInBooklet`). Regeln: `song` braucht ein Lied des Programmprojekts (Programm ohne Projekt → abgewiesen) und speichert den Liedtitel in `title`, keine eigene Dauer; alle anderen Typen brauchen `title`; `composer`/`arranger` nur bei `external_song`. Neuer Punkt ans Ende.
  - `updateItem(ProgramItem $item, array $input): ProgramItem` – gleiche Regeln; `show_in_booklet` wird übernommen, wie gesendet (Typwechsel ändert es nicht).
  - `deleteItem(ProgramItem $item): void` – danach lückenlos neu nummeriert.
  - `reorder(Program $program, list<int> $itemIds): void` – Menge muss exakt den Punkten entsprechen, sonst `ProgramValidationException`, keine Änderung.
  - `missingProjectSongs(Program $program): Collection<Song>` – Projektlieder ohne einen einzigen `song`-Punkt, alphabetisch; leer ohne Projekt.
  - `flaggedItemIds(Program $program): array<int, string>` – Item-ID → `'Lied gelöscht'` oder `'nicht mehr im Projekt'`; externe Lieder nie.
  - `appendSongs(Program $program, list<int> $songIds): void` – nur fehlende Projektlieder.
  - `changeProject(Program $program, int $projectId): void` – loggt `program.project_changed`.
  - `delete(Program $program): void` – loggt `program.deleted`.
- Produces (`ProgramTimeline`, rein): `ProgramTimeline::build(list<array{duration: ?int}> $items, ?DateTimeInterface $start, bool $allDay): ProgramTimeline` mit `startTimes(): list<?string>` (`'19:30'` oder `null` = „—“; bei `$allDay` oder `$start === null` alle `null`), `totalSeconds(): int`, `itemsWithoutDuration(): int`, `showsStartTimes(): bool`.

- [x] **Step 1: Failing tests Timeline** – Start 19:30, Dauern `[210, 120, null, 1200]` → Beginn `['19:30','19:34','19:36',null]`, Summe `1530`, ohne Dauer `1`; ganztägig → `showsStartTimes() === false`; leere Liste → Summe 0.
- [x] **Step 2: Failing tests Service** – je ein Test für: Vorauswahl (0/1/2 Projekte → null/ID/null); `all_songs` alphabetisch; zweites Programm am Termin abgewiesen; Kopie aus anderem Projekt übernimmt alle Felder inkl. `external_song`, `performers`, `show_in_booklet` und markiert projektfremde Lieder; `song`-Punkt mit projektfremdem Lied abgewiesen; `external_song` ohne Titel abgewiesen; unbekannter Typ abgewiesen; Voreinstellung Häkchen je Typ; Typwechsel lässt Häkchen; `reorder` mit fremder, fehlender und doppelter ID → Exception, Positionen unverändert; `deleteItem` nummeriert neu; Abgleich ignoriert externe Lieder, zählt ein mehrfach eingeplantes Lied als vorhanden; Lied nach Einplanen aus Projekt genommen → `'nicht mehr im Projekt'`, gelöscht → `'Lied gelöscht'`; Programm ohne Projekt: `missingProjectSongs` leer, `addItem(song)` abgewiesen, `changeProject` setzt es; Log-Events vorhanden.
- [x] **Step 3: Fehlschlag sehen** – `--filter 'ProgramTimeline|ProgramService'` → FAIL.
- [x] **Step 4: Implementieren.** Schreibvorgänge mit mehreren Zeilen (Kopie, Reorder, Delete+Renummerierung) in einer Transaktion.
- [x] **Step 5: Tests grün.**
- [x] **Step 6: Commit** – `feat(programs): Programme anlegen, kopieren, ordnen und abgleichen`.

### Task 5: Controller, Routen, Seiten, Einstiege

**Files:**
- Create: `src/Controllers/ProgramController.php`, `templates/programs/{index,create,show,_item_form}.twig`, `public/js/program-planner.js`
- Modify: `src/Routes.php` (Block wie Umfragen, nur bei `$settings['modules']['programs']`, ganze Gruppe hinter `requiresProgramManagement`), `src/Dependencies.php` (Fabrik mit Logger), `src/Navigation/NavigationBuilder.php` (Eintrag „Programme“, `url /programs`, Icon `bi-list-ol`, `prefixes ['/programs']`, sichtbar bei `$c->module('programs') && $c->can('can_manage_programs')`, direkt nach „Repertoire“), `src/Controllers/EventController.php::show` (`'program_id' => Program::where('event_id', $event->id)->value('id')`), `templates/events/detail.twig` (Knopf „Programm“ in der Kopfleiste vor „Termin bearbeiten“, nur bei `settings.modules.programs and session.can_manage_programs`; Ziel `/programs/{program_id}` oder `/programs/create?event_id={id}`)
- Test: `tests/Feature/ProgramControllerFeatureTest.php`, Navigationstest-Ergänzung (bestehender Test per `grep -l "song_library" tests`)

Routen:

| Methode | Pfad | Aktion |
|---|---|---|
| GET | `/programs` | `index` – Tabelle Termin (Datum, Titel), Projekt, Punkte, Gesamtdauer; Standard kommende, `?past=1` vergangene |
| GET | `/programs/create?event_id=` | `createForm` – Projekt vorausgewählt, Start-Auswahl, Kopie-Quellen (alle Programme, neueste zuerst) |
| POST | `/programs` | `create` → Redirect `/programs/{id}` |
| GET | `/programs/{id}` | `show` – Planungsansicht wie Spec-Skizze, Abgleich-Hinweis, Markierungen, Hinweis „Projekt gelöscht – bitte neu wählen“ mit Auswahl |
| POST | `/programs/{id}/items` | `addItem` |
| POST | `/programs/{id}/items/{itemId}` | `updateItem` |
| POST | `/programs/{id}/items/{itemId}/delete` | `deleteItem` |
| POST | `/programs/{id}/reorder` | `reorder` – Formfeld `item_ids[]`; Antwort 204, bei Fehler 422 |
| POST | `/programs/{id}/songs` | `appendSongs` – `song_ids[]` (einzeln oder „alle ans Ende“) |
| POST | `/programs/{id}/project` | `changeProject` |
| POST | `/programs/{id}/delete` | `delete` → Redirect `/programs` |

Fremde oder fehlende IDs (Programm, Item eines anderen Programms) → 404 mit gleicher Antwort. Validierungsfehler → Flash mit der Meldung der `ProgramValidationException`, Redirect zurück. Zurück-Knopf grau zur Übersicht (keine Brotkrumen). Hinzufügen/Bearbeiten: dem Builder überlassen (Modal oder Seite).

`program-planner.js`: SortableJS am `tbody[data-program-items]` mit Griff `.program-item-handle`; Hoch/Runter-Knöpfe verschieben die Zeile; nach jeder Änderung POST an `data-reorder-url` mit CSRF-Token; bei Fehler Seite neu laden mit Meldung. Knopf „Als Text kopieren“ kopiert den Inhalt von `#program-booklet-text` (verstecktes `<textarea>`, gefüllt aus `ProgramBookletFormatter`, Task 6) in die Zwischenablage.

- [x] **Step 1: Failing tests** – ohne Recht → 403 auf jede Route (Gate); Modul aus → Routen nicht registriert (wie `PollFeatureFlagTest`); `createForm` wählt bei genau einem Projekt vor; `create` → Redirect; `show` rendert Typ-Labels, „nicht angegeben“, Beginnzeiten, „Gesamt: … · 1 Punkt ohne Dauer“, Abgleich-Text „2 Projektlieder fehlen im Programm“, Markierung „Lied gelöscht“, Ausführende als „· Chor XY“; Item eines anderen Programms bei `updateItem`/`deleteItem` → 404, unverändert; `reorder` mit fremder ID → 422; Terminseite zeigt den Knopf nur mit Recht und Modul und verlinkt auf `create` bzw. das Programm; Navigationseintrag nur mit Recht und Modul.
- [x] **Step 2: Fehlschlag sehen** – `--filter 'ProgramController|Navigation'` → FAIL.
- [x] **Step 3: Implementieren.**
- [ ] **Step 4: Tests grün; `ddev composer twigcs`; Sichtprüfung headless im ddev-Container (Planungsansicht, Ziehen, Hoch/Runter).**
  Tests und twigcs grün. Sichtprüfung headless (1280 und 390 Pixel, Seed-Programm) samt Impeccable-Prüfung erledigt; Hoch/Runter belegt der Controller-Test und das E2E-Szenario (nicht gelaufen), das Ziehen selbst ist nicht automatisch geprüft.
- [x] **Step 5: Commit** – `feat(programs): Planungsansicht mit Umsortieren und Abgleich`.

### Task 6: Exporte

**Files:**
- Create: `src/Services/Programs/ProgramBookletFormatter.php`, `src/Services/Programs/ProgramPdfService.php`
- Modify: `ProgramController` (Aktionen `planningPdf`, `bookletPdf`; Routen `GET /programs/{id}/planning.pdf`, `GET /programs/{id}/booklet.pdf`), `templates/programs/show.twig` (drei Knöpfe: „Planung als PDF“, „Programmheft als PDF“, „Als Text kopieren“), `src/Dependencies.php` (`ProgramPdfService` autowire wie `FinanceReportPdfService`)
- Test: `tests/Unit/Services/Programs/ProgramBookletFormatterTest.php`, `tests/Feature/Pdf/ProgramPdfServiceTest.php` (Fake-Canvas wie `FinanceReportPdfServiceTest`)

**Interfaces:**
- Consumes: `Program`/`ProgramItem` (Task 3), `ProgramTimeline` (Task 4), `PdfCanvas`.
- Produces:
  - `ProgramBookletFormatter::entries(Program $program): list<array{title: string, credits: ?string, performers: ?string}>` – nur `show_in_booklet`, in Reihenfolge; `credits` bei `song`/`external_song`: `"Komponist"`, `"arr. Arrangeur"` oder `"Komponist, arr. Arrangeur"`, sonst `null`.
  - `ProgramBookletFormatter::text(Program $program): string` – je Eintrag `Titel – credits`, darunter eingerückt `performers`, falls gesetzt; Einträge durch Leerzeile getrennt.
  - `ProgramPdfService::planning(Program $program): string` und `::booklet(Program $program): string` – PDF-Bytes; `::filename(Program $program, string $kind): string` → `programm-<Y-m-d>-<slug-termintitel>-planung.pdf` bzw. `-programmheft.pdf` (ASCII-Slug, `naming:ascii`).
  - Antworten mit `Content-Type: application/pdf`, `Content-Disposition: attachment; filename="…"`.

- [x] **Step 1: Failing tests** – Formatter: Umbau ohne Häkchen fehlt; Rede mit Häkchen nur Titel; externes Lied mit Komponist und Arrangeur → `"Komponist, arr. Arrangeur"`; Ausführende erscheint; keine Dauern, Notizen, Uhrzeiten im Text. PDF: Fake-Canvas sammelt Texte – Planung enthält Notiz und „nicht angegeben“ und Gesamtdauer; Programmheft enthält keine Notiz, keine Dauer, keinen Punkt ohne Häkchen; Seitenumbruch bei 60 Punkten (`pageCount() > 1`). Controller: PDF-Routen ohne Recht 403, mit Recht 200 und Content-Type.
- [x] **Step 2: Fehlschlag sehen** – `--filter 'ProgramBooklet|ProgramPdf|ProgramController'` → FAIL.
- [x] **Step 3: Implementieren** – Layout im Stil des Finanzberichts (Kopf mit App-Name/Logo, Fußzeile mit Seitenzahl); Rest dem Builder überlassen.
- [x] **Step 4: Tests grün; ein PDF headless erzeugen und ansehen.**
- [x] **Step 5: Commit** – `feat(programs): Programmheft und Planungs-PDF`.

### Task 7: Seed-Daten

**Files:**
- Modify: `src/Services/DevSeedService.php` – neue Methode `seedPrograms(array $projectEvents): void`, Aufruf nach `seedEventAudience(...)`; Zähler `programs`/`program_items` im Report wie `poll_votes`
- Test: `tests/Feature/ProgramSeedFeatureTest.php` (Quelltextprüfung wie `PollSeedFeatureTest`)

Inhalt (`/dev-seed-completeness`): am „Auftritt Abendkonzert“ des neuesten Projekts ein Programm mit Projektliedern (eines davon ohne Dauer), zwei `external_song` mit `performers` „Gastchor Vokalwerk“ (Komponist/Arrangeur gesetzt), einem Lied mit `performers` „beide Chöre“, Rede „Begrüßung“, Pause 20:00, Umbau ohne Häkchen mit Notiz zur Technik, mindestens ein Projektlied bewusst nicht eingeplant. Am „Auftritt Matinee“ desselben Projekts kein Programm (Kopierziel).

- [x] **Step 1: Failing test** – Seed-Quelle enthält `seedPrograms`, beide `performers`-Werte, Typ `changeover` mit `'show_in_booklet' => false`; Rollendefinitionen haben `can_manage_programs`.
- [x] **Step 2: Fehlschlag sehen.**
- [x] **Step 3: Implementieren; Seed-Lauf in Dev** (`BACKUP_DIR` umlenken, siehe Memory „Seed-Reset leert Backup-Pool“) und Programm im Browser headless ansehen.
- [x] **Step 4: Test grün.**
- [x] **Step 5: Commit** – `feat(programs): Seed-Daten mit Gastchor-Konzert`.

### Task 8: Abschluss

- [x] **Step 1:** `ddev composer phpcs` und `ddev composer twigcs` → ohne Befund (bei Bedarf `phpcbf`).
- [ ] **Step 2:** Volle Suite einmal: `ddev composer test:parallel` → grün; Ergebnis berichten.
  7188 Tests, 1 rot: `EventAllDayRegistrationWindowFeatureTest` ist tageszeitabhängig (rot zwischen 23 und 24 Uhr), unabhängig vom Programmplaner; eigene Aufgabe vorgeschlagen.
- [x] **Step 3:** `/feature-finish` (E2E-Szenario anlegen, aber nur auf Nachfrage laufen lassen; keine Hilfe anlegen).
- [x] **Step 4:** Übergabe an `/git-commit` (Squash, Rebase auf `main`, Fast-Forward). Kein Push.
  Zusammengefasst im Worktree; das Vorspulen von `main` macht Georg im Haupt-Checkout.
