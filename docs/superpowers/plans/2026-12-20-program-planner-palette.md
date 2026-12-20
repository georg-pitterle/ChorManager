# Programmplaner mit Palette – Umsetzungsplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Der Programmplaner bekommt eine Palette (Arten und offene Projektlieder), aus der Punkte an jede Stelle des Ablaufs eingefügt und dort in der Zeile mit automatischem Speichern bearbeitet werden; Pausen teilen den Ablauf in Teile, die Kopfzeile vergleicht das Ende mit dem Terminende.

**Architecture:** Server rendert jede Zeile aus einer Partial `programs/_item_row.twig`; dieselben POST-Routen wie heute antworten mit JSON (gerenderte Zeile, offene Projektlieder, Prüffehler mit Feld), wenn der Browser `Accept: application/json` schickt, sonst wie bisher mit Weiterleitung. Zeiten, Teilsummen und Ende rechnen `ProgramTimeline` (PHP) und `program-planner.js` gleich; ein gemeinsamer Fallkatalog prüft beide.

**Tech Stack:** PHP 8.5, Slim 4, Eloquent, Twig, Bootstrap 5, SortableJS (vorhanden), Vanilla-JS ohne Build, node:test, PHPUnit, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-20-program-planner-palette-design.md`

## Global Constraints

- Bezeichner englisch, Inhalte/Kommentare/Testbeschreibungen deutsch mit echten Umlauten (`instructions/naming.md`).
- Kein Inline-JS, kein Inline-CSS in Templates; Ausnahme CSS-Custom-Property mit dynamischem Wert (`instructions/template-hygiene.md`).
- Keine Laufzeit-Ressourcen von CDNs; SortableJS aus `/vendor/sortablejs/`.
- Controller schreibt nie selbst und liest keine Listen selbst (`instructions/data-access.md`, Wächter `tests/Unit/Controllers/ControllerDataAccessTest.php`).
- Gestaltung nur über Tokens aus `DESIGN.md`/`style.css` (`var(--font-size-…)`, `var(--app-radius)`, keine Verläufe, keine Schatten auf Flächen; Wächter `tests/Feature/UiSurfaceFeatureTest.php`).
- Alle Schreib-Endpunkte bleiben hinter `RoleMiddleware(gates: ['requiresProgramManagement'])` und dem CSRF-Header `X-CSRF-Token`.
- Klickziele am Handy ≥ 44 px; alles per Tastatur bedienbar; Statusmeldungen über `role="status"`.
- Die Liedlänge geht nur mit `can_manage_song_library` ins Repertoire (bestehende Regel `songDurationInput`).
- Twig: doppelte Anführungszeichen, `ddev composer twigcs` grün; PHP: `ddev composer phpcs` grün.
- Prüfläufe gefiltert während der Arbeit, volle Suite (`ddev composer test:parallel`) einmal am Ende; E2E nur das Szenario `program-planner`.

## Review Focus

1. Zwei schnelle Feldänderungen hintereinander (Tippen, Tab, Tippen, Tab) – die zweite Speicherung darf die erste nicht überholen; der Stand auf dem Server entspricht dem letzten Tastendruck. → Test in Task 5 (Speicherwarteschlange je Zeile, `createSaveQueue`).
2. Rückgängig für ein Projektlied, das inzwischen nicht mehr im Projekt steht – Meldung statt stillem Verlust, Zeile bleibt weg. → Test in Task 4 (`testRestoringASongThatLeftTheProjectExplainsWhy`).
3. Einfügen an Position 1 und hinter dem letzten Punkt sowie in ein leeres Programm – Positionen ohne Lücken und Dubletten. → Tests in Task 1.
4. Mehrere Pausen, Pause als erster oder letzter Punkt, zwei Pausen direkt hintereinander – keine leeren „0 min“-Teile. → Fälle im gemeinsamen Katalog, Task 2.
5. Programm ohne Terminende oder ganztägig – kein Vergleich mit dem Terminende, keine Fehlermeldung. → Fälle im gemeinsamen Katalog, Task 2.

---

### Task 1: Titel optional für Pause, Umbau und Rede; Einfügen an Position; Feld an der Prüfausnahme

**Files:**
- Modify: `src/Services/Programs/ProgramService.php` (`addItem`, `itemAttributes`)
- Modify: `src/Services/Programs/ProgramValidationException.php`
- Modify: `src/Models/ProgramItem.php` (`displayTitle`, neue Konstante)
- Modify: `src/Services/DevSeedService.php` (Seed-Programm: eine Rede ohne Titel)
- Test: `tests/Feature/ProgramServiceFeatureTest.php`, `tests/Feature/ProgramBookletFormatterFeatureTest.php`

**Interfaces:**
- Produces:
  - `ProgramItem::TITLE_OPTIONAL = [TYPE_BREAK, TYPE_CHANGEOVER, TYPE_SPEECH]`
  - `ProgramItem::displayTitle(): string` – ohne Titel (null/leer) die Art (`typeLabel()`).
  - `ProgramService::addItem(Program $program, array $input, bool $mayEditSongDuration = false, ?int $position = null): ProgramItem` – `$position` 1-basiert; null oder größer als Anzahl+1 hängt ans Ende; kleiner 1 wird 1; nachfolgende Punkte rücken um eins.
  - `ProgramValidationException::__construct(string $message, ?string $field = null, ...)` und `field(): ?string` mit den Feldnamen des Formulars (`title`, `duration`, `song_id`, `type`).

- [x] **Step 1: Failing tests schreiben**

In `ProgramServiceFeatureTest`:
- `testABreakChangeoverOrSpeechNeedsNoTitle` – je Art `addItem($program, ['type' => …])` ohne `title` legt an; `displayTitle()` ist `'Pause'`, `'Umbau'`, `'Rede/Moderation'`.
- `testExternalSongAndOtherStillNeedATitle` – `expectException(ProgramValidationException::class)`; `field()` ist `'title'`, Meldung `'Bitte einen Titel angeben.'`.
- `testAnItemCanBeInsertedAtAPosition` – Programm mit A,B,C; `addItem(..., position: 1)` → Reihenfolge X,A,B,C, Positionen 1..4; `position: 3` → A,B,X,C; `position: 99` → ans Ende; leeres Programm mit `position: 1` → Position 1.
- `testABadDurationNamesTheDurationField` – `duration => 'abc'` → `field()` `'duration'`.

In `ProgramBookletFormatterFeatureTest`: `testASpeechWithoutTitleShowsItsType` – Text enthält `Rede/Moderation`.

- [x] **Step 2: Rot sehen**

Run: `ddev php vendor/bin/phpunit --filter "ProgramServiceFeatureTest|ProgramBookletFormatterFeatureTest"`
Expected: FAIL (Titelpflicht greift, unbekannter Parameter `position`, Methode `field` fehlt)

- [x] **Step 3: Umsetzen**

Titelpflicht in `itemAttributes` nur für Arten außerhalb von `TITLE_OPTIONAL`; jede `ProgramValidationException` dort mit Feldnamen. Einfügen: in einer Transaktion `position >= $position` um eins erhöhen, dann anlegen. Seed: im Seed-Programm die Rede ohne Titel anlegen (nur `performers`, `notes`).

- [x] **Step 4: Grün sehen**

Run: `ddev php vendor/bin/phpunit --filter "Program"`
Expected: OK

- [x] **Step 5: Commit** – `feat(programs): Titel für Pause, Umbau und Rede optional, Einfügen an Position`

---

### Task 2: Zeitleiste mit Teilen und Ende, gleich in PHP und JS

**Files:**
- Create: `tests/fixtures/program-timeline-cases.json`
- Modify: `src/Services/Programs/ProgramTimeline.php`
- Modify: `public/js/program-planner.js` (reine Funktionen, Export für node)
- Test: `tests/Unit/Services/Programs/ProgramTimelineTest.php`, `tests/js/program-planner.test.mjs`

**Interfaces:**
- Consumes: Item-Typen aus `ProgramItem`.
- Produces:
  - Fallkatalog-Format: `[{ "name": string, "start": "HH:MM"|null, "end": "HH:MM"|null, "allDay": bool, "items": [{ "type": string, "duration": int|null }], "parts": [{ "afterIndex": int|null, "seconds": int, "estimated": bool }], "endClock": string|null, "overrunMinutes": int|null }]`. `afterIndex` = Index der Pause, die den Teil abschließt; `null` für den letzten Teil. Ohne Pause ist `parts` leer.
  - PHP: `ProgramTimeline::build(array $items, ?DateTimeInterface $start, bool $allDay, ?DateTimeInterface $end = null)`; `$items` je `['type' => string, 'duration' => ?int]`; neue Methoden `parts(): list<array{afterIndex: ?int, seconds: int, estimated: bool}>`, `endClock(): ?string`, `overrunMinutes(): ?int` (positiv = Minuten nach Terminende, sonst null). `forProgram` reicht `type` und `event->ends_at` durch.
  - JS: `computeParts(items)` und `computeEnd(start, end, allDay, items)` → `{ endClock, overrunMinutes }`, `items` = `[{ type, duration }]`; exportiert neben `computeStarts`.

- [x] **Step 1: Fallkatalog anlegen** mit mindestens diesen Fällen:
  - ohne Pause (`parts` leer);
  - eine Pause in der Mitte (Teile davor/danach; die Pause selbst zählt in keinen Teil, nur in die Gesamtsumme);
  - zwei Pausen;
  - Pause als erster Punkt (kein Teil davor);
  - Pause als letzter Punkt (kein letzter Teil);
  - zwei Pausen direkt hintereinander (kein leerer Teil dazwischen);
  - fehlende Dauer im 1. Teil (`estimated: true`);
  - Ende vor dem Terminende (`overrunMinutes: null`);
  - Ende 12 min danach (`overrunMinutes: 12`);
  - ohne Terminende (`endClock` gesetzt, `overrunMinutes: null`);
  - ganztägig (`endClock: null`, `overrunMinutes: null`).

- [x] **Step 2: Failing tests** – `ProgramTimelineTest::testTheSharedCasesMatch` (Data-Provider über die JSON-Datei; vergleicht `parts()`, `endClock()`, `overrunMinutes()`); `tests/js/program-planner.test.mjs`: `test('gemeinsamer Fallkatalog: Teile und Ende wie auf dem Server', …)` über dieselbe Datei.

- [x] **Step 3: Rot sehen**

Run: `ddev php vendor/bin/phpunit --filter ProgramTimelineTest; node --test tests/js/program-planner.test.mjs`
Expected: FAIL (Methoden/Exporte fehlen)

- [x] **Step 4: Umsetzen** – Endzeit: Beginn + Gesamtsumme, auf die Minute gerundet wie `startTimes`; `overrunMinutes` = aufgerundete Minuten über `end`, nur wenn > 0.

- [x] **Step 5: Grün sehen** – beide Befehle aus Step 3 grün; `npm run test:js` grün.

- [x] **Step 6: Commit** – `feat(programs): Zeitleiste kennt Teile zwischen Pausen und das Terminende`

---

### Task 3: Seite neu aufbauen – Zeilen-Partial, Pause als Trenner, Palette, Kopfzeile

**Files:**
- Create: `templates/programs/_item_row.twig`, `templates/programs/_palette.twig`, `templates/programs/_break_divider.twig`
- Modify: `templates/programs/show.twig`, `templates/programs/_item_form.twig`
- Modify: `src/Controllers/ProgramController.php` (`show`, `itemRow`)
- Modify: `src/Services/Programs/ProgramService.php` (`projectSongsWithPlanned(Program): list<array{id:int,title:string,duration_label:?string,planned:bool}>`)
- Test: `tests/Feature/ProgramControllerFeatureTest.php`

**Interfaces:**
- Consumes: `ProgramTimeline::parts/endClock/overrunMinutes` (Task 2), `displayTitle` (Task 1).
- Produces:
  - `_item_row.twig` erwartet `item` (Zeilen-Array aus `itemRow`), `program`, `project_songs`, `type_labels`, `booklet_defaults`, `can_edit_song_duration`, `has_project`; rendert `<li class="program-item" data-item-id data-type data-duration id="program-item-{id}">` mit Ruhezustand und eingeklapptem Editor (`_item_form.twig`, Präfix `item-{id}`). Für `type == "break"` rendert es zusätzlich den Trenner (`_break_divider.twig`) mit `data-part-total`.
  - Palette: `<ul class="program-palette" data-program-palette>`; Einträge `<button type="button" data-palette-type="speech">` bzw. `data-palette-song="{id}"`, geplante Lieder mit `hidden`; leere Liedliste zeigt „Alle Projektlieder im Programm ✓“.
  - Kopfzeile: `data-program-total` mit `Gesamt …`, `Ende ≈ …`, `Termin bis …`; Überlänge als `.program-overrun` mit Text „Programm endet {n} min nach Terminende“.
  - `itemRow` liefert zusätzlich `duration_clock` (`4:30`, `20:00`), `subtitle` (Credits · Ausführende · Notiz-Anfang 60 Zeichen).
  - Unter der Liedliste der Palette: Formular „Alle Projektlieder anhängen“ (bestehende Route `/programs/{id}/songs`), nur wenn mehr als ein Lied offen ist.
  - Das „≈“ bekommt eine sichtbare Erklärung in der Kopfzeile („≈ geschätzt: {n} Punkt(e) ohne Dauer“, Link auf den ersten).
  - Unterzeile des Titels beginnt mit „Programm ·“.

- [x] **Step 1: Failing tests** in `ProgramControllerFeatureTest`:
  - `testThePaletteListsTypesAndOnlyUnplannedProjectSongs` – Buttons für `external_song, speech, break, changeover, other`; geplantes Projektlied hat `hidden`, ungeplantes nicht.
  - `testABreakRendersAsDividerWithThePartTotalBefore` – Text `1. Teil` und die Teilsumme.
  - `testTheHeaderComparesTheEndWithTheEventEnd` – Termin 19:00–19:30, Punkte 45 min → `Programm endet 15 min nach Terminende`.
  - `testDeletingTheProgramLivesAtTheBottom` – Formular `/programs/{id}/delete` steht nach `program-export-title`.
  - `testTheMissingSongsNoticeIsGone` – kein `program-missing-songs`.
  - bestehende Tests anpassen, die den alten Hinweis oder die Knopfreihe prüfen.

- [x] **Step 2: Rot sehen** – `ddev php vendor/bin/phpunit --filter ProgramControllerFeatureTest` → FAIL

- [x] **Step 3: Umsetzen** – Ruhezustand ohne Knopfreihe; Editor-Knöpfe („nach oben“, „nach unten“, „Entfernen“, „Fertig“) im eingeklappten Editor; Art-Hinweis normalgewichtig; ohne JS bleibt am Ende das bestehende Formular „Punkt hinzufügen“ (POST mit Weiterleitung). Lesezugriffe für die Palette über `ProgramService`/`ProgramQuery`, nicht im Controller.

- [x] **Step 4: Grün sehen** – `ddev php vendor/bin/phpunit --filter "Program|ControllerDataAccess|HelpButton"` → OK; `ddev composer twigcs` → 0 Fehler

- [x] **Step 5: Commit** – `feat(programs): Palette, Pause als Trenner, Ende gegen Terminende`

---

### Task 4: JSON-Antworten der bestehenden Schreibrouten

**Files:**
- Modify: `src/Controllers/ProgramController.php` (`addItem`, `updateItem`, `deleteItem`; `use JsonResponses`)
- Test: `tests/Feature/ProgramControllerFeatureTest.php`

**Interfaces:**
- Consumes: `addItem(..., ?int $position)`, `ProgramValidationException::field()` (Task 1), `_item_row.twig` (Task 3).
- Produces (nur bei `Accept: application/json`, sonst unverändert Weiterleitung):
  - `POST /programs/{id}/items` mit `position` → 201 `{ "item_id": int, "html": string, "planned_song_ids": int[] }`
  - `POST /programs/{id}/items/{itemId}` → 200 `{ "item_id": int, "html": string, "planned_song_ids": int[] }`; der Client schickt immer alle Felder der Zeile (das Speichern ersetzt alle Felder).
  - `POST /programs/{id}/items/{itemId}/delete` → 200 `{ "restore": { type, song_id, title, composer, arranger, duration, performers, notes, show_in_booklet, position }, "planned_song_ids": int[] }`
  - Prüffehler → 422 `{ "field": string|null, "message": string }`; unbekanntes Programm/Punkt → 404 `{ "message": … }`.
  - Keine `$_SESSION['success'|'error']` bei JSON-Antworten.

- [x] **Step 1: Failing tests**:
  - `testAddingAsJsonReturnsTheRenderedRowAtItsPosition` – 201, `html` enthält `program-item`, Position 2 in der DB.
  - `testAValidationErrorAsJsonNamesTheField` – `external_song` ohne Titel → 422, `field` `title`, keine Session-Meldung.
  - `testUpdatingAsJsonKeepsAllFieldsTheClientSent`.
  - `testDeletingAsJsonReturnsEverythingToRestoreIt` – danach Anlegen mit `restore` stellt Titel, Notiz und Position wieder her.
  - `testRestoringASongThatLeftTheProjectExplainsWhy` – 422 mit „Dieses Lied ist dem Projekt nicht zugeordnet.“
  - `testWithoutJsonTheRoutesStillRedirect`.

- [x] **Step 2: Rot sehen** – `ddev php vendor/bin/phpunit --filter ProgramControllerFeatureTest` → FAIL

- [x] **Step 3: Umsetzen** – Zeile rendern über `$this->view->fetch('programs/_item_row.twig', …)` mit derselben Zeilenaufbereitung wie `show` (Zeitleiste neu berechnen, damit Beginnzeit und Teilsumme stimmen).

- [x] **Step 4: Grün sehen** – `ddev php vendor/bin/phpunit --filter "Program|ControllerDataAccess"` → OK; `ddev composer phpcs` → keine Verstöße

- [x] **Step 5: Commit** – `feat(programs): Schreibrouten antworten auf Wunsch mit JSON`

---

### Task 5: Planer-JS – Palette, Einfügestellen, Ziehen, Bearbeiten mit automatischem Speichern, Rückgängig

**Files:**
- Modify: `public/js/program-planner.js` (Browser-Teil neu; reine Funktionen bleiben exportiert)
- Test: `tests/js/program-planner.test.mjs`

**Interfaces:**
- Consumes: JSON-Verträge (Task 4), Markup (Task 3), `computeStarts/computeParts/computeEnd` (Task 2).
- Produces (reine Funktionen, node-getestet):
  - `createSaveQueue(send)` → `{ push(payload): Promise }`: höchstens eine Anfrage je Zeile gleichzeitig; kommen währenddessen neue Werte, wird nur der letzte danach gesendet.
  - `isDraft(type, title)` → true für `external_song`/`other` ohne Titel.
  - `insertionSlots(count)` → `[1..count+1]`.

- [x] **Step 1: Failing tests** in `tests/js/program-planner.test.mjs`:
  - `test('Speichern: eine Zeile schickt nie zwei Anfragen gleichzeitig, der letzte Stand gewinnt')` – Fake-`send` mit manuell aufgelösten Promises; drei `push` → zwei Sendungen, die zweite mit dem dritten Payload.
  - `test('Entwurf: Lied (extern) und Sonstiges warten auf einen Titel')`.
  - `test('Einfügestellen: vor dem ersten, zwischen allen und nach dem letzten Punkt')` – `insertionSlots(0)` → `[1]`, `insertionSlots(3)` → `[1,2,3,4]`.

- [x] **Step 2: Rot sehen** – `node --test tests/js/program-planner.test.mjs` → FAIL

- [x] **Step 3: Umsetzen** (Browser-Teil):
  - Palettenknopf → Einfügemodus mit Knöpfen „hier einfügen“ zwischen den Zeilen, „Abbrechen“ und Escape. Desktop zusätzlich SortableJS: Palette `group: { name: "program", pull: "clone", put: false }`, Ablauf `group: { name: "program", put: true }`, Klon im `onAdd` durch die Server-Zeile ersetzen.
  - Einfügen sofort speichern (Projektlied, Pause, Umbau, Rede). Lied (extern) und Sonstiges als Entwurfszeile ohne `data-item-id`, speichern beim ersten Verlassen eines nicht leeren Titels.
  - Neue Zeile offen, Fokus erstes Feld; immer nur eine Zeile offen.
  - Feld-`change` → `createSaveQueue` der Zeile; 422 → `is-invalid` + `invalid-feedback` am Feld aus `field`, Wert bleibt stehen; Netzfehler → „Nicht gespeichert – erneut versuchen“ an der Zeile.
  - Antwort-`html` ersetzt nur den Ruhezustand, nicht die gerade offenen Felder.
  - Nach jeder Änderung Zeiten, Teilsummen, Kopfzeile neu rechnen; Palette aus `planned_song_ids` ein-/ausblenden.
  - Entfernen ohne Rückfrage, 8 s Statuszeile „Entfernt · Rückgängig“; Rückgängig = Anlegen mit `restore`.
  - „nach oben/unten“ in der offenen Zeile nutzt den bestehenden `orderSaver`.

- [x] **Step 4: Grün sehen** – `npm run test:js` → alle grün

- [x] **Step 5: Commit** – `feat(programs): Palette und Bearbeiten in der Zeile im Browser`

---

### Task 6: Gestaltung Desktop und Handy

**Files:**
- Modify: `public/css/style.css` (Block `.program-*`)
- Test: `tests/Feature/UiSurfaceFeatureTest.php` (bestehend, muss grün bleiben)

**Interfaces:**
- Consumes: Klassen aus Task 3 und 5.

- [x] **Step 1: Umsetzen**
  - **Ab 992 px:** zwei Spalten, die Palette links mit `position: sticky`.
  - **Darunter:** Leiste unten „＋ Punkt einfügen“ (`position: sticky; bottom: 0`), die Palette öffnet sich als Blatt von unten.
  - Einfügestellen als ruhige gestrichelte Linie mit Knopf.
  - Trenner über die volle Breite, Teilsumme rechtsbündig.
  - Titel als stärkstes Element, die Art als leiser Hinweis.
  - Dauer in einer festen rechten Spalte mit `font-variant-numeric: tabular-nums`.
  - `prefers-reduced-motion` beachten.
  - Am Handy sind alle Klickziele mindestens 44 px groß.

- [x] **Step 2: Sichtprüfung headless im ddev-Container**
  - Ein Skript unter `var/spike/` prüft `/programs/1` bei 1280 und 390 px in diesen Zuständen: Ruhe, Einfügemodus, offene Zeile, Fehler am Titelfeld, leeres Programm.
  - Die Bilder werden angesehen und danach gelöscht.
  - Erwartet: kein horizontaler Überlauf, keine Knopfreihe im Ruhezustand, Trenner sichtbar.

- [x] **Step 3: Grün sehen** – `ddev php vendor/bin/phpunit --filter UiSurface` → OK

- [x] **Step 4: Commit** – `style(programs): Palette, Trenner und Handy-Leiste`

---

### Task 7: E2E, Hilfe, Abschluss

**Files:**
- Modify: `tests/e2e/scenarios/program-planner.e2e.test.mjs`, `tests/e2e/steps/programs.mjs`
- Modify: `help/programs/docs/*.md` und die betroffenen Screenshots (bestehendes Thema, über `help/programs/scripts/screenshot.js`)

- [x] **Step 1: Szenario erweitern** (rot gegen den alten Stand nicht mehr prüfbar – erst schreiben, dann laufen lassen):
  - Projektlied aus der Palette an Position 1 einfügen, Lied ist aus der Palette verschwunden.
  - Pause per Antippen zwischen Punkt 2 und 3 einfügen → Trenner mit „1. Teil“.
  - Lied (extern) einfügen, Titel leer lassen und Feld verlassen → kein Eintrag gespeichert; Titel tippen → gespeichert, Neuladen zeigt ihn an der Stelle.
  - Dauer „abc“ → Feld rot, Wert steht noch da.
  - Punkt entfernen, Rückgängig → wieder an derselben Stelle.
  - bei 390 px: „＋ Punkt einfügen“ öffnet die Palette, Einfügen funktioniert.

- [x] **Step 2: Laufen lassen** – `npx playwright test --config tests/e2e/playwright.config.mjs scenarios/program-planner` → passed

- [x] **Step 3: Hilfe nachziehen** – Abschnitt zum Planer an Palette, Einfügestellen, automatisches Speichern, Rückgängig, Pause als Trenner anpassen; Screenshots neu aufnehmen und ansehen; `ddev php vendor/bin/phpunit --filter Help` → OK

- [x] **Step 4: Abschluss** – `ddev composer phpcs`, `ddev composer twigcs`, `npm run test:js`, `ddev composer test:parallel` grün; Schärfeprobe: `createSaveQueue` ohne Warteschlange → JS-Test rot; `overrunMinutes` immer null → PHP- und JS-Katalog rot; jeweils zurück → grün.

- [x] **Step 5: Commit** – `test(programs): E2E und Hilfe zum Planer mit Palette`
