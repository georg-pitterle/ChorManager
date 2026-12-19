# Förderübersicht und Projekt-Kostenpläne – Umsetzungsplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ausgaben aus dem Kassabuch nach den Posten des Förderformulars summieren (laufende Kosten je Zeitraum, Förderprojekte mit Kostenplan und Abrechnung), samt Rechnungen als ZIP.

**Architecture:** Neues Modul `grants` mit Recht `can_manage_grants`. Der Posten einer Ausgabe ergibt sich aus ihren Gruppen (`finance_groups.grant_item_id`), überschreibbar an der Buchung (`finances.grant_item_id`); berechnet an genau einer Stelle (`GrantItemResolver`). Übersicht und Projektabrechnung sind Lesedienste über `finances`; Schreibwege nach `instructions/data-access.md`.

**Tech Stack:** PHP 8 / Slim 4 / Eloquent / Twig / Phinx, PHPUnit + paratest, Playwright (E2E), Bootstrap 5, `ZipArchive`.

**Spec:** `docs/superpowers/specs/2026-12-16-grants-overview-design.md` (bindend; dieser Plan nennt nur, was die Spec offenlässt oder wo es hingehört).

**Vorbild für Modul + Recht:** Commits `f366cb57` und `a9d2aeac` (Programmplaner, `can_manage_programs`, `FEATURE_PROGRAMS`) – dieselben Stellen anfassen.

## Global Constraints

- Branch `feature/grants-overview`, am Ende ein Squash-Commit nach `main` (`/git-commit`), nie pushen.
- Bezeichner englisch, Inhalte deutsch mit echten Umlauten (`instructions/naming.md`).
- Schema nur über Phinx (`/phinx-migration`): FK-Vorzeichen gegen Ziel-`id` prüfen, `down()` mit Zählprüfung vor jedem `drop()`/`DELETE`.
- Controller schreiben nie selbst und lesen keine Listen über statische Modellaufrufe (`ControllerDataAccessTest`).
- Kein Hilfethema. Kein externes Asset. Logs mit `event`-Key.
- Tests zuerst (TDD), gefiltert laufen lassen; volle Suite (`ddev composer test:parallel`) einmal in Task 11.
- Nach jedem Task: Checkboxen hier abhaken, im selben Commit.
- Beträge als Dezimal-Strings / `bcmath` oder Cent-Integer, nie Float-Summen.

## Review Focus

1. Ausgabe mit Gruppe eines Förderprojekts **und** eigenem Posten → erscheint nicht in den laufenden Kosten, wohl aber in der Projektabrechnung.
2. Person mit `can_read_finances` + `can_manage_grants` → kann Posten setzen, aber `POST /finances/save` und `/finances/bulk-groups` bleiben 403.
3. Person mit nur `can_manage_grants` → öffnet Rechnungen über `/grants/...`, aber `/attachments/{id}/download` einer Finanz-Rechnung bleibt 404; Rechnung einer **Einnahme** auch über `/grants/...` nicht.
4. Anteil 50 % auf 7.200,01 € → 3.600,01 € (kaufmännisch je Posten); Gesamtsumme = Summe der gerundeten Zeilen.
5. Posten ausgeblendet, aber Gruppe zeigt noch darauf → Übersicht zählt weiter unter diesem Posten; Auswahlfelder bieten ihn nicht mehr an.

Jede Zeile hat ihren Test im zuständigen Task (markiert mit „RF1“ … „RF5“).

---

### Task 1: Modul `grants` und Recht `can_manage_grants`

**Files:**
- Modify: `src/Settings.php`, `.env.example`, `dist/.env.example`, `dist/docker-compose.prod.yml`, `README.md`
- Create: `db/migrations/20261218100000_add_can_manage_grants_to_roles.php`
- Modify: `src/Models/Role.php` (PERMISSIONS), `src/Services/RolePermissionCatalog.php`, `src/Middleware/RoleMiddleware.php`, `src/Controllers/AuthController.php` (frische Installation), `src/Controllers/RoleController.php`, `templates/roles/index.twig`, `templates/roles/_overview.twig`, `public/js/roles.js`, `src/Navigation/NavigationBuilder.php`, `src/Routes.php`, `src/Policies/GrantPolicy.php` (neu), `help/roles/docs/roles.md` (Rechte-Liste, ein Satz)
- Test: `tests/Feature/GrantFeatureFlagTest.php`, `tests/Feature/RoleManageGrantsFeatureTest.php`, `tests/Unit/Policies/GrantPolicyTest.php`

**Interfaces:**
- Produces: Modul-Schlüssel `grants` (`FEATURE_GRANTS`, nur wirksam mit `finance`); Recht `can_manage_grants`, Label „Förderungen verwalten“, `module => 'grants'`; Gate `requiresGrantManagement`; `GrantPolicy::canAssignItem(array $session): bool` = `can_manage_finances || (can_read_finances && can_manage_grants)`; Route-Gruppe `/grants` (vorerst `GET /grants` mit leerer Seite, Reiter „Laufende Kosten“ / „Projekte“).

- [x] **Step 1: Tests schreiben** – `GrantFeatureFlagTest`: ohne `FEATURE_GRANTS` → `GET /grants` 404; `FEATURE_GRANTS=true`, `FEATURE_FINANCE=false` → 404 (Muster `FinanceFeatureFlagTest`). `RoleManageGrantsFeatureTest`: ohne Recht 403, mit Recht 200; Navigation zeigt „Förderungen“ mit Recht auch ohne Finanzrecht, ohne Recht nicht. `GrantPolicyTest`: vier Kombinationen (manage → true; read+grants → true; nur grants → false; nur read → false).
- [x] **Step 2: Rot sehen** – `ddev php vendor/bin/phpunit --filter "GrantFeatureFlag|RoleManageGrants|GrantPolicy"` → FAIL.
- [x] **Step 3: Umsetzen** nach dem Vorbild `f366cb57`/`a9d2aeac`; Migration fügt Spalte `AFTER can_manage_programs` an, ohne Nachtrag für bestehende Rollen.
  Notiz: `GrantPolicy::canAssignItem()` nimmt die Sitzung im Konstruktor, nicht als Parameter (Regel aus `PoliciesReceiveTheSessionTest`).
- [x] **Step 4: Grün** – gleicher Filter plus `--filter "RolePermissionCatalog|SessionAuthServicePermissionMapping|Navigation"` → PASS. `ddev exec ./vendor/bin/phinx migrate` erfolgreich.
- [x] **Step 5: Commit** `feat(grants): Modul und Recht „Förderungen verwalten“`

### Task 2: Schema und Modelle

**Files:**
- Create: `db/migrations/20261218101000_create_grant_tables.php`, `src/Models/GrantItem.php`, `src/Models/GrantProject.php`, `src/Models/GrantProjectPlanItem.php`
- Modify: `src/Models/Finance.php`, `src/Models/FinanceGroup.php`, `src/Util/EntityType.php`
- Test: `tests/Feature/GrantSchemaFeatureTest.php`

**Interfaces:**
- Produces: Tabellen und Spalten exakt nach Spec „Datenmodell“. `GrantItem` (`name`, `sort_order`, `is_active`; Scope `ordered()` = `sort_order, name`); `Finance::grantItem()`, `FinanceGroup::grantItem()`, `FinanceGroup::grantProject()` (hasOne); `GrantProject::financeGroup()`, `::planItems()` (nach `sort_order`), `GrantProject::ENTITY_TYPE = 'grant_project'` in `EntityType::map()`.
- Die Migration setzt die 17 Startposten aus der Spec in dieser Reihenfolge (`sort_order` 10, 20, …). `down()` zählt vor `drop()` Zeilen in `grant_projects`/`grant_project_plan_items` und Verwendungen von `grant_item_id` und bricht mit `RuntimeException` ab; die eigenen 17 Startposten zählen nicht mit (Muster `20260815140000_create_finance_accounts`).

- [x] **Step 1: Test schreiben** – nach Migration: 17 Posten in Spec-Reihenfolge, erster „Chorleiterhonorar“, letzter „Sonstiges“; FK `finances.grant_item_id` verhindert Löschen eines verwendeten Postens (QueryException); `finance_group_id` in `grant_projects` eindeutig.
- [x] **Step 2: Rot sehen** – `--filter GrantSchema` → FAIL.
- [x] **Step 3: Migration + Modelle**; `phinx migrate`.
- [x] **Step 4: Grün** – `--filter "GrantSchema|MigrationChainCompletion|DestructiveStepNeedsGuard|ModelSchemaConsistency"` → PASS.
- [x] **Step 5: Commit** `feat(grants): Tabellen für Posten, Förderprojekte und Kostenpläne`

### Task 3: Wirksamer Posten (`GrantItemResolver`)

**Files:**
- Create: `src/Services/Grants/GrantItemResolver.php`, `src/Services/Grants/ResolvedGrantItem.php`
- Test: `tests/Feature/Grants/GrantItemResolverTest.php`

**Interfaces:**
- Produces: `GrantItemResolver::resolve(Finance $finance): ResolvedGrantItem` (erwartet `groups.grantItem`, `groups.grantProject`, `grantItem` vorgeladen) und `resolveMany(iterable $finances): array<int, ResolvedGrantItem>` (Schlüssel = Finance-ID). `ResolvedGrantItem` (readonly): `state` ∈ `'own'|'group'|'none'|'ambiguous'`, `?GrantItem $item`, `list<int> $projectIds` (IDs der Förderprojekte über die Gruppen).
- Regeln exakt nach Spec „Posten einer Buchung“: Projektgruppen bei Schritt 2 übergangen; ausgeblendete Posten wirksam.

- [x] **Step 1: Tests schreiben** – je ein Test: eigener Posten schlägt Gruppe (`own`); eine Gruppe mit Posten (`group`); zwei Gruppen gleicher Posten (`group`); zwei Gruppen verschiedene Posten (`ambiguous`); keine (`none`); Projektgruppe mit Posten X + Gruppe mit Y → `group`/Y, `projectIds` enthält das Projekt; ausgeblendeter Posten an Gruppe → `group` mit diesem Posten (RF5).
- [x] **Step 2: Rot sehen** – `--filter GrantItemResolver` → FAIL.
- [x] **Step 3: Umsetzen.**
- [x] **Step 4: Grün** – gleicher Filter → PASS.
- [x] **Step 5: Commit** `feat(grants): Posten einer Ausgabe aus Gruppe oder Buchung`

### Task 4: Einstellungsseite Posten und Gruppen-Zuordnung

**Files:**
- Create: `src/Controllers/GrantItemController.php`, `src/Queries/GrantQuery.php`, `src/Persistence/GrantPersistence.php`, `templates/grants/items.twig`
- Modify: `src/Routes.php`, `src/Dependencies.php`, `templates/settings/index.twig` (Verweis, nur mit Modul + Recht), `templates/grants/index.twig` (Verweis)
- Test: `tests/Feature/Grants/GrantItemSettingsFeatureTest.php`

**Interfaces:**
- Produces: Routen (Gate `requiresGrantManagement`): `GET /grants/items`, `POST /grants/items`, `POST /grants/items/{id}/update` (Name, aktiv), `POST /grants/items/{id}/move` (`direction=up|down`), `POST /grants/items/{id}/delete`, `POST /grants/groups/{id}/item` (`grant_item_id` oder leer).
- `GrantQuery::items(bool $activeOnly = false)`, `::groupsWithItems()`, `::isItemInUse(int $id): bool` (Buchung, Gruppe oder Kostenplan-Zeile).
- `GrantPersistence::createItem/updateItem/moveItem/deleteItem/assignGroupItem` – `deleteItem` wirft `GrantItemInUseException`, wenn in Verwendung; `assignGroupItem` weist ab, wenn die Gruppe Projektgruppe ist oder der Posten ausgeblendet.
- Darstellung nach Vorbild `templates/settings/event_types.twig`; Hilfe-Knopf entfällt (kein Hilfethema).

- [x] **Step 1: Tests schreiben** – anlegen; doppelter Name abgewiesen mit Meldung; umbenennen; ausblenden entfernt aus `items(true)`; löschen unbenutzt ok; löschen verweigert je Verwendungsart (Buchung, Gruppe, Kostenplan) mit Meldung; verschieben tauscht Reihenfolge; Gruppe zuordnen/leeren; Projektgruppe zuordnen → abgewiesen; ausgeblendeten Posten zuordnen → abgewiesen; ohne Recht 403.
  Notiz: „ohne Recht 403“ ist über die bestehende Gate-Prüfung der Routengruppe abgedeckt; der Test belegt, dass alle neuen Routen in dieser Gruppe stehen.
- [x] **Step 2: Rot sehen** – `--filter GrantItemSettings` → FAIL.
- [x] **Step 3: Umsetzen.**
- [x] **Step 4: Grün** – `--filter "GrantItemSettings|ControllerDataAccess"` → PASS; `ddev composer twigcs`.
- [x] **Step 5: Commit** `feat(grants): Posten-Liste und Gruppen-Zuordnung in den Einstellungen`

### Task 5: Posten an der Buchung

**Files:**
- Modify: `src/Services/FinanceBookingService.php`, `src/Controllers/FinanceController.php`, `src/Routes.php`, `templates/finances/index.twig` (Dialogfeld, Spalte „Posten“ mit `data-filter="choice"`, Stapelleiste), `public/js/finance-bulk-groups.js` (Posten-Aktionen; Gruppen-Aktionen nur mit `can_manage_finances`), Buchungsdialog-JS (Anzeige „aus der Gruppe: …“ bei Gruppenwechsel; Zuordnung Gruppe→Posten als `data-`Attribut), `src/Services/FinanceJournalService.php` falls nötig
- Create: `src/Services/FinanceBulkGrantItemResult.php`
- Test: `tests/Feature/Grants/FinanceGrantItemFeatureTest.php`

**Interfaces:**
- Consumes: `GrantPolicy::canAssignItem`, `GrantItemResolver`.
- Produces: `FinanceBookingService::setGrantItem(list<int> $financeIds, ?int $grantItemId, ?int $actorId): FinanceBulkGrantItemResult` (Felder `changed`, `unchanged`, `skippedIncome`, `skippedReversal`); ändert nur `grant_item_id`, **ohne** Sperrzeitraum-Prüfung, je Änderung `recordUpdate` mit Postennamen vorher/nachher; nur aktive Posten oder `null`.
- `save()` nimmt `grant_item_id` an (nur Ausgaben, nur mit `can_manage_finances`, bestehender Weg). `reverse()` kopiert `grant_item_id`.
- Route `POST /finances/bulk-grant-item` (Felder `finance_ids[]`, `grant_item_id`), nur mit Modul `grants`; eigene Middleware-Prüfung über `GrantPolicy::canAssignItem` (403 sonst). Wird außerhalb der `requiresFinanceManagement`-Gruppe registriert.

- [x] **Step 1: Tests schreiben** – setzen und zurücksetzen; Einnahme übersprungen und gezählt; Storno-Paar übersprungen und gezählt; Buchung im gesperrten Zeitraum → geändert, Journal-Eintrag vorhanden; ausgeblendeter Posten → abgewiesen; Storno übernimmt Posten; Rechte (RF2): manage → 200, read+grants → 200 auf `bulk-grant-item` **und** 403 auf `/finances/save` und `/finances/bulk-groups`, nur grants → 403, nur read → 403; ohne Modul → 404; Kassabuch-Liste zeigt Spalte „Posten“ nur mit Modul.
- [x] **Step 2: Rot sehen** – `--filter FinanceGrantItem` → FAIL.
- [x] **Step 3: Umsetzen.**
- [x] **Step 4: Grün** – `--filter "FinanceGrantItem|FinanceBulk|FinanceBooking|FinanceJournal"` → PASS; Sichtprüfung des Kassabuchs headless (Dialog, Spalte, Stapelleiste für beide Rechte-Kombinationen), Screenshots danach löschen.
- [x] **Step 5: Commit** `feat(grants): Posten an der Buchung setzen`

### Task 6: Förderübersicht laufende Kosten

**Files:**
- Create: `src/Services/Grants/GrantOverviewService.php`, `src/Services/Grants/GrantOverview.php` (Ergebnis-Objekt), `src/Controllers/GrantController.php`, `templates/grants/index.twig`, `templates/grants/_hint.twig`, Druck-CSS in `public/css/style.css`
- Modify: `src/Routes.php`, `src/Dependencies.php`
- Test: `tests/Feature/Grants/GrantOverviewServiceTest.php`, `tests/Feature/Grants/GrantOverviewPageFeatureTest.php`

**Interfaces:**
- Consumes: `GrantItemResolver`, `GrantPolicy::canAssignItem`, `POST /finances/bulk-grant-item` (Auswahl je Zeile in der Hinweisliste, mit Rücksprung auf die Übersicht).
- Produces: `GrantOverviewService::runningCosts(CarbonImmutable $from, CarbonImmutable $to, array<int,int> $sharePercentByItemId): GrantOverview` – Zeilen je Posten (`item`, `gross`, `sharePercent`, `credited`, `finances`), `total` (Summe der gerundeten `credited`), `withoutItem`/`ambiguous` (Listen + Summen), alles als Dezimal-Strings. `GrantOverview::financeIds(): list<int>` (nur Postenzeilen; für Task 8).
- Route `GET /grants?from=YYYY-MM-DD&to=YYYY-MM-DD&share[<itemId>]=50`; Vorgabe Zeitraum: 1.1.–30.6. des laufenden Jahres; ungültige Daten oder `from > to` → Meldung und Vorgabe; Anteil außerhalb 1–100 → 100.

- [x] **Step 1: Tests schreiben (Dienst)** – Rechnungsdatum-Grenzen inklusive; Zahldatum außerhalb egal; offene Posten zählen, als offen markiert; nur Ausgaben; Storno-Paar raus; Buchung mit Projektgruppe raus, auch mit eigenem Posten (RF1); Anteil 50 % auf 7.200,01 → 3.600,01 und Summe = Summe der gerundeten Zeilen (RF4); `withoutItem`/`ambiguous` nicht in `total` und ohne Anteil; Reihenfolge nach `sort_order`; Posten ohne Beträge fehlen.
- [x] **Step 2: Rot sehen** – `--filter GrantOverviewService` → FAIL.
- [x] **Step 3: Dienst umsetzen**, dann **Seitentests** schreiben (Parameter-Validierung, Hinweisliste mit Auswahl nur bei `canAssignItem`, 403 ohne Recht) und Seite umsetzen.
- [x] **Step 4: Grün** – `--filter "GrantOverview"` → PASS; Sichtprüfung headless Desktop/Mobil und Druckansicht (`page.emulateMedia({media:'print'})`), Screenshots löschen.
- [x] **Step 5: Commit** `feat(grants): Förderübersicht für laufende Kosten`

### Task 7: Förderprojekte mit Kostenplan und Abrechnung

**Files:**
- Create: `src/Controllers/GrantProjectController.php`, `src/Services/Grants/GrantSettlementService.php`, `templates/grants/projects.twig`, `templates/grants/project.twig`
- Modify: `src/Queries/GrantQuery.php`, `src/Persistence/GrantPersistence.php`, `src/Services/AttachmentAccessRegistry.php` (`'grant_project'` → Modul `grants` + `can_manage_grants`), `src/Routes.php`, Speicherplatz-Bezeichnung in `src/Services/Storage/DatabaseUsageProvider.php`
- Test: `tests/Feature/Grants/GrantProjectFeatureTest.php`, `tests/Feature/Grants/GrantSettlementServiceTest.php`

**Interfaces:**
- Consumes: `GrantItemResolver`, Anhang-Upload wie bei Sponsoring (`/sponsors/{id}/attachments`).
- Produces: Routen `GET /grants/projects`, `POST /grants/projects`, `GET /grants/projects/{id}`, `POST /grants/projects/{id}/update`, `POST /grants/projects/{id}/delete`, `POST /grants/projects/{id}/plan` (ganze Plantabelle ersetzen: `items[][grant_item_id|planned_amount|note]`), `POST /grants/projects/{id}/attachments`, `POST /grants/projects/{id}/attachments/{attachment_id}/delete`.
- `GrantSettlementService::settle(GrantProject $project): GrantSettlement` – Zeilen je Posten (`item`, `planned`, `actual`, `invoiceCount`, `finances`), Summen, `withoutItem`/`ambiguous`; alle Ausgaben mit der Projektgruppe ohne Datumsfilter, Storno-Paare raus. `GrantSettlement::financeIds()`.
- Projekt anlegen: Gruppe aus bestehenden Gruppen ohne Projekt und ohne Posten-Zuordnung wählbar (sonst Meldung, Spec „Gruppe → Posten“).

- [x] **Step 1: Tests schreiben** – Anlegen/Ändern/Löschen (löscht Plan und Anhänge, keine Buchungen); Gruppe schon Projekt → abgewiesen; Gruppe mit Posten → abgewiesen; Plan: Betrag < 0 abgewiesen, ausgeblendeter Posten abgewiesen, doppelter Posten erlaubt und in der Abrechnung zusammengefasst; Ist ohne Plan erscheint mit Plan 0; keine Datumsgrenze; Buchung mit zwei Projektgruppen zählt in beiden; Anhang am Projekt mit nur `can_manage_grants` abrufbar, ohne Recht 404; ohne Recht 403.
  Notiz: 403 ohne Recht prüft die Routenwächter-Regel (alle Projektrouten liegen in der Gruppe mit `requiresGrantManagement`, Test `testAllProjectRoutesSitInsideTheGrantGroup`); das 404 folgt aus der Registry (`false`), getestet dort.
- [x] **Step 2: Rot sehen** – `--filter "GrantProject|GrantSettlement"` → FAIL.
- [x] **Step 3: Umsetzen.**
- [x] **Step 4: Grün** – gleicher Filter plus `AttachmentAccessRegistry` → PASS; Sichtprüfung headless, Screenshots löschen.
- [x] **Step 5: Commit** `feat(grants): Förderprojekte mit Kostenplan und Abrechnung`

### Task 8: Rechnungen öffnen und als ZIP herunterladen

**Files:**
- Create: `src/Services/Grants/GrantInvoiceArchiveService.php`
- Modify: `src/Controllers/GrantController.php`, `src/Controllers/GrantProjectController.php`, `src/Routes.php`, `templates/grants/index.twig`, `templates/grants/project.twig`
- Test: `tests/Feature/Grants/GrantInvoiceArchiveFeatureTest.php`

**Interfaces:**
- Consumes: `GrantOverview::financeIds()`, `GrantSettlement::financeIds()`, bestehende Anhang-Auslieferung (Vorschau/Download-Logik aus `AttachmentController` wiederverwenden, nicht kopieren).
- Produces: `GET /grants/invoices/{attachment_id}` (nur Anhänge mit `entity_type='finance'` einer Ausgabe, nicht storniert; sonst 404); `GET /grants/archive?from&to&share[...]` und `GET /grants/projects/{id}/archive`. `GrantInvoiceArchiveService::build(array $rows, bool $withShare): string` (Pfad der temporären ZIP-Datei) – Ordner `NN Postenname/`, Dateien `<laufende Nummer>_<Dateiname>`, Kollisionen `_2`, `_3`; `Aufstellung.csv` (UTF-8 mit BOM, `;`) mit Spalten laut Spec, ohne Anteil-Spalten bei Projekten. Datei wird nach dem Senden gelöscht.

- [x] **Step 1: Tests schreiben** – ZIP-Inhalt (Ordnernamen, Kollision, CSV-Zeilen inkl. Buchung ohne Anhang, Projekt-CSV ohne Anteil-Spalten); Temp-Datei nach Antwort weg; RF3: nur `can_manage_grants` → `/grants/invoices/{id}` 200 für Ausgabe, 404 für Einnahme und für stornierte Buchung, `/attachments/{id}/download` derselben Rechnung 404; ohne Recht 403.
- [x] **Step 2: Rot sehen** – `--filter GrantInvoiceArchive` → FAIL.
- [x] **Step 3: Umsetzen.**
- [x] **Step 4: Grün** – gleicher Filter → PASS.
- [x] **Step 5: Commit** `feat(grants): Rechnungen öffnen und gesammelt herunterladen`

### Task 9: Seed-Daten

**Files:**
- Modify: `src/Services/DevSeedService.php`
- Test: `tests/Feature/Grants/GrantSeedFeatureTest.php`

**Interfaces:**
- Produces: genau die Seed-Inhalte aus der Spec „Seed“; neue Tabellen in `resetSeedData()`, Zähler `grant_projects`, `grant_project_plan_items`, `finance_group_grant_items`, `finance_grant_items` im Bericht; Admin-Rolle mit `can_manage_grants`.

- [x] **Step 1: Test schreiben** (Muster `ProgramSeedFeatureTest`): nach Seed gibt es ein Projekt „Konzertreise Südtirol“ mit ≥ 6 Planzeilen, Buchungen mit seiner Gruppe und Anhängen, mindestens eine Ausgabe `ambiguous` oder `none` aus „Konzert“, Admin hat das Recht.
- [x] **Step 2: Rot sehen** – `--filter GrantSeed` → FAIL.
- [x] **Step 3: Umsetzen** (`/dev-seed-completeness`).
- [x] **Step 4: Grün** – Filter PASS; echter Lauf `BACKUP_DIR=/tmp/seed-backups ddev php bin/dev_seed.php --mode=reset-and-seed --years=3` (BACKUP_DIR umlenken!), Abschlusszeile `dev_seed.completed` mit befüllten Zählern.
- [x] **Step 5: Commit** `feat(grants): Seed-Daten für Förderungen`

### Task 10: E2E-Szenario

**Files:**
- Create: `tests/e2e/scenarios/grants.e2e.test.mjs`, `tests/e2e/steps/grants.mjs`, `tests/e2e/data/grants.mjs`

**Interfaces:**
- Szenario nach `/e2e-scenario`, nur wenn Module `finance` und `grants` aktiv (Laufzeitprüfung): Gruppe „Notenmaterial“ → Posten „Notenkauf“ zuordnen, Ausgabe buchen, Förderübersicht für den Zeitraum zeigt sie unter „Notenkauf“, Anteil 50 % halbiert die Summe; Projekt mit Gruppe und zwei Planzeilen anlegen, Ausgabe mit Projektgruppe buchen, Abrechnung zeigt Plan und Ist.

- [x] **Step 1: Szenario schreiben**, Selektoren gegen die Templates aus Task 4–7.
- [x] **Step 2: Lauf** – `npx playwright test --config tests/e2e/playwright.config.mjs scenarios/grants.e2e.test.mjs` (Host) → passed. Nur dieses Szenario.
- [x] **Step 3: Commit** `test(grants): E2E-Szenario Förderübersicht und Projekt`

### Task 11: Abschluss

- [x] **Step 1:** `ddev composer phpcs` und `ddev composer twigcs` ohne Befund.
- [x] **Step 2:** Review-Subagent über `git diff main...HEAD` mit der Review-Focus-Liste; alle Befunde selbst beheben (Test zuerst), keine Fix-Subagenten.
- [x] **Step 3:** `ddev composer test:parallel` → grün, Zahlen notieren. (7431 Tests, 157312 Assertions)
- [x] **Step 4:** Übergabe an `/git-commit` (Squash nach `main`, nicht pushen); Memory `grants-module-concept` auf „umgesetzt“ setzen.
