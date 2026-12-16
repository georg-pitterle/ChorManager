# Programmplaner: Ablauf eines Konzerts pro Termin

## Anlass und Zweck

Georg möchte den Ablauf eines Konzerts in ChorManager planen: die Lieder eines Projekts in eine
Reihenfolge bringen, ergänzt um Punkte ohne Lied (Rede, Pause, Umbau, …). Dasselbe Programm
dient in verschiedenen Phasen verschiedenen Leuten:

1. **Chorleitung, Planung:** Reihenfolge entwerfen, umstellen, Gesamtdauer abschätzen.
2. **Grafiker, Programmheft:** bekommt heute nur Titel und Komponist/Arrangeur.
3. **Technik, Konzertabend:** später ein Technical Rider (Licht, Einspieler, Mikrofonierung …).

Die erste Version deckt 1 und 2 ab. Der Rider folgt in einem eigenen späteren Schritt; bis dahin
genügt ein allgemeines Textfeld pro Programmpunkt, in das man auch Technikhinweise schreibt.

## Ziele

- Ein Programm pro Termin, mit festem Projektbezug.
- Programmpunkte ordnen (Ziehen und Hoch/Runter), hinzufügen, bearbeiten, löschen.
- Abgleich mit der Liedliste des Projekts.
- Programm von einem anderen Termin kopieren.
- Gesamtdauer und ungefähre Uhrzeit je Punkt.
- Exporte: Planungs-PDF und Programmheft (PDF und Text zum Kopieren).

## Nicht-Ziele (diese Version)

- Technical Rider mit eigenen Technikfeldern.
- Sichtbarkeit für Mitglieder, Freigabe-Status (Entwurf/freigegeben). Wer das Programm verteilen
  will, legt das PDF in die Dateiablage.
- Felder fürs Programmheft über Titel/Komponist/Arrangeur hinaus (Solisten, Werkeinführung).
  Sie können später als weitere Spalten am Programmpunkt dazukommen.
- Lieder aus der eigenen Bibliothek im Programm, die nicht dem Projekt zugeordnet sind (externe
  Stücke gehen über den Typ „Lied (extern)“).
- Hilfethema (nur auf ausdrückliche Anforderung, siehe AGENT.md).

## Anti-Ziele

- Das Programm darf sich nicht still ändern, weil jemand die Zielgruppe des Termins bearbeitet
  (deshalb fester Projektbezug, siehe unten).
- Die Gesamtdauer darf keine Vollständigkeit vortäuschen, wenn Dauern fehlen.

## Entscheidungen (mit Georg abgestimmt)

- **Ein Programm pro Termin** (nicht pro Projekt): Abläufe dürfen sich zwischen Konzerten
  unterscheiden. Neues Programm entweder leer (wahlweise mit allen Projektliedern) oder als
  Kopie des Programms eines anderen Termins.
- **Fester Projektbezug am Programm.** Ein Termin hängt über seine Zielgruppe
  (`audience_filter_conditions`, Kategorie Projekt) an null, einem oder mehreren Projekten.
  Beim Anlegen ist das Projekt vorausgewählt, wenn die Zielgruppe genau eines enthält, sonst
  wählt man es aus allen Projekten. Danach bleibt es fest; Liedauswahl und Abgleich beziehen
  sich nur darauf.
- **Nur Projektlieder** als Liedpunkte aus der Bibliothek. Ein eigenes Zusatzlied wird zuerst
  dem Projekt zugeordnet.
- **Lied (extern)** für Stücke außerhalb des eigenen Repertoires (Anlass: gemeinsames Konzert mit
  einem anderen Chor, der einige Lieder allein singt). Titel, Komponist, Arrangeur und Dauer
  stehen direkt am Programmpunkt; in der Bibliothek entsteht nichts. Im Programmheft wie ein
  eigenes Lied, vom Abgleich ignoriert, wird mitkopiert.
- **Ausführende** als optionales Feld an jedem Programmpunkt (z. B. „Chor XY“, „beide Chöre“);
  leer = der eigene Chor. Erscheint im Programmheft, wenn gesetzt.
- **Dauer am Lied** in der Repertoire-Verwaltung (neues optionales Feld). Im Planer zeigt ein
  Liedpunkt diese Dauer oder „nicht angegeben“.
- **Programmheft:** nur Titel und Komponist/Arrangeur; je Punkt ein Häkchen „im Programmheft“
  mit Voreinstellung nach Typ (Umbau, Sonstiges aus).
- **Rider später**; jetzt ein allgemeines Textfeld pro Punkt.
- **Kein Zugriff für Mitglieder**, kein Status.

## Ansätze

- **A) Eigenes Modul mit Tabellen `programs` und `program_items`** – gewählt. Sauberer
  Fremdschlüssel zum Lied, Kopieren/Abgleich/Exporte und der spätere Rider bauen darauf auf.
- B) Reihenfolge an `project_song_assignments` – verworfen: gilt pro Projekt, nicht pro Termin.
- C) Programm als JSON am Termin – verworfen: kein Bezug zum Lied, Abgleich und Löschfälle
  müssten von Hand nachgebaut werden.

## Gestaltung

### Modul und Recht

- Feature-Schalter `FEATURE_PROGRAMS` (Standard `false`) unter `settings['modules']['programs']`,
  Muster wie `FEATURE_POLLS`. Routen, Menüpunkt und Terminknopf nur bei aktivem Modul.
- Neues Rollenrecht `can_manage_programs`, Label „Konzertprogramme verwalten“, Gruppe
  „Kommunikation & Planung“ im `RolePermissionCatalog`, `module => 'programs'`. Migration für die
  Spalte in `roles`, Rollenformular in `templates/roles/index.twig`.
- Das Recht erlaubt alles am Modul: ansehen, anlegen, bearbeiten, kopieren, löschen, exportieren.

### Datenmodell

`songs.duration_seconds` – `int unsigned NULL`. Gepflegt im Lied-Formular der Repertoire-
Verwaltung als `m:ss` (Eingabe auch nur Minuten erlaubt); leer = nicht angegeben.

`programs`
- `id`
- `event_id` – NOT NULL, UNIQUE, FK `events` ON DELETE CASCADE (Termin weg → Programm weg).
- `project_id` – NULL, FK `projects` ON DELETE SET NULL (Entscheidung Claude, nach Builder-Check:
  ein gelöschtes Projekt darf Programme nicht still mitlöschen). Ist es leer, zeigt der Planer
  „Projekt gelöscht – bitte neu wählen“ mit Projektauswahl; Abgleich und Liedauswahl pausieren
  bis dahin, bestehende Punkte bleiben unverändert.
- `created_by_user_id` – NULL, FK `users` ON DELETE SET NULL.
- `created_at`, `updated_at`.

`program_items`
- `id`
- `program_id` – NOT NULL, FK `programs` ON DELETE CASCADE.
- `position` – `int unsigned NOT NULL`, lückenlos ab 1 innerhalb eines Programms (beim Speichern
  neu durchnummeriert).
- `type` – `song`, `external_song`, `speech`, `break`, `changeover`, `other` (Anzeige: Lied,
  Lied (extern), Rede/Moderation, Pause, Umbau, Sonstiges). CHECK-Constraint auf bekannte Werte (Muster wie
  `require_known_song_resource_type`).
- `song_id` – NULL, FK `songs` ON DELETE SET NULL. Gesetzt genau bei `type = song`.
- `title` – `varchar(255) NULL`. Pflicht bei freien Punkten und `external_song`; bei Liedpunkten
  der Liedtitel zum Zeitpunkt des Anlegens (Rückfall, siehe unten).
- `composer`, `arranger` – `varchar(255) NULL`. Nur bei `external_song`; bei `song` kommen sie
  aus `songs`.
- `performers` – `varchar(255) NULL`. „Ausführende“, an jedem Typ erlaubt; leer = eigener Chor.
- `duration_seconds` – `int unsigned NULL`. Bei freien Punkten und `external_song`; Liedpunkte
  (`song`) nehmen die Dauer des Lieds.
- `notes` – `text NULL`, allgemeines Textfeld (intern, auch Technikhinweise).
- `show_in_booklet` – `bool NOT NULL`. Häkchen „im Programmheft“ (mit Georg abgestimmt).
  Voreinstellung beim Anlegen nach Typ: Lied, Lied (extern), Rede, Pause an; Umbau, Sonstiges aus. Danach frei
  umstellbar; beim Ändern des Typs eines bestehenden Punkts bleibt der Wert, wie er ist.

Wird ein Lied aus der Bibliothek gelöscht, bleibt der Punkt mit `song_id = NULL` und `type = song`
stehen und zeigt „Lied gelöscht“ als Warnung, damit die Lücke im Ablauf sichtbar bleibt.
Damit die Zeile dann nicht leer ist, zeigt sie den in `title` abgelegten Liedtitel; solange das
Lied existiert, wird immer der aktuelle Titel aus `songs` angezeigt (Entscheidung Claude).

### Oberfläche

- **Einstieg Termin:** Auf `templates/events/detail.twig` ein Knopf „Programm“ (für Rechteinhaber
  bei aktivem Modul). Gibt es noch keins, führt er zum Anlegen.
- **Übersicht „Programme“** im Menü (Bereich bei Repertoire): Tabelle aller Programme mit Termin
  (Datum, Titel), Projekt, Anzahl Punkte, Gesamtdauer; Standard kommende Termine, vergangene
  per Filter.
- **Anlegen** (`/programs/create?event_id=…`): Projekt (vorausgewählt wie oben) und Start:
  „Leer“, „Mit allen Projektliedern“ (alphabetisch nach Titel – Entscheidung Claude, denn Projektlieder haben keine eigene
  Reihenfolge; umsortiert wird danach im Planer) oder
  „Kopie von …“ (Auswahl unter bestehenden Programmen). Beim Kopieren aus einem anderen Projekt
  werden alle Punkte übernommen; Lieder, die nicht im Zielprojekt sind, erscheinen danach in der
  Abgleich-Warnung.
- **Planungsansicht** (`/programs/{id}`):
  ```
  Konzert Innsbruck · Sa 14.03.2027, 19:30 · Projekt „Frühjahr 2027“
  Pos  Beginn  Typ    Titel                         Dauer           Notiz
   ⋮1  19:30   Lied   Abendlied – Rheinberger       3:30            Einsatz vom Klavier
   ⋮2  19:34   Rede   Begrüßung                     2:00
   ⋮3  19:36   Lied   Bohemian Rhapsody – arr. X    nicht angegeben Solo: Anna
   ⋮4  —       Pause  Pause                         20:00
  Gesamt: 1:32 h · 2 Punkte ohne Dauer
  ```
  - Ziehen per SortableJS (lokal vorhanden, `public/js/vendor/sortable.min.js`) plus Hoch/Runter-
    Knöpfe; die Reihenfolge wird per POST gespeichert (Liste der Item-IDs, CSRF wie üblich).
  - Hinzufügen: Liedpunkt (Auswahl aus Projektliedern), Lied (extern) (Titel, Komponist,
    Arrangeur, Dauer) oder freier Punkt (Typ, Titel, Dauer); jeweils mit Ausführende und Notiz.
  - Ausführende erscheinen in der Titelspalte als Zusatz (z. B. „· Chor XY“).
  - Bearbeiten und Löschen je Punkt; das Häkchen „im Programmheft“ ist in der Zeile sichtbar
    (Symbol) und im Bearbeiten umstellbar.
  - **Beginn-Spalte:** ab der Startzeit des Termins aufsummiert. Nach dem ersten Punkt ohne Dauer
    zeigen alle folgenden „—“ (keine geratenen Uhrzeiten). Ganztägige Termine: keine
    Beginn-Spalte.
  - **Abgleich-Hinweis** oben: „n Projektlieder fehlen im Programm“ mit „einzeln hinzufügen“ bzw.
    „alle ans Ende anhängen“; Liedpunkte, deren Lied nicht mehr dem Projekt zugeordnet oder
    gelöscht ist, werden in der Zeile markiert. Dasselbe Lied darf mehrfach im Programm stehen
    (z. B. Zugabe); fehlend heißt „kein einziges Mal enthalten“.
  - Programm löschen (mit Bestätigung).
- **Repertoire:** Dauer-Feld im Lied-Formular; Anzeige in der Liedliste ist dem Builder überlassen.

### Exporte

- **Planungs-PDF:** Kopf (Termin, Datum, Ort, Projekt), Tabelle wie die Planungsansicht inkl.
  Notizen, Gesamtdauer. Über die bestehende PDF-Schicht (`src/Services/Pdf/PdfCanvas`,
  `TcLibPdfCanvas`, Muster `FinanceReportPdfService`).
- **Programmheft-PDF:** nur die Punkte mit Häkchen „im Programmheft“, in Reihenfolge; Liedpunkte (eigen und extern) mit Titel und
  „Komponist“ bzw. „arr. Arrangeur“ (beide, wenn vorhanden); freie Punkte nur mit Titel; bei
  gesetzten Ausführenden eine Zeile dazu; ohne Dauern, Uhrzeiten, Notizen.
- **Programmheft als Text:** derselbe Inhalt als Klartext, ein Punkt pro Zeile, Knopf „Als Text
  kopieren“ (Zwischenablage) in der Planungsansicht.

### Sicherheit, Logging

- Alle Routen hinter `can_manage_programs` und dem Modulschalter; Eingaben validiert (Typ aus
  fester Liste, Lied muss dem Projekt des Programms zugeordnet sein, Item gehört zum Programm).
- Strukturierte Log-Events für Anlegen, Kopieren, Löschen eines Programms
  (`program.created`, `program.copied`, `program.deleted`).

### Seed-Daten

- Dauern an einem Teil der Seed-Lieder (einige bewusst leer).
- Mindestens ein Programm an einem Konzerttermin mit Liedpunkten, zwei externen Liedern eines
  Gastchors (mit Ausführenden), einem Lied „beide Chöre“, Rede, Pause, Umbau, Notizen
  und einem fehlenden Projektlied; ein zweiter Termin ohne Programm zum Kopieren.
- Recht `can_manage_programs` an der passenden Seed-Rolle; `FEATURE_PROGRAMS=true` in der
  Entwicklungsumgebung.

### Tests

Feature-Tests für: Rechte- und Modulsperre, Anlegen (drei Startarten), Projekt-Vorauswahl,
Kopieren, Umsortieren, Validierung (fremdes Lied, fremdes Item, unbekannter Typ, externes Lied ohne Titel), Abgleich (ignoriert externe Lieder),
Löschfälle (Termin löscht Programm; Lied gelöscht → Punkt bleibt mit Warnung; Projekt gelöscht →
Programm bleibt, Projekt neu wählbar), Dauer-Summe und Beginn-Spalte inkl. fehlender Dauern,
Programmheft-Inhalt ohne interne Felder und ohne Punkte ohne Häkchen, Voreinstellung des Häkchens
je Typ. E2E-Szenario nach `/feature-finish`.

## Dem Builder überlassen

- Genaue Routen- und Klassennamen, Aufteilung Controller/Query/Service.
- Layout der PDFs im Rahmen des bestehenden Finanzbericht-Stils.
- Anzeige der Dauer in der Liedliste des Repertoires.
- Ob Hinzufügen/Bearbeiten als Modal oder eigene Seite.
