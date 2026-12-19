# Paket für das Förderportal – Umsetzungsplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ein zweiter Download „Für das Förderportal“ für laufende Kosten und Förderprojekte: Aufstellung und Belege als zusammengefügte PDF(s) unter 10 MB, Office-Belege als eigene Dateien, Vorab-Prüfung mit Hinweisen.

**Architecture:** Drei Schichten unter `src/Services/Grants/Portal/`: ein **Planer** (rein, nur Metadaten → welche Buchung in welche Datei, Schätzgrößen, Hinweise), ein **Bild-Normalisierer** (GD: verkleinern, PNG→JPEG) und ein **Paketbauer** (Aufstellung + Belege über einen neuen PDF-Assembler auf tc-lib-pdf, ZIP). Die Controller rechnen den Plan für die Vorab-Prüfung beim Rendern mit und bauen das Paket beim Download.

**Tech Stack:** PHP 8 / Slim 4 / Eloquent / Twig, tc-lib-pdf (inkl. `Import\Importer`), GD, ZipArchive, PHPUnit, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-19-grant-portal-package-design.md` (ergänzt `2026-12-16-grants-overview-design.md`)

## Global Constraints

- Portalgrenzen als je eine Konstante in `PortalLimits`: `MAX_FILE_BYTES = 10 * 1024 * 1024`, `SPLIT_BYTES = 9_961_472` (9,5 MB), `MAX_FILES = 6`, erlaubte Endungen `pdf, jpg, jpeg, doc, docx, xls, xlsx`.
- Grenze 6 ist **Warnung, keine Sperre**; der Download ist immer möglich.
- Bilder: lange Seite höchstens `2000` px, JPEG-Qualität `80`, nur GD (Produktion hat kein Imagick).
- Belege bleiben **unverändert** (kein Stempel, keine Trennseite); die Aufstellung nennt je Rechnung Datei und Seiten („Teil 1, S. 7–8“; bei nur einer Datei „S. 7–8“).
- Einheit der Aufteilung ist die **Buchung**: ihre PDF-/Bildanhänge bleiben in derselben Datei, Office-Anhänge gehen als eigene Dateien.
- Zahlen der Aufstellung identisch mit Übersicht/Abrechnung (`DecimalCents`, gleiche Rundung, gleiche Zeilen wie `GrantInvoiceArchiveService`).
- Gleiche Rechte und Belegauswahl wie das bestehende ZIP (Route-Gruppe `/grants`, `requiresGrantManagement`; Zeilen aus `GrantOverviewService`/`GrantSettlementService`).
- Download synchron; Quellen nacheinander öffnen und freigeben. Produktion: 120 s, 512 MB.
- Dateinamen im ZIP über `GrantInvoiceArchiveService::safeName`-Regeln (Windows-tauglich); Office-Dateien `<lfd. Nr.>_<Originalname>`.
- Logging: `grant.portal_package.built` (info, Dateien/Bytes/Dauer), `grant.portal_package.skipped_attachment` (warning, attachment_id + Grund, kein Dateiname), `grant.portal_package.oversize_retry` (info).
- Deutsch mit echten Umlauten in UI, Kommentaren, Commits; Bezeichner englisch. TDD, Seed, phpcs/twigcs wie AGENT.md.

## Review Focus

1. Beschädigte, verschlüsselte oder vom Importer nicht lesbare PDF → wird übersprungen und gemeldet, das Paket entsteht trotzdem (RF1, Task 3).
2. Eine Buchung, die allein größer als 10 MB ist → eigene Datei plus Hinweis; sie sprengt nicht die Aufteilung der übrigen (RF2, Task 2).
3. Echte PDF-Größe weicht von der Schätzung ab und überschreitet 10 MB → ein zweiter Bau mit kleinerer Teilungsgrenze, nie eine Datei über 10 MB ohne Hinweis (RF3, Task 4).
4. Seitenangaben der Aufstellung stimmen mit der tatsächlichen Lage der Belege überein, auch über mehrere Teile (RF4, Task 4).
5. Bild im Hochformat, mit EXIF-Drehung oder als PNG mit Transparenz → lesbare, richtig gedrehte Seite (RF5, Task 1).

---

### Task 1: PDF-Assembler und Bild-Normalisierer (Spike)

Der Importer von tc-lib-pdf ist neu (seit 2026-05) und im Projekt unbenutzt. Dieser Task klärt, ob er trägt.

**Files:**
- Create: `src/Services/Pdf/PdfAssembler.php` (Interface), `src/Services/Pdf/TcLibPdfAssembler.php`, `src/Services/Pdf/UnreadablePdfException.php`
- Create: `src/Services/Grants/Portal/PortalImageNormalizer.php`, `src/Services/Grants/Portal/NormalizedImage.php`
- Create: `tests/Unit/Services/Pdf/TcLibPdfAssemblerTest.php`, `tests/Unit/Services/Grants/Portal/PortalImageNormalizerTest.php`, Fixtures unter `tests/fixtures/pdf/`
- Modify: `src/Dependencies.php` (Bindung `PdfAssembler` → `TcLibPdfAssembler`, nicht geteilt: je Datei eine neue Instanz über eine Fabrik-Closure)

**Interfaces:**
- Produces: `interface PdfAssembler extends PdfCanvas` mit
  - `appendPdf(string $path): int` – übernimmt alle Seiten in Originalgröße und -drehung, gibt die Seitenzahl zurück; wirft `UnreadablePdfException` (verschlüsselt, kaputt, nicht parsebar)
  - `countPdfPages(string $path): int` – nur zählen, gleiche Ausnahme
  - `appendImagePage(NormalizedImage $image): void` – eine A4-Hochformat-Seite, Bild eingepasst mit Rand
  - `writeTo(string $path): int` – schreibt, gibt Bytes zurück
  - `pageCount(): int` (aus `PdfCanvas`), Seiten der Aufstellung über die `PdfCanvas`-Methoden, **A4 hoch** (anders als `TcLibPdfCanvas`, das quer ist)
- Produces: `PortalImageNormalizer::normalize(string $path, string $mimeType): ?NormalizedImage` – null bei nicht lesbarem Bild; `NormalizedImage { string $path; int $widthPx; int $heightPx; int $bytes }` (Temp-JPEG, Aufrufer löscht); `PortalImageNormalizer::canRead(string $mimeType): bool` (jpeg, png immer; webp/gif nur wenn `imagetypes()` es meldet)

- [x] **Step 1: Fixtures anlegen** – in `tests/fixtures/pdf/`: `plain.pdf` (2 Seiten, mit tc-lib erzeugt), `rotated.pdf` (Seite mit `/Rotate 90`), `objstream.pdf` (PDF 1.5 mit Objekt-/Xref-Strömen), `encrypted.pdf`, `broken.pdf` (abgeschnitten). Wie die Fixtures erzeugt wurden, steht als Kommentar in `tests/fixtures/pdf/README.md` (Werkzeug im ddev-Container oder einmalig mit Skript; erzeugte Dateien werden eingecheckt, keine Netzquelle). Bilder: `tall.jpg` mit EXIF-Orientierung 6, `alpha.png` mit Transparenz, `huge.jpg` 4000×3000.
- [x] **Step 2: Failing tests** – `TcLibPdfAssemblerTest`:
  - `testAppendsAllPagesOfAPlainPdf` → `appendPdf(plain.pdf) === 2`, `pageCount() === 2`, Ergebnis mit `writeTo` lässt sich erneut mit `countPdfPages` lesen (2)
  - `testKeepsRotationOfImportedPages` (RF5-Gegenstück für PDFs)
  - `testReadsPdfWithObjectStreams`
  - `testEncryptedAndBrokenPdfThrowUnreadable` → beide `UnreadablePdfException`, Assembler bleibt benutzbar (danach `appendPdf(plain.pdf)` gelingt)
  - `testSummaryPagesArePortraitA4` (Seitengröße 595.28×841.89 pt)
  - `testFiftyPdfsStayWithinTimeAndMemory` – 50× `plain.pdf` (je ~2 Seiten) in eine Datei, Dauer < 20 s, `memory_get_peak_usage` < 256 MB (Gruppe `slow` nur wenn die Suite sonst > 2 s langsamer wird; sonst normal)
  - `PortalImageNormalizerTest`: `testShrinksLongSideTo2000` (huge.jpg → 2000×1500, Qualität 80, deutlich kleiner), `testAppliesExifOrientation` (tall.jpg → Hochformat, RF5), `testPngBecomesJpegOnWhite` (alpha.png → JPEG, transparente Fläche weiß), `testUnreadableReturnsNull`, `testSmallImageIsNotEnlarged`
- [x] **Step 3: Run → FAIL** `ddev php vendor/bin/phpunit --filter "TcLibPdfAssemblerTest|PortalImageNormalizerTest"`
- [x] **Step 4: Implementieren** – Assembler auf `Com\Tecnick\Pdf\Tcpdf` (`setImportSourceFile`, `getSourcePageCount`, `importPage`, `useImportedPage`; Seite vorher mit der Größe/Drehung des Templates anlegen; nach jeder Quelle Speicher freigeben, soweit die API es erlaubt). Schriften wie `TcLibPdfCanvas` (`K_PATH_FONTS`, `dejavusans`). Normalisierer mit GD inkl. `exif_read_data`-Drehung (nur wenn `exif` geladen ist, sonst ohne Drehung – im Test per `extension_loaded` absichern).
- [x] **Step 5: Run → PASS**, Schärfeprobe: Drehung im Assembler auskommentieren → `testKeepsRotationOfImportedPages` rot.
- [x] **Step 6: Go/No-go** – Fällt einer der Fälle `plain`, `rotated`, `objstream` oder die Laufzeit durch und lässt sich im Rahmen der Bibliothek nicht lösen: **anhalten**, im Ledger festhalten und Georg fragen, ob eine andere Bibliothek (etwa FPDI) dazukommen darf. Verschlüsselt/kaputt dürfen scheitern, solange sie sauber `UnreadablePdfException` werfen.
- [x] **Step 7: Commit** `feat(grants): PDF-Assembler und Bild-Normalisierer für das Förderportal`

  *Notizen zur Umsetzung:* Fixtures liegen unter `tests/Fixtures/` (großes F, wie im Repo); `plain.pdf` kommt aus Ghostscript statt tc-lib, `huge.jpg` entsteht im Test. Quellen gehen per `setImportSourceData` hinein (der Importer hat eine Pfad-Freigabeliste). `exif` fehlte im Produktions-Image und ist im `Dockerfile` ergänzt. Die DI-Bindung des Assemblers kommt mit ihrem ersten Verbraucher in Task 4.

### Task 2: Planer

**Files:**
- Create: `src/Services/Grants/Portal/PortalLimits.php`, `PortalPackagePlanner.php`, `PortalPackagePlan.php`, `PortalPlannedFile.php`, `PortalHint.php`, `PortalBooking.php`
- Test: `tests/Unit/Services/Grants/Portal/PortalPackagePlannerTest.php`

**Interfaces:**
- Consumes: `GrantOverviewRow` / `GrantSettlementRow` (`item`, `finances` mit geladenen `attachments`-Metadaten inkl. `file_size`, `mime_type`, `original_name`)
- Produces:
  - `PortalPackagePlanner::plan(list<GrantOverviewRow|GrantSettlementRow> $rows, int $splitBytes = PortalLimits::SPLIT_BYTES): PortalPackagePlan`
  - `PortalPackagePlan { list<PortalPlannedFile> $files; list<PortalHint> $hints; fileCount(): int; exceedsFileLimit(): bool }`
  - `PortalPlannedFile { string $kind ('pdf'|'office'); list<PortalBooking> $bookings (bei pdf); ?Attachment $attachment (bei office); int $estimatedBytes; bool $oversize }`
  - `PortalBooking { GrantItem $item; Finance $finance; list<Attachment> $pdfParts; int $estimatedBytes }`
  - `PortalHint { string $code; string $message; ?int $runningNumber }` – Codes: `too_many_files`, `oversize_booking`, `unsupported_format`, `no_attachment`

- [x] **Step 1: Failing tests** (Metadaten-Attrappen, keine DB nötig; Attachments als unpersistierte Modelle mit `file_size`/`mime_type`):
  - `testEverythingSmallFitsIntoOnePdf` → 1 Datei `pdf`, Reihenfolge der Buchungen = Reihenfolge der Zeilen und Rechnungen
  - `testSplitsAtBookingBoundaries` → 3 Buchungen à 4 MB bei `splitBytes` 9,5 MB → Dateien [2 Buchungen], [1 Buchung]; keine Buchung über zwei Dateien
  - `testSummaryAllowanceCountsInFirstFile` – Zuschlag `PortalLimits::SUMMARY_ESTIMATE_BYTES` (200 KB) nur in Datei 1
  - `testImagesAreEstimatedAfterShrinking` – JPEG 4 MB wird mit `PortalLimits::IMAGE_ESTIMATE_CAP` (700 KB) geschätzt *(Abweichung vom Entwurf, siehe unten)*
  - `testOfficeAttachmentsBecomeOwnFiles` – Buchung mit PDF + xlsx → PDF-Teil bleibt im Sammel-PDF, xlsx eigene Datei `office`
  - `testBookingLargerThanLimitGetsOwnFileAndHint` (RF2) – 14 MB-PDF → eigene `pdf`-Datei mit `oversize = true`, Hinweis `oversize_booking` mit lfd. Nr.; die übrigen Buchungen bleiben zusammen
  - `testMoreThanSixFilesWarnsButStillPlans` → 7 Dateien, Hinweis `too_many_files`, `exceedsFileLimit()`
  - `testUnsupportedFormatIsSkippedWithHint` – WebP, wenn `PortalImageNormalizer::canRead('image/webp')` false; MIDI/ZIP immer → Hinweis `unsupported_format`
  - `testBookingWithoutAttachmentOnlyHint` → Hinweis `no_attachment`, keine Datei
- [x] **Step 2: Run → FAIL**
- [x] **Step 3: Implementieren** – der Reihe nach auffüllen (Datei voll → nächste), PDF-Schätzung = `file_size`, Bild = `min(file_size, IMAGE_ESTIMATE_CAP)`. Meldetexte deutsch, z. B. „Beleg 214 (scan.pdf) hat 14,0 MB und passt nicht ins Portal (höchstens 10 MB).“, „7 Dateien – das Portal nimmt laut Rückmeldung nur 6.“
- [x] **Step 4: Run → PASS**; Schärfeprobe: Teilungsgrenze im Planer ignorieren → `testSplitsAtBookingBoundaries` rot.
- [x] **Step 5: Commit** `feat(grants): Planer für das Paket ans Förderportal`

*Abweichung vom Entwurf (bewusst):* Der Entwurf schätzt Bilder „aus den Pixelmaßen“. Die Maße stehen nicht in den Metadaten; sie zu lesen hieße, jeden Bildanhang beim Rendern der Seite aus dem Speicher zu öffnen. Stattdessen eine Obergrenze je Bild (700 KB ≈ 2000 px JPEG bei Qualität 80). Die echte Größe prüft ohnehin der Bau (Task 4, RF3).

### Task 3: Aufstellung als PDF-Seiten

**Files:**
- Create: `src/Services/Grants/Portal/PortalSummaryRenderer.php`, `PortalPageRef.php`
- Test: `tests/Unit/Services/Grants/Portal/PortalSummaryRendererTest.php`

**Interfaces:**
- Consumes: `PdfAssembler` (Task 1), `PortalPackagePlan` (Task 2), `TextWrapper`, `DecimalCents`
- Produces:
  - `PortalSummaryRenderer::pageCount(PdfCanvas $measure, string $title, list<rows>, bool $withShare, PortalPackagePlan $plan): int` – wie viele Seiten die Aufstellung braucht (ohne zu zeichnen)
  - `PortalSummaryRenderer::render(PdfAssembler $pdf, string $title, list<rows>, bool $withShare, PortalPackagePlan $plan, array<int, PortalPageRef> $refs): void` – `$refs` je `finance_id`: `PortalPageRef { int $fileNumber; int $firstPage; int $lastPage; int $fileCount }` oder fehlt (kein Beleg / übersprungen → „ohne Beleg“ bzw. „nicht im Paket“)
  - Inhalt: Titel, je Postenzeile Name, Gesamtbetrag, bei `$withShare` Anteil % und angerechnet; darunter Rechnungen (lfd. Nr., Datum, Beschreibung umbrochen, Betrag, Fundstelle); Summen; am Ende „Hinweise zum Paket“ aus `$plan->hints`
- [x] **Step 1: Failing tests** – mit einer Canvas-Attrappe nach dem Muster in `tests/Feature/Pdf/FinanceReportPdfServiceTest.php` (sammelt `text()`-Aufrufe je Seite):
  - `testTotalsMatchTheOverview` – Anteil 50 % auf 7.200,01 € → „3.600,01 €“, Summe = Summe der gerundeten Zeilen (wie RF4 der Förderübersicht)
  - `testPageRefsAreWritten` (RF4) – „Teil 2, S. 3–4“ bei zwei Dateien, „S. 3“ bei einer Datei und einseitigem Beleg
  - `testLongDescriptionsWrapAndBreakPages` – 80 Rechnungen → `pageCount` > 1, Kopf auf jeder Seite wiederholt, `render` zeichnet genau `pageCount` Seiten
  - `testProjectSummaryHasNoShareColumns`
  - `testHintsAreListedAtTheEnd`
- [x] **Step 2: Run → FAIL**; **Step 3: Implementieren** (Layout nach `FinanceReportPdfService`/`FinanceReportPaginator`, A4 hoch); **Step 4: Run → PASS**
- [x] **Step 5: Commit** `feat(grants): Aufstellung für das Paket ans Förderportal`

  *Notiz zur Umsetzung:* `render()` nimmt die Hinweise als `list<PortalHint>` und die Fundstelle je Buchung als fertigen Text (`array<int, string>`); `PortalPageRef::label()` liefert den Seitenteil. Grund: „nicht lesbar“ steht erst beim Bau fest, und die Spalte nennt auch Office-Dateien.

### Task 4: Paketbauer

**Files:**
- Create: `src/Services/Grants/Portal/GrantPortalPackageService.php`
- Modify: `src/Services/Grants/GrantInvoiceArchiveService.php` – `safeName`, `uniqueName`, `copyToTemp` in einen gemeinsamen Helfer `src/Services/Grants/GrantAttachmentFiles.php` ziehen (beide Dienste nutzen ihn; Verhalten des ZIP unverändert, bestehende Tests bleiben grün)
- Modify: `src/Dependencies.php` (Logger-Verdrahtung wie bei den anderen Grants-Diensten: `->constructorParameter('logger', \DI\get(LoggerInterface::class))`)
- Test: `tests/Feature/Grants/GrantPortalPackageServiceTest.php`

**Interfaces:**
- Consumes: Tasks 1–3, `AttachmentStore`
- Produces: `GrantPortalPackageService::build(list<rows> $rows, bool $withShare, string $title): string` – Pfad einer Temp-ZIP (Aufrufer löscht). ZIP-Inhalt: `Rechnungen.pdf` bzw. `Rechnungen 1 von N.pdf`, Office-Dateien `<lfd. Nr.>_<Originalname>`.

- [x] **Step 1: Failing tests** (echte Anhänge über `AttachmentStore`, Fixtures aus Task 1, Transaktion je Test):
  - `testSinglePdfHoldsSummaryAndAllInvoicesInRowOrder` – ZIP hat genau `Rechnungen.pdf`; Seitenzahl = Aufstellung + Summe der Belegseiten
  - `testPageRefsMatchActualPositions` (RF4) – eine Renderer-Attrappe hält die übergebenen `$refs` fest, eine Assembler-Attrappe den Seitenbeginn je angehängtem Beleg; beide stimmen überein (keine PDF-Textsuche). Dafür nimmt der Dienst eine Assembler-Fabrik (`callable(): PdfAssembler`) und den Renderer per Konstruktor
  - `testSplitsIntoPartsNamedOneOfN` – kleine `splitBytes` per Konstruktor-Parameter → `Rechnungen 1 von 2.pdf`, `Rechnungen 2 von 2.pdf`
  - `testOversizeRealResultTriggersOneRebuild` (RF3) – Schätzung zu niedrig (Assembler-Attrappe liefert größere `writeTo`-Bytes) → zweiter Bau mit `splitBytes * MAX_FILE_BYTES / größte Datei * 0,95`, Log `grant.portal_package.oversize_retry`; bleibt es zu groß: Hinweis in der Aufstellung, kein dritter Bau
  - `testUnreadablePdfIsSkippedAndReported` (RF1) – `encrypted.pdf` fehlt im Paket, Aufstellung nennt „nicht im Paket“, Log `skipped_attachment` mit attachment_id
  - `testOfficeFilesAreAddedAsOwnEntries`
  - `testTempFilesAreRemovedAlsoOnFailure` – Assembler wirft mitten im Bau → keine Temp-Dateien übrig, Ausnahme fliegt weiter
- [x] **Step 2: Run → FAIL**
- [x] **Step 3: Implementieren** – Ablauf: Plan → Belege in Temp-Dateien (Bilder normalisiert) → Seiten je Beleg zählen (`countPdfPages`, Bild = 1; nicht lesbar → aus dem Plan nehmen, Hinweis) → Seitenzahl der Aufstellung (`pageCount`) → Refs berechnen → je Datei schreiben (Aufstellung nur in Datei 1) → Größe prüfen (RF3) → ZIP. Quellen nacheinander, Temp-Dateien in `finally`.
- [x] **Step 4: Run → PASS**; Schärfeprobe: Refs um eine Seite verschieben → `testPageRefsMatchActualPositions` rot.
- [x] **Step 5: Commit** `feat(grants): Paket für das Förderportal bauen`

  *Notizen zur Umsetzung:* Statt `callable(): PdfAssembler` gibt es die Schnittstelle `PdfAssemblerFactory` (DI-tauglich, im Test eine mitschreibende Variante). Jeder Bau arbeitet in einem eigenen Verzeichnis `grant-portal-*`, das am Ende ganz verschwindet. Bleibt ein Teil nach dem zweiten Bau zu groß, folgt ein dritter Schreibvorgang mit unveränderter Aufteilung, nur damit der Hinweis in der Aufstellung steht. Die Fundstellen prüft der Test über den mitschreibenden Assembler, nicht über eine Renderer-Attrappe.

### Task 5: Routen, Knopf und Vorab-Prüfung

**Files:**
- Modify: `src/Routes.php` – `GET /grants/portal-package` (gleiche Query wie `/grants/archive`) und `GET /grants/projects/{id}/portal-package`, beide in der Grants-Gruppe
- Modify: `src/Controllers/GrantController.php` (`index` gibt `portal_plan` mit, neue Aktion `portalPackage`), `src/Controllers/GrantProjectController.php` (`detail` gibt `portal_plan` mit, neue Aktion `portalPackage`)
- Create: `templates/grants/_portal_package.twig` (Knopf + Vorab-Prüfung), eingebunden in `templates/grants/index.twig` (neben „Alle Rechnungen herunterladen“) und `templates/grants/project.twig`
- Test: `tests/Feature/Grants/GrantPortalPackageFeatureTest.php`

**Interfaces:**
- Consumes: `PortalPackagePlanner` (Task 2), `GrantPortalPackageService` (Task 4)
- Produces: Dateiname laut Entwurf `Förderportal <TT.MM.JJJJ>–<TT.MM.JJJJ>.zip` bzw. `Förderportal <Projektname>.zip`. Kann `localFile` keinen UTF-8-Namen (`filename*`) liefern, dort nachrüsten und testen; das bestehende ZIP bleibt unverändert

- [x] **Step 1: Failing tests**:
  - `testRoutesSitInsideTheGrantGroup` (wie `testInvoiceAndArchiveRoutesSitInsideTheGrantGroupWhichRejectsWithoutTheRight`)
  - `testOverviewPageShowsPlanSummary` – „1 Datei, etwa 0,4 MB“; bei 7 Dateien der Warnhinweis; Hinweise mit lfd. Nr.
  - `testDownloadReturnsZipWithPdfForRunningCosts` – Content-Type `application/zip`, `Content-Disposition` mit `filename*=UTF-8''F%C3%B6rderportal…`, Temp-Datei danach gelöscht
  - `testProjectDownloadUsesSettlementRows`
  - `testIncomeAndReversalsAreNotInThePackage`
- [x] **Step 2: Run → FAIL**; **Step 3: Implementieren** – Vorab-Prüfung als Bereich unter dem Knopf (aufklappbar, `details`), kein eigener Request; Knopf `btn-outline-primary`, ohne Icon-Pflicht; Texte deutsch.
- [x] **Step 4: Run → PASS**; `ddev composer twigcs`
- [x] **Step 5: Sichtprüfung fensterlos** (Desktop und 390 px) der Seite `/grants` und eines Projekts; Download einmal im Container bauen und die PDF mit pdf.js auf Seitenzahl prüfen. Screenshots danach löschen.
- [x] **Step 6: Commit** `feat(grants): Download „Für das Förderportal“ mit Vorab-Prüfung`

  *Notizen zur Umsetzung:* Die Tests stehen im bestehenden `GrantInvoiceArchiveFeatureTest` (dort sind Controller, Fixtures und der Routen-Wächter schon da) statt in einer neuen Datei. `localFile` lieferte `filename*` bereits. Die Sichtprüfung zeigte 53 einzelne Zeilen „hat keinen Beleg“ – sie sind jetzt ein Hinweis mit allen Nummern; Hinweise beginnen mit „Nr.“ statt „Beleg“.

### Task 6: Seed

**Files:**
- Modify: `src/Services/DevSeedService.php`, ggf. `src/Services/DevSeedAttachmentFixtures.php` (großes JPEG ~3 MB aus `assets/seed/` oder erzeugt; ein `xlsx`)
- Test: `tests/Feature/Grants/GrantSeedFeatureTest.php`

- [x] **Step 1: Failing test** – die Seed-Rechnungen der laufenden Kosten enthalten mindestens ein Bild über 2 MB und einen Office-Beleg (Konstante prüfen wie die bestehenden Seed-Tests)
- [x] **Step 2: Run → FAIL**; **Step 3: Implementieren**; **Step 4: Run → PASS**
- [x] **Step 5: Seed-Lauf gegen `db_test_e2e`** mit umgelenktem `BACKUP_DIR` (`DB_DATABASE=db_test_e2e BACKUP_DIR=/tmp/seedbk php bin/dev_seed.php --mode=reset-and-seed --years=3`), Zähler prüfen
- [x] **Step 6: Commit** `feat(grants): Seed-Belege für das Paket ans Förderportal`

### Task 7: E2E

**Files:**
- Modify: `tests/e2e/scenarios/grants.e2e.test.mjs`, `tests/e2e/steps/grants.mjs`

- [x] **Step 1:** Baustein `downloadPortalPackage(page)` (Download abwarten, ZIP-Einträge lesen); im bestehenden Szenario nach der Übersicht: ZIP enthält `Rechnungen.pdf`; im Projektteil ebenso
- [x] **Step 2:** Nur dieses Szenario laufen lassen: `npx playwright test --config tests/e2e/playwright.config.mjs scenarios/grants.e2e.test.mjs` → passed
- [x] **Step 3: Commit** `test(grants): E2E für das Paket ans Förderportal`

### Task 8: Abschluss

- [x] **Step 1:** `ddev composer phpcs` und `ddev composer twigcs` ohne Befund
- [x] **Step 2:** Review-Subagent über `git diff main...HEAD` mit der Review-Focus-Liste; Befunde selbst beheben (Test zuerst), keine Fix-Subagenten
- [x] **Step 3:** `git fetch origin` (beim ersten Mal ggf. auf Georgs Freischaltung warten), `ddev composer test:parallel` → grün, Zahlen notieren
- [x] **Step 4:** Übergabe an `/git-commit` (Squash nach `main`, nicht pushen)
