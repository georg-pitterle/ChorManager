# Offline üben – Umsetzungsplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Mitglieder speichern das Probenmaterial eines Projekts in der PWA und können ohne Netz Noten ansehen sowie Übe-Audio und MIDI abspielen.

**Architecture:** Der Server liefert eine Dateiliste (`/downloads/offline-manifest`) und eine datenfreie Seite (`/offline`). Ein gemeinsamer Baustein `offline-store.js` verwaltet Dateien und Verzeichnis im Cache-Speicher; „Probenmaterial“, Offline-Seite und Service Worker nutzen ihn. Geschrieben wird nur von der Seite, der Service Worker liest und löscht.

**Tech Stack:** PHP 8.5, Slim 4, Eloquent, Twig, Bootstrap 5, Vanilla-JS ohne Build, Cache Storage, Service Worker, node:test, PHPUnit. Keine neue Abhängigkeit, keine Migration.

**Spec:** `docs/superpowers/specs/2026-12-25-offline-practice-design.md`

## Global Constraints

- Bezeichner englisch; Oberfläche, Kommentare und Testbeschreibungen deutsch mit echten Umlauten.
- Kein Inline-JS oder Inline-CSS in Templates, keine externen Laufzeit-Ressourcen, CSP unverändert.
- Neue Controller-Lesezugriffe gehören in `src/Queries`; `KNOWN_DIRECT_READS` in `tests/Unit/Controllers/ControllerDataAccessTest.php` wird nachgezogen.
- Ein Projekt gilt erst nach der letzten Datei als vollständig. Geladen wird nur auf Knopfdruck.
- Mit Netz kommt jede Seite frisch vom Server; Fehlerantworten des Servers ersetzt der Service Worker nie.
- Im Cache liegen weder CSRF-Token noch Personendaten noch WebDAV-Zugangswörter. Ausnahme: die Benutzerkennung (Zahl) im Verzeichnis.
- Texte aus der Dateiliste kommen nur per `textContent`/`setAttribute` ins DOM, nie per `innerHTML`.
- Gestaltung über vorhandene Tokens und `.downloads-*`-Klassen; Klickziele am Handy ≥ 44 px; Status über `role="status"`.
- Gearbeitet wird auf `feature/offline-practice`. Jeder Task endet mit einem lokalen Commit nach `/git-commit`, die Checkboxen im selben Commit. Kein Push.
- Tests gefiltert (`ddev php vendor/bin/phpunit --filter …`, `node --test tests/js/<datei>`), die volle Suite einmal in Task 7. Die E2E-Suite läuft nur auf Nachfrage.

## Review Focus

1. Abmelden in einem Tab, während ein anderer noch lädt – danach liegt nichts mehr auf dem Gerät. → Task 3, `Löschen während des Ladens gewinnt`.
2. Die Sitzung läuft mitten im Laden ab – die Anmeldeseite darf nicht als Notenblatt gespeichert werden. → Task 3, `Umleitung auf die Anmeldung …`.
3. Ein Lied steht in zwei Projekten, eines wird entfernt – das andere spielt weiter. → Task 3, `Geteilte Datei bleibt …`.
4. iOS räumt einzelne Dateien weg – das Projekt erscheint als unvollständig statt mit stummen Abspielern. → Task 3, `Fehlende Datei macht …`.
5. Eine HTML- oder SVG-Datei unter „Weitere Dateien“ darf offline nicht im Browser ausgeführt werden (online antwortet die Vorschau mit 415). → Task 3, `Nicht darstellbarer Typ …`.

## Dateien

| Datei | Aufgabe |
|---|---|
| `src/Queries/RehearsalMaterialQuery.php` (neu) | Projekte mit Liedern und Dateien einer Person |
| `src/Services/OfflineManifestBuilder.php` (neu) | Dateiliste als Array |
| `src/Util/AssetPath.php` (neu) | Versionierte Asset-Adresse, bisher Closure in `Dependencies.php` |
| `src/Services/OfflineShellAssets.php` (neu) | Adressen und Version der Offline-Oberfläche |
| `src/Controllers/OfflineController.php` (neu) | `/offline` und `/downloads/offline-manifest` |
| `templates/offline.twig` (neu) | schlanke Offline-Seite |
| `public/js/offline-store.js` (neu) | Speicherlogik für Seite und Service Worker |
| `public/js/offline-session.js` (neu) | löscht Daten einer anderen Person |
| `public/js/offline-panel.js` (neu) | Bereich auf „Probenmaterial“ |
| `public/js/offline-page.js` (neu) | baut die Offline-Seite auf |
| `public/sw.js`, `public/js/downloads.js` | Abfangen; Abspieler für nachträglich gebautes DOM |

---

### Task 1: Dateiliste vom Server

**Files:**
- Create: `src/Queries/RehearsalMaterialQuery.php`, `src/Services/OfflineManifestBuilder.php`, `src/Controllers/OfflineController.php`
- Modify: `src/Controllers/DownloadController.php`, `src/Routes.php` (neben `/downloads`), `src/Dependencies.php` (nur falls Autowiring nicht reicht), `tests/Unit/Controllers/ControllerDataAccessTest.php`, `tests/Feature/DownloadFeatureTest.php`
- Test: `tests/Feature/OfflineManifestFeatureTest.php`

**Interfaces:**
- `RehearsalMaterialQuery::projectsForUser(int $userId): Collection` – die bisherige Abfrage aus `DownloadController::index()`, unverändert in Rechten und Reihenfolge.
- `RehearsalMaterialQuery::voiceGroupNames(): list<string>`
- `OfflineManifestBuilder::build(int $userId, iterable $projects, array $voiceNames): array`
- `OfflineController::manifest(Request, Response): Response`
- JSON-Form, auf die alle späteren Tasks bauen (`shell` kommt in Task 2 dazu):

```json
{"user_id": 7, "projects": [{"id": 3, "name": "Sommerkonzert", "songs": [
  {"id": 11, "title": "Ave verum", "credits": "Komponist: …", "groups": [
    {"kind": "sheet", "label": "Noten", "files": [
      {"id": 42, "label": "Sopran", "name": "Ave_verum_Sopran.pdf",
       "mime": "application/pdf", "size": 12345, "previewable": true}]}]}]}]}
```

`previewable` kommt aus `AttachmentPreview::isInlineServable()`, die Gruppen aus `RehearsalFileGroups::build()`.

- [x] **Step 1: Failing Tests schreiben**
  - `testManifestListsOnlyOwnProjects` – fremdes Projekt samt Datei fehlt, eigenes ist da.
  - `testManifestGroupsAndLabelsMatchTheDownloadsPage` – jede Datei-ID und jedes Label der Liste steht auch im gerenderten `/downloads`, gleiche Reihenfolge.
  - `testManifestMarksUnservableTypesAsNotPreviewable` – `application/zip` → `false`, `application/pdf` → `true`.
  - `testManifestRequiresLogin` – Anfrage ohne Sitzung durch die App-Routen endet an der Anmeldung, nicht mit JSON.
- [x] **Step 2: Rot sehen** – `ddev php vendor/bin/phpunit --filter OfflineManifestFeatureTest`, erwartet: Klasse oder Route fehlt.
- [x] **Step 3: Query herauslösen**, `DownloadController` darauf umstellen. `testDownloadControllerLoadsSongLinkResources` prüft danach die Query-Datei; Zähler in `KNOWN_DIRECT_READS` senken.
- [x] **Step 4: Builder, Controller und Route** `GET /downloads/offline-manifest` in der geschützten Gruppe umsetzen; JSON über das vorhandene Trait `Concerns/JsonResponses`.
- [x] **Step 5: Grün sehen** – `--filter "OfflineManifest|Download|ControllerDataAccess"`.
- [x] **Step 6: Schärfeprobe** – Bedingung auf `user_id` in der Query entfernen: `testManifestListsOnlyOwnProjects` muss rot werden. Zurücknehmen.
- [x] **Step 7: Commit**

### Task 2: Offline-Seite und Liste ihrer Dateien

**Files:**
- Create: `src/Util/AssetPath.php`, `src/Services/OfflineShellAssets.php`, `templates/offline.twig`, `public/js/offline-page.js` (nur Gerüst, damit die Adresse existiert), `public/js/offline-store.js` (ebenso)
- Modify: `src/Dependencies.php` (`asset_path` nutzt `AssetPath`), `src/Controllers/OfflineController.php`, `src/Routes.php` (öffentlich, neben `/health`)
- Test: `tests/Feature/OfflinePageFeatureTest.php`, `tests/Unit/Services/OfflineShellAssetsTest.php`

**Interfaces:**
- `new AssetPath(string $publicRoot)`, `versioned(string $path): string` – Verhalten wie die bisherige Closure.
- `OfflineShellAssets::urls(): list<string>` und `version(): string`.
- `OfflineController::page(Request, Response): Response`
- Die Dateiliste bekommt `"shell": {"version": "…", "urls": ["/offline", …]}`.
- DOM-Anker in `offline.twig`: `[data-offline-projects]`, `[data-offline-empty]`, `[data-offline-status]`.

- [x] **Step 1: Failing Tests schreiben**
  - `testOfflinePageIsPublicAndCarriesNoSessionData` – mit gesetzter Sitzung gerendert: 200, enthält weder `csrf-token`, `csrf_token`, Name noch E-Mail der Person.
  - `testEveryAssetOfThePageIsPartOfTheShell` – alle `src`/`href` von Skripten, Styles und Bildern aus dem gerenderten HTML stehen wortgleich in `urls()`.
  - `testShellContainsPdfViewerFiles` – `pdf.min.mjs`, `pdf.worker.min.mjs` und jede Datei unter `standard_fonts/`, `wasm/`, `iccs/`; dazu die Bootstrap-Icons-Schrift mit genau der Adresse, die deren CSS anfordert.
  - `testShellVersionChangesWithFileAndAppearance` – andere Änderungszeit, anderer App-Name oder andere Primärfarbe ergeben je eine andere Version; gleiche Eingaben dieselbe.
- [x] **Step 2: Rot sehen** – `--filter "OfflinePage|OfflineShellAssets"`.
- [x] **Step 3: Umsetzen.** `version()` ist ein SHA-256 über Adressen, Änderungszeiten (auch von `offline.twig` und unversionierten Vendor-Dateien), App-Name und Primärfarbe. Die Vorlage erweitert `layout.twig` nicht; sie bindet Bootstrap, `style.css`, `theme.css`, `partials/attachment_preview_modal.twig`, `modal-history.js`, `attachment-preview.js`, `media-player.js`, Tone, Midi, `midi-player.js`, `downloads.js`, `offline-store.js` und `offline-page.js` ein. Texte: Überschrift „Offline üben“, leer „Auf diesem Gerät ist noch nichts gespeichert.“, Knopf „Erneut verbinden“ nach `/dashboard`.
- [x] **Step 4: Grün sehen** – zusätzlich `--filter "Layout|Pwa|TemplateSecurity"` und `ddev composer twigcs`.
- [x] **Step 5: Commit**

### Task 3: Speicherlogik `offline-store.js`

**Files:**
- Modify: `public/js/offline-store.js`
- Test: `tests/js/offline-store.test.mjs` (mit nachgebautem `caches` und `fetch` im Test)

**Interfaces:** UMD wie `push-target.js`, global `ChorOffline`.
- `parseRange(header, size)` → `null` | `{start, end}` | `'unsatisfiable'`
- `sizesByKind(project)` → `{sheet: 123, audio: 456, …}`
- `createOfflineStore({ caches, fetch, storage, locks })` mit:
  - `readIndex()` → Verzeichnis oder `null`
  - `saveProject({ manifest, projectId, kinds, onProgress, signal })` – `onProgress({done, total})`
  - `removeProject(projectId)`, `sync(manifest)`, `verify()`
  - `projectState(projectId)` → `{status: 'none'|'partial'|'complete'|'outdated', newFiles, bytes, kinds}`
  - `refreshShell(shell)`, `purge()`, `purgeIfForeign(userId)`
  - `responseFor(attachmentId, action, rangeHeader)` → `Response` oder `null`
- `OfflineError` mit `code`: `quota`, `network`, `session`, `size`, `aborted`, `busy`.

**Festlegungen:**
- Speicher: `chor-offline-index`, `chor-offline-files`, `chor-offline-shell-<version>`. `purge()` löscht alles mit Vorspann `chor-offline-`.
- Verzeichnis: `{userId, shellVersion, projects: {[id]: {id, name, kinds, active, pending}}}`. `active` und `pending` halten die Liederliste. `pending` ist die laufende oder abgebrochene Fassung und wird nach der letzten Datei zu `active`. Ohne `active` ist das Projekt `partial`.
- Dateien liegen unter `/attachments/{id}` mit `Content-Type`, `X-Offline-Name` (kodiert) und `X-Offline-Inline` (`1`/`0` aus `previewable`). Geholt wird `/preview`, sonst `/download`.
- Laden nacheinander, vorhandene Dateien werden übersprungen. Ein Schloss (`navigator.locks`, Name `chor-offline`, `ifAvailable`) verhindert zwei gleichzeitige Läufe; ohne diese Schnittstelle gilt ein Schalter je Seite.
- `sync()` entfernt entzogene Projekte, Lieder und Dateien sofort, übernimmt neue Bezeichnungen und meldet neue Dateien nur als `outdated`.

- [x] **Step 1: Failing Tests schreiben**
  - `Range`: `bytes=0-1` → 0–1; `bytes=5-` → bis Ende; `bytes=-3` → letzte drei; Start hinter dem Ende → `unsatisfiable`; Unsinn → `null`.
  - `Antwort mit Range ist 206 mit Content-Range und genau diesem Ausschnitt`; ohne Range 200; nicht erfüllbar 416.
  - `Projekt ist erst nach der letzten Datei vollständig` – Zustand nach jeder Datei prüfen.
  - `Abbruch lässt das Projekt unvollständig, Fortsetzen lädt nur den Rest` – Zahl der Abrufe prüfen.
  - `Umleitung auf die Anmeldung wird nicht gespeichert` – `redirected: true` → `session`, Cache ohne die Datei.
  - `Falsche Größe wird nicht gespeichert` → `size`; `Schreibfehler QuotaExceededError` → `quota`; geschätzter Platz zu klein → `quota` ohne Abruf.
  - `Aktualisieren lässt den alten Stand nutzbar, bis der neue vollständig ist`.
  - `Geteilte Datei bleibt, solange ein Projekt sie braucht`.
  - `Entzogenes Projekt verschwindet beim Abgleich`; `Neue Datei wird gemeldet, nicht geladen`.
  - `Fehlende Datei macht das Projekt unvollständig` (`verify()`).
  - `Löschen während des Ladens gewinnt` – `purge()` zwischen zwei Dateien: Lauf endet mit `aborted`, kein Speicher bleibt.
  - `Andere Person löscht alles, dieselbe nichts`.
  - `Nicht darstellbarer Typ kommt immer als Download` – auch bei `preview` steht `Content-Disposition: attachment`; jede Antwort trägt `X-Content-Type-Options: nosniff`.
  - `Neue Oberfläche ersetzt die alte erst, wenn sie ganz geladen ist`.
- [x] **Step 2: Rot sehen** – `node --test tests/js/offline-store.test.mjs`.
- [x] **Step 3: Umsetzen.** Vor und nach jedem Schreiben prüft `saveProject`, ob das Verzeichnis noch derselben Person gehört; wenn nicht, löscht es das selbst Geschriebene und endet mit `aborted`.
- [x] **Step 4: Grün sehen.**
- [x] **Step 5: Schärfeprobe** – die Prüfungen auf `redirected`, Größe und Verzeichnis einzeln entfernen; je ein Test muss rot werden.
- [x] **Step 6: Commit**

### Task 4: Service Worker, Abmelden und Personenwechsel

**Files:**
- Modify: `public/sw.js`, `templates/layout.twig`, `tests/Feature/PwaFeatureTest.php`
- Create: `public/js/offline-session.js`
- Test: `tests/js/offline-routing.test.mjs`, `tests/Feature/OfflinePageFeatureTest.php`

**Interfaces:**
- In `offline-store.js`: `classifyRequest({method, mode, url, origin, clientPath})` → `'attachment' | 'logout' | 'navigation' | 'shell-first' | 'shell-fallback' | 'ignore'`
- `layout.twig`: `<body … data-user-id="{{ session.user_id }}">`, nur angemeldet; danach `offline-store.js` und `offline-session.js`.

| Art | Anfrage | Verhalten |
|---|---|---|
| `attachment` | GET `/attachments/{id}/preview` oder `/download` | Gerät, sonst Netz |
| `logout` | POST `/logout` | `waitUntil(purge())`, Anfrage läuft normal weiter |
| `navigation` | übrige GET-Seitenaufrufe | Netz; nur bei Verbindungsfehler die gespeicherte Seite `/offline` |
| `shell-first` | `/css/`, `/js/`, `/vendor/`, `/theme.css`, `/logo`, `/icons/` von `/offline` aus | Gerät, sonst Netz |
| `shell-fallback` | dieselben Pfade von anderen Seiten und pdf.js-Workern | Netz, bei Verbindungsfehler Gerät |
| `ignore` | alles andere, auch fremde Herkunft und `/sw.js` | kein `respondWith` |

- [x] **Step 1: Failing Tests schreiben** – je Tabellenzeile ein Fall; dazu POST auf `/attachments/5/preview` → `ignore` und `/finances/attachments/5/preview` als Abruf → `ignore`. PHP: `testLayoutCarriesUserIdOnlyWhenSignedIn`.
- [x] **Step 2: Rot sehen.**
- [x] **Step 3: Umsetzen.** `sw.js` bindet `offline-store.js` per `importScripts` ein; der Kommentar „Kein Caching“ wird ersetzt. Der Push-Teil bleibt unverändert. Ist keine Offline-Seite gespeichert, bleibt der normale Verbindungsfehler des Browsers. In `PwaFeatureTest` bleibt die Zusicherung gegen `caches.open(` in `sw.js`, begründet damit, dass der Service Worker selbst nichts anlegt.
  > Geändert nach der Sicherheitsprüfung: Die Zeile `logout` der Tabelle entfällt. Gelöscht wird
  > auf das Cookie `offline_purge`, das der Server nach echter Abmeldung setzt
  > (`App\Util\OfflinePurgeSignal`), nicht auf die bloße Anfrage.
- [x] **Step 4: `offline-session.js`** ruft `purgeIfForeign()` mit der Kennung aus dem `body` auf, aber nur, wenn `caches.has('chor-offline-index')` zutrifft.
- [x] **Step 5: Grün sehen** – `node --test tests/js/offline-*.test.mjs tests/js/push-*.test.mjs` und `--filter "Pwa|OfflinePage|Layout"`.
- [x] **Step 6: Commit**

### Task 5: Bereich auf „Probenmaterial“

**Files:**
- Create: `public/js/offline-panel.js`
- Modify: `templates/partials/downloads_project.twig`, `templates/songs/downloads.twig`, `public/css/style.css`, `public/js/install-banner.js`
- Test: `tests/js/offline-panel.test.mjs`, `tests/Feature/DownloadsPageLayoutFeatureTest.php`

**Interfaces:**
- Consumes: `createOfflineStore`, `projectState`, `sizesByKind`, `OfflineError.code`.
- `install-banner.js` gibt `isIos` bisher nur an Tests heraus; es stellt die Funktion zusätzlich als `window.ChorInstallBanner.isIos(userAgent, maxTouchPoints)` bereit, noch vor dem frühen Ende ohne `document` beziehungsweise ohne Leiste.
- `panelView(state)` (rein, exportiert) → `{label, actions, message}`
- DOM: `[data-offline-panel][data-project-id]`, im Template `hidden`; nur für Projekte mit Dateien.

**Texte:**

| Fall | Text |
|---|---|
| lädt | „12 von 48 Dateien“, darunter „Lass diese Seite offen, bis alles geladen ist.“ |
| vollständig | „Offline · 449 MB“ |
| unvollständig | „Nicht vollständig geladen“ |
| veraltet | „3 Dateien geändert“, einzeln „1 Datei geändert“ |
| `quota` | „Auf dem Gerät ist zu wenig Platz. Wähle weniger Dateiarten oder entferne ein anderes Projekt.“ |
| `network`, `size` | „Das Laden wurde unterbrochen. Du kannst es fortsetzen.“ |
| `session` | „Du bist nicht mehr angemeldet. Melde dich neu an und setze das Laden fort.“ |
| `busy` | „Es wird gerade schon ein Projekt geladen.“ |
| Safari-Tab auf iOS | „Öffne zuerst die installierte App. Was du hier speicherst, ist dort nicht verfügbar.“ |

- [x] **Step 1: Failing Tests schreiben** – `panelView` je Zeile der Tabelle samt Aktionen aus der Spec; PHP: Bereich steht verborgen im Projekt mit Dateien und fehlt im Projekt ohne Dateien.
- [x] **Step 2: Rot sehen.**
- [x] **Step 3: Umsetzen.** Ohne `serviceWorker` oder `caches` bleibt der Bereich verborgen. Die Dateiliste wird erst beim Öffnen der Auswahl geholt; beim Seitenaufruf nur, wenn schon etwas gespeichert ist – dann laufen `sync()`, `verify()` und bei neuer Version `refreshShell()`. Vorausgewählt sind `sheet`, `audio`, `midi`, nicht `other`. Reihenfolge beim Speichern: `storage.persist()`, Oberfläche, Dateien. „Entfernen“ fragt nicht nach, weil sich alles neu laden lässt. Der Link „Offline-Seite öffnen“ erscheint, sobald ein Projekt vollständig ist.
- [x] **Step 4: Grün sehen** – dazu `ddev composer twigcs` und `--filter "DownloadsPageLayout|UiSurface"`.
- [x] **Step 5: Commit**

### Task 6: Offline-Seite aufbauen

**Files:**
- Modify: `public/js/offline-page.js`, `public/js/downloads.js`, `public/css/style.css`
- Test: `tests/js/offline-page.test.mjs`

**Interfaces:**
- `downloads.js` stellt `ChorDownloads.wirePlayers(root)` bereit (bisher `wirePlayerFallback` und `wirePlayerToggles` auf `document`); das Verhalten von „Probenmaterial“ bleibt gleich.
- `visibleProjects(index)` (rein, exportiert) → vollständige Projekte mit nichtleeren Liedern und den gewählten Gruppen.

- [x] **Step 1: Failing Tests schreiben** – unvollständige Projekte fehlen; veraltete erscheinen mit dem alten Stand; nicht gespeicherte Dateiarten fehlen; `null` ergibt eine leere Liste.
- [x] **Step 2: Rot sehen.**
- [x] **Step 3: Umsetzen.** Erst `verify()`, dann aufbauen: Klassen und Attribute wie in `downloads_project.twig` (`data-player-toggle`, `audio-player`, `midi-player`, `data-attachment-preview`), Vorschau nur bei darstellbaren Typen, Download immer. Projekte als `details`, das erste offen. Danach `ChorDownloads.wirePlayers()`.
- [x] **Step 4: Grün sehen** – `node --test tests/js/offline-page.test.mjs tests/js/media-player.test.mjs tests/js/midi-player.test.mjs`.
- [x] **Step 5: Commit**

### Task 7: Im Browser prüfen und abschließen

- [x] **Step 1: Headless-Prüfung im ddev-Container** (Chromium und WebKit, Handygröße, Skript im Scratchpad, kein sichtbares Fenster): Seed-Mitglied anmelden, Projekt speichern, Netz trennen, `/dashboard` aufrufen → „Offline üben“; PDF zeigt mindestens eine Seite, Übe-Audio läuft und lässt sich spulen, MIDI startet. Kann eine Engine Service Worker oder Offline-Betrieb headless nicht, wird das berichtet, nicht umgangen.
- [x] **Step 2: Gegenprobe** – wieder online: Dashboard kommt vom Server; Abmelden → `caches.keys()` ohne `chor-offline-`; Laden mittendrin abbrechen und fortsetzen.
- [x] **Step 3: Bildschirmfotos** aller Zustände des Bereichs und der Offline-Seite, hell, 390 px und Desktop, ansehen und Mängel beheben.
- [x] **Step 4: Volle Prüfung** – `ddev composer test:parallel`, `npm run test:js`, `ddev composer phpcs`, `ddev composer twigcs`; alles grün.
- [x] **Step 5: Review** des ganzen Branches durch einen frischen Reviewer, Befunde selbst beheben.
- [x] **Step 6: Offen übergeben** – Prüfliste für ein echtes iPhone: in der installierten App speichern, Flugmodus, Audio abspielen und spulen, Noten öffnen, App neu starten. Bis dahin gilt iOS als nicht geprüft. Hilfethema und E2E-Szenario entstehen nur auf Anforderung.
