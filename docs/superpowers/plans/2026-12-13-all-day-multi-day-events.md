# Ganztägige und mehrtägige Termine – Umsetzungsplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Termine können ganztägig (ohne Uhrzeit) und/oder mehrtägig (Start- und Enddatum) sein; beim Bearbeiten ist die Mitgliederbenachrichtigung standardmäßig aus.

**Architecture:** `events.starts_at`/`ends_at` bleiben; neue Spalte `is_all_day`. Ganztägige Termine speichern 00:00:00 am ersten und 23:59:59 am letzten Tag, damit alle Abfragen unverändert bleiben. Eingabe wird in einer reinen Klasse `EventTimeInput` geprüft (Anlegen und Bearbeiten teilen sie), die Anzeige läuft über `EventScheduleFormatter` und zwei Twig-Filter.

**Tech Stack:** PHP 8 / Slim / Eloquent (Capsule), Phinx, Twig, PHPUnit, FullCalendar (lokal), Vanilla-JS.

**Spec:** `docs/superpowers/specs/2026-12-13-all-day-multi-day-events-design.md`

## Global Constraints

- Branch: `feature/all-day-multi-day-events`; Zwischen-Commits erlaubt, am Ende ein Squash nach `main` über `/git-commit` (kein Push).
- Schema nur per Phinx-Migration (`/phinx-migration`); Spalte `is_all_day TINYINT(1) NOT NULL DEFAULT 0`, Bestand bleibt `0`.
- Ganztägig: `starts_at` = erster Tag `00:00:00`, `ends_at` = letzter Tag `23:59:59`.
- Ein Anwesenheits-Eintrag pro Termin – am Anwesenheitsmodell ändert sich nichts.
- Serien: ganztägig erlaubt, mehrtägig nicht.
- Bezeichner englisch, UI-Texte/Kommentare deutsch mit echten Umlauten.
- Keine externen Assets; JS lokal unter `public/js/`.
- Tests gefiltert laufen lassen (`ddev exec php vendor/bin/phpunit --filter <Name>`), volle Suite einmal am Schluss (`/test-runs`).
- `ddev composer phpcs` und `ddev composer twigcs` grün vor dem Abschluss.

## Review Focus

1. **Enddatum vor Startdatum** (Tippfehler) → Fehlermeldung, nichts gespeichert. Test in Task 2.
2. **Vertipptes Jahr im Enddatum** (z. B. 2207 statt 2027) → würde einen Termin über Jahrhunderte anlegen. *Meine Festlegung:* höchstens 31 Tage Dauer, sonst Fehlermeldung. Test in Task 2.
3. **Blocker später mit Uhrzeiten versehen** → derselbe Termin, Anwesenheiten bleiben, Änderungsmail (falls gewählt) zeigt „ganztägig“ → Uhrzeit. Test in Task 3.
4. **Serie mit Enddatum ≠ Startdatum** beim Anlegen oder bei „ganze Serie ändern“ → abgewiesen, nichts angelegt/geändert. Test in Task 3.
5. **Jahreswechsel bei mehrtägigem Termin** (30.12.–02.01.) → Enddatum in der Anzeige mit Jahr. Test in Task 4.

---

### Task 1: Spalte `is_all_day` und Modell

**Files:**
- Create: `db/migrations/20261213120000_add_is_all_day_to_events.php`
- Modify: `src/Models/Event.php` (`$fillable`, `$casts`)
- Test: `tests/Unit/Migrations/EventAllDayColumnTest.php`

**Interfaces:**
- Produces: `Event::$is_all_day` (bool, Default `false`).

- [x] **Step 1: Branch anlegen** – `git switch -c feature/all-day-multi-day-events`; Spec und Plan liegen schon im Arbeitsbaum.
- [x] **Step 2: Failing test** – nach Muster `tests/Unit/Migrations/DeliveryModeColumnTest.php`:
  - `testNewEventIsNotAllDayByDefault`: `Event::create([... ohne is_all_day ...])->fresh()->is_all_day === false`
  - `testAllDayFlagIsStoredAsBoolean`: mit `'is_all_day' => true` → `fresh()->is_all_day === true`
- [x] **Step 3: Test laufen lassen** – `--filter EventAllDayColumnTest` → FAIL (unbekannte Spalte).
- [x] **Step 4: Migration** (`/phinx-migration`, rein additiv: `addColumn('is_all_day', 'boolean', ['default' => false, 'null' => false, 'after' => 'ends_at'])->update()`), Modell um `is_all_day` in `$fillable` und `'is_all_day' => 'boolean'` in `$casts` erweitern; Migration in ddev und Test-DB ausführen.
- [x] **Step 5: Test laufen lassen** → PASS.
- [x] **Step 6: Commit** – Spec, Plan, Migration, Modell, Test.

### Task 2: Eingabeprüfung `EventTimeInput`

**Files:**
- Create: `src/Util/EventTimeInput.php`, `src/Util/EventTimeWindow.php`, `src/Util/InvalidEventTimeException.php`
- Test: `tests/Unit/Util/EventTimeInputTest.php`

**Interfaces:**
- Produces:
  - `final class EventTimeWindow` (readonly): `public CarbonImmutable $start`, `public CarbonImmutable $end`, `public bool $allDay`; `isMultiDay(): bool` (Starttag ≠ Endtag); `startsAt(): string` / `endsAt(): string` im Format `Y-m-d H:i:s`.
  - `final class InvalidEventTimeException extends \InvalidArgumentException` – `getMessage()` ist der deutsche Text fürs Formular.
  - `EventTimeInput::parse(string $startDate, string $endDate, string $startTime, string $endTime, bool $allDay): EventTimeWindow` – wirft `InvalidEventTimeException`.
  - `EventTimeInput::MAX_DAYS = 31`.

Regeln (in dieser Reihenfolge geprüft):
1. `$endDate === ''` → gleich `$startDate`.
2. `$startDate === ''` oder (nicht ganztägig und Start- oder Endzeit leer) → `'Datum, Startzeit und Endzeit sind Pflichtfelder.'` (bisheriger Text, bestehende Tests hängen daran). Bei ganztägig: `'Datum ist ein Pflichtfeld.'` wenn Startdatum fehlt.
3. Nicht lesbar (`Y-m-d` bzw. `Y-m-d H:i`) → `'Ungültiges Datum oder Zeitformat.'`
4. Enddatum vor Startdatum → `'Das Enddatum darf nicht vor dem Startdatum liegen.'`
5. Mehr als `MAX_DAYS` Kalendertage (Endtag − Starttag + 1 > 31) → `'Ein Termin darf höchstens 31 Tage dauern.'`
6. Nicht ganztägig und Ende ≤ Beginn → `'Endzeit muss nach der Startzeit liegen.'` (bisheriger Text). Mehrtägig mit Endzeit vor Startzeit ist gültig (Fr 18:00 – So 14:00).
7. Ganztägig: Uhrzeiten werden ignoriert; `start` = Starttag 00:00:00, `end` = Endtag 23:59:59.

- [x] **Step 1: Failing tests** (`tests/Unit/Util/EventTimeInputTest.php`):
  - `testSingleDayWithTimes`: `parse('2027-03-14','', '18:00','21:00', false)` → `startsAt()==='2027-03-14 18:00:00'`, `endsAt()==='2027-03-14 21:00:00'`, `isMultiDay()===false`
  - `testMultiDayEndTimeMayBeEarlierThanStartTime`: `('2027-03-12','2027-03-14','18:00','14:00',false)` → `'2027-03-12 18:00:00'` / `'2027-03-14 14:00:00'`, `isMultiDay()===true`
  - `testAllDayIgnoresTimesAndSpansWholeDays`: `('2027-03-14','2027-03-16','','',true)` → `'2027-03-14 00:00:00'` / `'2027-03-16 23:59:59'`, `allDay===true`
  - `testAllDaySingleDay`: `('2027-03-14','','09:00','08:00',true)` → `'2027-03-14 00:00:00'` / `'2027-03-14 23:59:59'`
  - `testMissingTimesRejectedUnlessAllDay`: `('2027-03-14','','','',false)` → Exception mit `'Datum, Startzeit und Endzeit sind Pflichtfelder.'`
  - `testAllDayStillNeedsStartDate`: `('','','','',true)` → `'Datum ist ein Pflichtfeld.'`
  - `testEndDateBeforeStartDateRejected`: `('2027-03-14','2027-03-13','18:00','21:00',false)` → `'Das Enddatum darf nicht vor dem Startdatum liegen.'`
  - `testSpanLongerThan31DaysRejected`: `('2027-03-01','2027-04-01','','',true)` → `'Ein Termin darf höchstens 31 Tage dauern.'`; `('2027-03-01','2027-03-31','','',true)` gültig
  - `testSameDayEndNotAfterStartRejected`: `('2027-03-14','','21:00','19:00',false)` → `'Endzeit muss nach der Startzeit liegen.'`
  - `testUnreadableDateRejected`: `('14.03.2027','','18:00','21:00',false)` → `'Ungültiges Datum oder Zeitformat.'`
- [x] **Step 2: Tests laufen lassen** → FAIL (Klasse fehlt).
- [x] **Step 3: Klassen implementieren** wie oben; `CarbonImmutable::createFromFormat('!Y-m-d', …)` und Rückprüfung des Formats, damit `2027-02-30` nicht still zum März wird.
- [x] **Step 4: Tests laufen lassen** → PASS.
- [x] **Step 5: Commit.**

### Task 3: Controller, Schreibdienst und Formulare

**Files:**
- Modify: `src/Controllers/EventController.php` (`create()`, `edit()`, `update()`, `describeScheduleChanges()`, `describeSeriesChanges()`, Kalender-JSON im Index)
- Modify: `src/Services/EventWriteService.php` (`createSeries()`, `updateSeries()`)
- Modify: `templates/events/index.twig` (Anlegen-Modal), `templates/events/edit.twig`
- Modify: `public/js/events.js` (Zeitfelder bei „ganztägig“ ausblenden; „bis“ folgt „von“, solange nicht selbst geändert)
- Test: `tests/Feature/EventAllDayMultiDayFeatureTest.php`

**Interfaces:**
- Consumes: `EventTimeInput::parse()`, `EventTimeWindow` (Task 2), `Event::$is_all_day` (Task 1).
- Produces: Formularfelder `ends_on` (Enddatum, `type="date"`) und `is_all_day` (Checkbox, `value="1"`); `$formData`/`$editForm` tragen `ends_on` und `is_all_day`.
- `EventWriteService::createSeries()`: `$startTime`/`$endTime` künftig im Format `H:i:s` (ganztägig: `00:00:00`/`23:59:59`), `$shared['is_all_day']` wird an jeden Serientermin geschrieben.
- `EventWriteService::updateSeries()`: bei Feldgruppe `time` wird auch `is_all_day` übertragen; Uhrzeiten mit Sekunden (`H:i:s`), damit `23:59:59` erhalten bleibt.

Vorgaben:
- `create()`/`update()`: die doppelte Pflichtfeld-/Format-/Reihenfolgeprüfung durch `EventTimeInput::parse(...)` ersetzen; `catch (InvalidEventTimeException $e)` → `setError($e->getMessage(), $formData)` mit bisherigem Redirect.
- Serie (`repeat` beim Anlegen, `update_series` beim Bearbeiten) mit `$window->isMultiDay()` → `'Serientermine liegen immer an einem einzigen Tag. Für mehrere Tage bitte einen Einzeltermin anlegen.'`
- `edit()`: `$editForm` bekommt `ends_on` (Datum von `ends_at`) und `is_all_day`; bei ganztägig `start_time`/`end_time` leer.
- Anlegen-Formular: `ends_on` vorbelegt mit `starts_at`-Wert; bei aktivierter Wiederholung ausgeblendet. Bearbeiten-Formular: „Mitglieder benachrichtigen“ **nicht** vorausgewählt (`_notify_default_checked` entfällt, nur `form.notify_members` zählt; Hilfetext anpassen: „Schickt der Zielgruppe eine Mail über die Änderung.“). `shouldNotifyMembers()` bleibt unverändert.
- Änderungsmail: `describeScheduleChanges()` vergleicht zusätzlich `is_all_day`; Darstellung ganztägig = `'d.m.Y (ganztägig)'`, sonst wie bisher `'d.m.Y H:i Uhr'`. `describeSeriesChanges()`: Tageszeit ganztägig = `'ganztägig'`.
- Kalender-JSON: bei ganztägig `allDay: true`, `start` = `Y-m-d`, `end` = Tag nach `ends_at` als `Y-m-d` (FullCalendar: exklusives Ende).

- [x] **Step 1: Failing tests** (`tests/Feature/EventAllDayMultiDayFeatureTest.php`, Aufbau wie `EventFeatureTest`):
  - `testCreateAllDayBlockerWithoutTimes`: POST `starts_at=2027-03-14`, `is_all_day=1`, keine Zeiten → Event mit `is_all_day===true`, `'2027-03-14 00:00:00'`/`'2027-03-14 23:59:59'`
  - `testCreateMultiDayRehearsalWeekend`: `starts_at=2027-03-12`, `ends_on=2027-03-14`, `18:00`/`14:00` → `'2027-03-12 18:00:00'`/`'2027-03-14 14:00:00'`, `is_all_day===false`
  - `testCreateRejectsEndDateBeforeStartDate`: → `$_SESSION['error']==='Das Enddatum darf nicht vor dem Startdatum liegen.'`, kein Event
  - `testCreateSeriesRejectsMultiDay`: `repeat=1`, `ends_on` ≠ `starts_at` → Serienfehlermeldung, `Event::count()` unverändert
  - `testCreateAllDaySeriesStoresWholeDays`: `repeat=1`, weekly, 3 Wochen, `is_all_day=1` → alle Termine `is_all_day`, jeweils `00:00:00`–`23:59:59` am selben Tag
  - `testBlockerGetsTimesLaterAndKeepsAttendance`: ganztägiger Termin mit einem `attendance`-Eintrag; update mit `18:00`/`21:00`, ohne `is_all_day` → `is_all_day===false`, Zeiten gesetzt, Attendance-Zeile unverändert vorhanden
  - `testChangeMailShowsAllDayToTimedTransition`: `describeScheduleChanges` (über den Benachrichtigungsweg wie in `NotificationEventTriggersFeatureTest`, `notify_members_present=1`, `notify_members=1`) → Änderung `'Beginn'` mit before `'14.03.2027 (ganztägig)'`, after `'14.03.2027 18:00 Uhr'`
  - `testUpdateSeriesRejectsMultiDay`: Serientermin, `update_series=1`, `ends_on` = Folgetag → Fehlermeldung, Serie unverändert
  - `testUpdateSeriesTransfersAllDayFlag`: `update_series=1`, `series_fields=['time']`, `is_all_day=1` → alle Folgetermine `is_all_day`, `00:00:00`/`23:59:59` am eigenen Tag
  - `testEditFormDoesNotPreselectNotification`: gerendertes `events/edit.twig` ohne Formularzustand → Checkbox `notify-members-edit` ohne `checked`; Anlegen-Modal weiterhin mit `checked`
  - `testCalendarJsonMarksAllDayEventsWithExclusiveEnd`: ganztägig 14.–16.03. → Eintrag `allDay===true`, `start==='2027-03-14'`, `end==='2027-03-17'`
- [x] **Step 2: Tests laufen lassen** → FAIL.
- [x] **Step 3: Controller und `EventWriteService` umstellen** wie oben.
- [x] **Step 4: Templates und `events.js`** – Felder `ends_on`, `is_all_day`; Zeitfelder per `hidden` aus-/einblenden und bei ganztägig `required` entfernen.
- [x] **Step 5: Tests laufen lassen** – neuer Test plus `--filter 'EventFeatureTest|EventSeries|EventWriteService|NotificationEventTriggers|EventRegistration'` → PASS (bestehende Tests decken die unveränderten Wege ab).
- [x] **Step 6: Sichtprüfung headless** im ddev-Container: Anlegen-Modal und Bearbeiten-Seite, ganztägig an/aus.
- [x] **Step 7: Commit.**

### Task 4: Einheitliche Anzeige

**Files:**
- Modify: `src/Services/EventScheduleFormatter.php`
- Modify: `src/Dependencies.php` (Twig-Filter `event_time`, `event_when`)
- Modify: `src/Services/EventAudienceNotifier.php` (`describeWhen()`)
- Modify: alle Stellen, die Termin-Uhrzeiten ausgeben: `templates/attendance/show.twig`, `templates/dashboard/index.twig`, `templates/emails/notification_event_{cancelled,changed,created}.twig`, `templates/emails/registration_reminder.twig`, `templates/evaluations/registrations.twig`, `templates/events/detail.twig`, `templates/events/index.twig`, `templates/events/partials/plan.twig`, `templates/registrations/{detail,index}.twig`
- Test: `tests/Unit/EventScheduleFormatterTest.php` (erweitern), `tests/Unit/Tooling/EventTimeDisplayGuardTest.php`

**Interfaces:**
- Produces:
  - `EventScheduleFormatter::timeLabel(DateTimeInterface $start, DateTimeInterface $end, bool $allDay): string` – der Teil nach dem Datum.
  - `EventScheduleFormatter::whenLabel(DateTimeInterface $start, DateTimeInterface $end, bool $allDay): string` – `weekday d.m.Y, ` + `timeLabel`.
  - Twig: `event|event_time` und `event|event_when` (nehmen ein `Event`, rufen die Methoden mit `starts_at`, `ends_at`, `is_all_day`).

Formate (verbindlich):
| Fall | `timeLabel` | `whenLabel` |
|---|---|---|
| eintägig, Zeiten | `18:00–21:00 Uhr` | `Sa 13.03.2027, 18:00–21:00 Uhr` |
| eintägig, ganztägig | `ganztägig` | `Sa 13.03.2027, ganztägig` |
| mehrtägig, Zeiten (Fr 12.03. – So 14.03.) | `18:00 Uhr – So 14.03. 14:00 Uhr` | `Fr 12.03.2027, 18:00 Uhr – So 14.03. 14:00 Uhr` |
| mehrtägig, ganztägig (Do 11.03. – So 14.03.) | `ganztägig bis So 14.03.` | `Do 11.03.2027, ganztägig bis So 14.03.` |
| Ende in anderem Jahr | Enddatum als `d.m.Y` | dto. |

- [x] **Step 1: Failing tests** in `EventScheduleFormatterTest`: je Tabellenzeile ein Test (`testTimeLabelSingleDay`, `testTimeLabelAllDay`, `testTimeLabelMultiDay`, `testTimeLabelMultiDayAllDay`, `testTimeLabelAcrossYearShowsYear` mit 30.12.2027–02.01.2028 ganztägig → `'ganztägig bis So 02.01.2028'`, `testWhenLabelPrefixesWeekdayAndDate`).
- [x] **Step 2: Guard-Test** `EventTimeDisplayGuardTest`: durchsucht `templates/**/*.twig` nach `ends_at|date(` und erlaubt es nur in `templates/events/edit.twig`; bricht mit Datei und Zeile ab. Begründung im Kommentar: jede eigene Uhrzeitausgabe zeigt bei ganztägigen Terminen „00:00–23:59“.
- [x] **Step 3: Tests laufen lassen** → FAIL.
- [x] **Step 4: Formatter, Filter, `describeWhen()`** (ganztägig: `'d.m.Y (ganztägig)'`) und alle genannten Templates auf `event_time`/`event_when` umstellen. Datumsspalten, Tageszahlen (`|date("j")`) und Sortierattribute bleiben.
  > Abweichung: statt Twig-Filtern `event_time`/`event_when` die Accessoren `event.time_label`/`event.when_label` am Modell – viele Tests und der Mailversand bauen eigene Twig-Umgebungen, Filter hätten überall nachgetragen werden müssen.
- [x] **Step 5: Tests laufen lassen** – Formatter, Guard, `--filter 'Dashboard|Registration|Attendance|Notification|Evaluation|EventFeature'` → PASS.
- [x] **Step 6: Sichtprüfung headless**: Terminliste, Detail, Dashboard mit ganztägigem und mehrtägigem Termin.
- [x] **Step 7: Commit.**

### Task 5: Kalender-Feed (ICS)

**Files:**
- Modify: `src/Services/CalendarFeedService.php` (`buildIcsEventLines()`)
- Test: `tests/Feature/CalendarFeedAllDayFeatureTest.php`

**Interfaces:**
- Consumes: `Event::$is_all_day`.

- [x] **Step 1: Failing tests**:
  - `testAllDayEventUsesDateValues`: ganztägig 14.–16.03.2027 → Feed enthält `DTSTART;VALUE=DATE:20270314` und `DTEND;VALUE=DATE:20270317`, kein `DTSTART;TZID=` für dieses Event
  - `testTimedMultiDayEventKeepsTimezone`: 12.03. 18:00 – 14.03. 14:00 → `DTSTART;TZID=…:20270312T180000`, `DTEND;TZID=…:20270314T140000`
- [x] **Step 2: Tests laufen lassen** → FAIL (erster).
- [x] **Step 3: Implementieren** – wie die Aufgaben-Fristen (Zeile ~356): `VALUE=DATE`, `DTEND` = Tag nach `ends_at`.
- [x] **Step 4: Tests laufen lassen** → PASS, dazu `--filter CalendarFeed`.
- [x] **Step 5: Commit.**

### Task 6: Seed-Daten und Abschluss

**Files:**
- Modify: `src/Services/DevSeedService.php`
- Test: bestehende Seed-Tests (`--filter DevSeed`)

- [x] **Step 1: Seed** (`/dev-seed-completeness`): in der Zukunft relativ zu „heute“ (a) ganztägiger Blocker „Konzert (Uhrzeit folgt)“, (b) „Probenwochenende“ Fr 18:00 – So 14:00, (c) „Konzertreise“ ganztägig Do–So. Zielgruppe wie die übrigen Seed-Termine.
- [x] **Step 2: Seed-Tests laufen lassen** → PASS; Seed in ddev mit umgelenktem `BACKUP_DIR` neu einspielen und Terminliste headless ansehen.
- [x] **Step 3: Volle Suite einmal** (`/test-runs`), `ddev composer phpcs`, `ddev composer twigcs` → grün.
- [x] **Step 4: Commit**, dann `/feature-finish` (bestehende Hilfe zu Terminen, E2E) und `/git-commit` (Squash nach `main`, kein Push).
  > Commit erledigt; `/feature-finish` und `/git-commit` folgen nach dem Abschlussreview.
