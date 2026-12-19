# Förderungen: Paket für das Förderportal

Stand 19.12.2026 · Ergänzt `2026-12-16-grants-overview-design.md`

## Anlass

Die Förderübersicht liefert die Rechnungen heute als ZIP: ein Ordner je Posten, jede Rechnung als
eigene Datei, dazu `Aufstellung.csv`. Das Online-Ansuchen des Chorverbands nimmt das so nicht an:

- Dateitypen: doc, docx, xls, xlsx, pdf, jpg, jpeg (CSV, PNG, WebP, GIF nicht)
- 10 MB je Datei, ein Dokument je Upload; Tipp des Portals: mehrere Belege zu einem Dokument
  zusammenfassen
- laut Rückmeldung der Verantwortlichen höchstens 6 Dateien je Antrag. Das Formular selbst ist
  hier nicht eindeutig (6 Knöpfe „Datei hochladen“ und 16 weitere „Hochladen“).

Heute fügt die Kassierin die Rechnungen von Hand zu wenigen PDFs zusammen. Das ist genau die
mühsame Zusammensucherei, die das Modul abnehmen soll.

## Ziel

Ein zweiter Download **„Für das Förderportal“** neben dem bestehenden ZIP – für die laufenden
Kosten (`/grants`, gewählter Zeitraum und Anteile) und für die Abrechnung eines Förderprojekts.
Er liefert so wenige Dateien wie möglich, jede höchstens 10 MB, in zulässigen Formaten, und sagt
vorher klar, wenn das nicht gelingt.

**Nicht-Ziele:** kein Hochladen ins Portal, keine Konvertierung von Office-Dateien nach PDF, kein
Ersatz des bestehenden ZIP (es bleibt zum Archivieren und für Nachforderungen einzelner Belege).

**Anti-Ziel:** ein Paket, das stillschweigend gegen die Portalregeln verstößt (zu große Datei,
unzulässiges Format), sodass es erst beim Hochladen scheitert.

## Entscheidungen

Gewählt: **Weg A – zusammengefügte PDFs** (Georg, 19.12.2026). Verworfen: eine PDF je Posten
(laufende Kosten haben oft mehr als 6 Postenzeilen und sprengen damit allein die Grenze) und nur
die Aufstellung als Tabelle (lässt die eigentliche Arbeit liegen).

- **Grenze 6 als Warnung, nicht als Sperre.** Mehr als 6 Dateien werden trotzdem geliefert, die
  Seite weist aber vorher darauf hin. Grund: Das Portal ist bei der Anzahl widersprüchlich.
- **10 MB und 6** stehen je als eine Konstante im Code (Portalregeln können sich ändern).

## Aufbau des Pakets

Ein ZIP (`Förderportal <Zeitraum bzw. Projekt>.zip`) mit:

1. **`Rechnungen.pdf`** – bzw. bei Aufteilung `Rechnungen 1 von 3.pdf`, `… 2 von 3.pdf`, …
   - Erste Seite(n): **Aufstellung** – Titel (Zeitraum bzw. Projekt), je Postenzeile Name,
     Gesamtbetrag, bei laufenden Kosten Anteil und angerechnet, darunter die Rechnungen mit
     laufender Nummer, Rechnungsdatum, Beschreibung, Betrag; Summen wie in der Ansicht. Die Zahlen
     sind dieselben wie in Übersicht/Abrechnung (gleiche Rundung, `DecimalCents`).
   - Danach die Belege in der Reihenfolge der Postenzeilen und Rechnungen, **unverändert** –
     kein Stempel, keine Trennseite. Die Zuordnung leistet die Aufstellung: Sie nennt je Rechnung
     Datei und Seite („Teil 1, S. 7–8“). *(Meine Entscheidung: Ein Stempel kann bei gedrehten
     oder randlosen Scans Inhalt verdecken und verändert einen Beleg; Trennseiten verdoppeln bei
     30 Rechnungen fast die Seitenzahl. Die Seitenzahlen sind bekannt, bevor geschrieben wird –
     der Importer liefert die Seitenzahl je Quelle, Bilder sind eine Seite.)*
   - PDF-Belege werden seitenweise übernommen (`tc-lib-pdf`, `Import\Importer`), JPEG/PNG als
     ganzseitiges Bild eingebettet.
   - Die Aufstellung steht nur in der ersten Datei; Folgedateien beginnen mit einer Kopfzeile
     „Fortsetzung, Teil n von m“.
2. **Office-Belege** (doc, docx, xls, xlsx) unverändert als eigene Dateien, Name
   `<lfd. Nr.>_<Originalname>`. Sie zählen zu den 6.

Das Paket enthält keine CSV.

## Größe

- Bilder größer als nötig werden vor dem Einbetten verkleinert: lange Seite höchstens etwa
  2000 px, JPEG-Qualität etwa 80, mit GD (in Produktion vorhanden; Imagick nur lokal). Das reicht
  für lesbare Rechnungen und bringt ein Handyfoto von 3–5 MB auf einige hundert KB.
- Die PDF wird an **Belegsgrenzen** aufgeteilt, sobald die nächste Datei 10 MB überschreiten
  würde. Ein Beleg wird nie über zwei Dateien zerrissen. **Einheit ist die Buchung:** ihre
  PDF- und Bildanhänge bleiben zusammen in derselben Datei; ihre Office-Anhänge gehen als eigene
  Dateien. *(Meine Entscheidung.)*
- Aufgefüllt wird der Reihe nach (Datei voll → nächste). Es gibt **eine** feste Verkleinerungs-
  stufe, keine Schleife mit schärferer Kompression, um unter 6 Dateien zu kommen: Bei üblichen
  Mengen (Handyfotos nach dem Verkleinern einige hundert KB, Rechnungs-PDFs selten über 1 MB)
  ergibt das 1–3 Dateien; mehr als 6 entstehen praktisch nur durch Office-Belege oder Riesen-
  Scans, und dort hilft Kompression nicht. *(Meine Entscheidung.)*
- Sicherheitsrand: geteilt wird bei etwa 9,5 MB geschätzter Größe; nach dem Schreiben wird die
  tatsächliche Größe geprüft und eine Datei über 10 MB nochmals an der letzten Belegsgrenze
  geteilt.
- Ist ein **einzelner** Beleg (nach dem Verkleinern) allein größer als 10 MB, bekommt er eine
  eigene Datei und die Seite meldet das.

## Vorab-Prüfung und Hinweise

Vor dem Download zeigt ein Dialog (oder ein Bereich unter dem Knopf), was das Paket enthalten
wird: Anzahl Dateien, Größe je Datei, Hinweise. Der Download selbst bleibt immer möglich.

Die Vorab-Prüfung **schätzt nur** und baut nichts: PDF-Anhänge mit ihrer gespeicherten Größe,
Bilder mit der Größe nach dem Verkleinern, berechnet aus den Pixelmaßen (ohne das Bild zu
dekodieren), plus ein fester Zuschlag für die Aufstellung. Sie wird beim Rendern der Seite
mitberechnet, keine eigene Route, kein Cache. Der Download baut das Paket echt; weicht das
Ergebnis von der Schätzung ab (etwa eine Datei mehr), gilt das echte Ergebnis, und die Hinweise
stehen dann in der Aufstellung („Hinweise zum Paket“). *(Meine Entscheidung.)*

Hinweise (deutsch, konkret, mit Beleg-Nummer):

- mehr als 6 Dateien → „7 Dateien – das Portal nimmt laut Rückmeldung nur 6.“ plus Ursache
  (z. B. Office-Belege, die sich nicht einfügen lassen: „als PDF speichern und neu anhängen“)
- ein Beleg größer als 10 MB → „Beleg 214 (scan.pdf) hat 14 MB und passt nicht ins Portal.“
- Beleg in nicht übernehmbarem Format (z. B. WebP, GIF, falls GD es nicht liest; beschädigte
  oder verschlüsselte PDF) → steht nicht im Paket, Hinweis mit Beleg-Nummer und Dateiname
- Buchungen ohne Beleg → in der Aufstellung wie bisher, zusätzlich als Hinweis gelistet

## Rechte und Umfang

Gleiche Route-Gruppe und Rechte wie das bestehende ZIP (`can_manage_grants`, Modul an), gleiche
Auswahl der Belege: nur, was in einer Postenzeile steht (`GrantItemResolver`, Zustand own|group),
keine Stornopaare, keine Einnahmen. Bei laufenden Kosten gelten Zeitraum und Anteile der Ansicht.

## Technisches für den Bau

- Eigener Dienst neben `GrantInvoiceArchiveService` (z. B. `GrantPortalPackageService`), der aus
  denselben Postenzeilen (`GrantOverviewRow`/`GrantSettlementRow`) erst einen **Plan** baut
  (Dateien, Belege je Datei, geschätzte Größen, Hinweise) und dann das ZIP. Der Plan speist auch
  die Vorab-Prüfung.
- Größenschätzung je Beleg nach dem Verkleinern; tatsächliche PDF-Größe nach dem Schreiben
  prüfen, bei Überschreitung neu aufteilen.
- Temp-Dateien wie im bestehenden Dienst über `AttachmentStore`, Aufräumen in `finally`.
- Laufzeit und Speicher: Produktion hat `max_execution_time` 120 s und `memory_limit` 512 MB
  (Dockerfile). Der Download bleibt synchron, kein Hintergrundjob; übliche Mengen (bis ~50
  Belege) müssen deutlich darunter bleiben. Der Importer (`setImportSourceFile`) lädt je Quelle
  die ganze PDF; Quellen werden nacheinander geöffnet und nach dem Übernehmen wieder freigegeben
  (`cleanUp`), nicht alle gleichzeitig gehalten.
- **Erster Bauschritt ist ein Spike** mit dem Importer: der ist neu (seit 2026-05) und im
  Projekt noch unbenutzt. Geprüft werden echte Belegarten – Scan-PDF, PDF mit eingebetteten
  Schriften, gedrehte Seiten, PDF ab Version 1.5 mit Objektströmen, verschlüsselte PDF – samt
  Laufzeit und Speicher für ~50 Belege. Fällt der Spike durch, kommt die Frage nach einer anderen
  Bibliothek (etwa FPDI) zurück an Georg, bevor weitergebaut wird.
- Layout der Aufstellung nach dem Vorbild des Kassabuch-Berichts
  (`src/Services/Pdf/FinanceReportPaginator`, `TextWrapper`, `TcLibPdfCanvas`): A4 hoch,
  Tabellen mit Umbruch langer Beschreibungen, Seitenumbruch mit wiederholtem Kopf.
- Logging mit stabilen Event-Keys (z. B. `grant.portal_package.built`, `…skipped_attachment`).

## Tests (Kernfälle)

- Aufteilung an Belegsgrenzen bei 10 MB; einzelner Beleg > 10 MB eigene Datei + Hinweis
- Office-Belege als eigene Dateien, Zählung und Hinweis ab 7 Dateien
- PNG wird zu JPEG/PDF-Seite, großes Bild wird verkleinert
- Aufstellung: gleiche Summen und Anteile wie die Übersicht (inkl. Rundung)
- kaputte/verschlüsselte PDF wird übersprungen und gemeldet, Paket entsteht trotzdem
- Rechte: ohne `can_manage_grants` kein Zugriff; Einnahmen/Stornos nicht im Paket
- E2E: Download für laufende Kosten und für ein Projekt, ZIP enthält `Rechnungen.pdf`

## Offen für den Bau

- Darstellung der Vorab-Prüfung (Dialog oder Bereich unter dem Knopf)
- Seed: ein großes Bild und ein Office-Beleg unter den Seed-Rechnungen, damit Verkleinern und
  Hinweise im Dev sichtbar sind
