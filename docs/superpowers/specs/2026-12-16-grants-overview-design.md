# Förderungen: Förderübersicht und Projekt-Kostenpläne

Stand: 2026-12-16

Abgestimmter Entwurf (für Kassier und Obfrau):
https://claude.ai/artifact/M4xMZccSDePEZaADMWWoMa

## Absicht und Warum

Für Förderanträge beim Chorverband (und ähnlichen Fördergebern) muss heute jemand die
Ausgaben im Kassabuch zusammensuchen, nach den Posten des Förderformulars sortieren,
Summen nachrechnen und die Rechnungen einzeln herunterladen. Die Obfrau füllt das
Formular einmal im Jahr aus (Februar) und kennt die Posten erst beim Ausfüllen.

Ihr Kernbedarf (Rückmeldung vom 15.12.2026): **beim Antrag auf einen Blick die Ausgaben
summiert nach den Posten des Formulars, bei der Abrechnung zusätzlich alle Rechnungen.**

Es gibt zwei Arten von Förderungen:

1. **Laufende Kosten, im Nachhinein** (Chorleitung, Raummiete, Noten, Material): Für einen
   Zeitraum, z. B. das Frühjahrsprojekt Jänner–Juni, werden die Ausgaben je Posten
   eingereicht. Die Förderperiode deckt sich nicht mit dem Geschäftsjahr.
2. **Projekte, im Vorhinein** (Jubiläum, Konzertreise): Vorher wird ein Kostenplan je Posten
   eingereicht, nach dem Projekt wird abgerechnet: Plan gegen tatsächliche Kosten, mit
   Rechnungen.

## Ziele

- Jede Ausgabe hat einen **Posten für Förderungen**, der sich fast immer von selbst aus ihrer
  Gruppe ergibt; der Kassier muss beim Buchen in der Regel nichts zusätzlich tun.
- **Förderübersicht für laufende Kosten:** Zeitraum wählen, Summe je Posten, Rechnungen je
  Posten aufklappbar, Anteil in Prozent je Posten (z. B. 50 % der jährlichen Chorleitung für
  ein halbes Jahr), Drucken/PDF, alle Rechnungen als ZIP herunterladen.
- **Förderprojekte:** Kostenplan je Posten für den Antrag; nach dem Projekt Plan gegen
  tatsächliche Kosten je Posten, Rechnungen als ZIP.
- Die **Liste der Posten** ist in den Einstellungen anpassbar; Startliste ist das
  Online-Formular des Chorverbands Tirol.
- Nichts fehlt unbemerkt: Ausgaben ohne eindeutigen Posten werden in der Übersicht als
  Hinweis gezeigt und lassen sich von dort aus zuordnen.

## Nicht-Ziele

- Kein Ansuchen vorab anlegen, keine Fristen, kein Status-Ablauf (eingereicht, bewilligt,
  ausbezahlt). Möglicher späterer Ausbau.
- Keine Förderhöhe, Quote oder Prognose.
- Keine Einnahmen in der Übersicht, nur Ausgaben.
- Kein Aufteilen einer einzelnen Buchung auf mehrere Posten (kein Splitting).
- Keine Verknüpfung mit den Chor-Projekten von ChorManager (`projects`); ein Förderprojekt
  hängt an einer Kassabuch-Gruppe.
- Kein Hilfethema (nur auf ausdrückliche Anforderung, siehe AGENT.md).
- Kein eigenes Recht nur für die Posten-Liste.

## Anti-Ziele

- Ein zweites Pflichtfeld beim Buchen oder Importieren. Die Entscheidung aus
  `2026-11-22-finance-multiple-groups-design.md` gilt weiter: Anlässe und Projekte sind
  Gruppen, kein eigenes Feld.
- Summen, die still Buchungen verlieren (Ausgabe ohne Posten fällt aus allen Zeilen heraus,
  ohne dass es jemand sieht).
- Summen, die stornierte Buchungen mitzählen.
- Eine Übersicht, deren Zahlen nicht zu den aufgeklappten Rechnungen passen.

## Gewählter Ansatz und verworfene Alternativen

Entschieden von Georg am 16.12.2026: **C, Mischform.**

- **A – zwei neue Felder an der Buchung (Posten, Projekt).** Verworfen: Beim Import aus dem
  Kontoauszug und in der Stapelbearbeitung pflegt das niemand; widerspricht der
  Gruppen-Entscheidung vom November.
- **B – alles über Gruppen, ohne Feld an der Buchung.** Verworfen: Eine Gruppe wie „Konzert“
  enthält Saalmiete, Technik und Werbung, also mehrere Posten; das lässt sich nicht sauber
  über die Gruppe abbilden.
- **C – Mischform (gewählt).** Jede Gruppe kann in den Einstellungen einen Posten haben. Der
  Posten einer Buchung ergibt sich aus ihren Gruppen; nur wo das nicht eindeutig ist oder
  nicht passt, wird er an der Buchung selbst gesetzt (Dialog, Stapelbearbeitung). Ein
  Förderprojekt verweist auf eine Gruppe; alle Ausgaben mit dieser Gruppe gehören dazu.

Ebenfalls verworfen: das **Budget-Modul** als Unterbau für Projekt-Kostenpläne. Es plant
pro Geschäftsjahr und Gruppe (`budget_categories.fiscal_year_start`, `finance_group_id`),
ein Kostenplan plant je Posten und kann über die Jahresgrenze gehen. Der Kostenplan bekommt
eigene Tabellen.

## Fachregeln

### Posten einer Buchung (wirksamer Posten)

Nur für Ausgaben (`finances.type = 'expense'`). In dieser Reihenfolge:

1. Ist an der Buchung ein Posten gesetzt (`finances.grant_item_id`), gilt er.
2. Sonst: Die Gruppen der Buchung, die einen Posten haben, liefern **genau einen**
   verschiedenen Posten → dieser gilt.
3. Sonst ist die Buchung **ohne Posten** (keine Gruppe mit Posten) oder **nicht eindeutig**
   (mehrere verschiedene Posten über ihre Gruppen).

Gruppen, die einem Förderprojekt gehören, werden bei Schritt 2 übergangen (*Entscheidung
Umsetzung*): Sie sagen „wozu“, nicht „wofür“. Ein ausgeblendeter Posten bleibt als Ziel
einer bestehenden Gruppen-Zuordnung oder Buchung wirksam.

Ändert sich die Zuordnung einer Gruppe in den Einstellungen, ändert sich der wirksame
Posten aller Buchungen dieser Gruppe ohne eigenen Posten, auch rückwirkend. Das ist gewollt:
So korrigiert man eine falsche Zuordnung mit einem Handgriff.

Die Berechnung liegt an **einer** Stelle (ein Dienst, z. B. `GrantItemResolver`), die
Übersicht, Projektabrechnung, Hinweis und Buchungsdialog gemeinsam nutzen.

### Welche Buchungen zählen

- Nur Ausgaben.
- Stornierte Buchungen und ihre Gegenbuchungen zählen nicht (wie `BudgetService::computeActual()`:
  `reversal_of_id IS NULL` und kein `reversedBy`).
- **Laufende Kosten:** maßgeblich ist das **Rechnungsdatum** (`invoice_date`) im gewählten
  Zeitraum, beide Grenzen eingeschlossen. Begründung: Gefördert werden Kosten, die im
  Förderzeitraum angefallen sind; das Zahldatum kann später liegen. Offene Posten (ohne
  Zahldatum) zählen mit und sind in der Rechnungsliste als „offen“ markiert.
- **Laufende Kosten ohne Projekte:** Buchungen, die eine Gruppe eines Förderprojekts tragen,
  fallen aus der Übersicht für laufende Kosten heraus. Sie gehören zur Projektabrechnung.
- **Projektabrechnung:** alle Ausgaben mit der Gruppe des Projekts, ohne Datumsfilter.
  Trägt eine Buchung die Gruppen zweier Projekte, zählt sie in beiden (*Entscheidung
  Umsetzung*; selten, und so fehlt sie in keiner Abrechnung). Jede Buchung mit irgendeiner
  Projektgruppe fällt aus den laufenden Kosten, auch mit eigenem Posten.

### Anteil in Prozent

- In der Förderübersicht für laufende Kosten kann je Posten ein Anteil zwischen 1 und 100 %
  gewählt werden (Vorgabe 100 %). Angezeigt werden Gesamtbetrag, Anteil und angerechneter
  Betrag; die Gesamtsumme rechnet mit den angerechneten Beträgen.
- Der Anteil ist Teil der Ansicht (URL-Parameter), nicht gespeichert: Er hängt vom Zeitraum
  ab. Druck/PDF und ZIP zeigen bzw. enthalten dieselbe Auswahl.
- Gerundet wird je Posten kaufmännisch auf Cent; die Gesamtsumme ist die Summe der
  gerundeten Posten (so passen Zeilen und Summe auf dem Ausdruck zusammen).
- In der Projektabrechnung gibt es keinen Anteil; ihre CSV hat die Spalten Anteil und
  angerechnet nicht.
- Auf die Beträge im Hinweis „ohne Posten“ wirkt kein Anteil.

### Posten-Liste

- Felder: Name (Pflicht, eindeutig), Reihenfolge, aktiv.
- Startliste per Migration (Produktvorgabe wie SATB), in dieser Reihenfolge:
  Chorleiterhonorar, Raummiete Proben, Notenkauf, probenrelevantes Material, Instrumente,
  Technik-Equipment, Chorbekleidung, Ausbildung/Workshop, Honorare Mitwirkende,
  Raummiete Konzert, Technik/Beleuchtung, Aufnahmen, Werbung, Gebühren (AKM), Fahrtkosten,
  Nächtigung, Sonstiges.
- Umbenennen wirkt überall sofort (Buchungen verweisen per ID).
- Löschen nur, wenn der Posten nirgends verwendet wird (keine Buchung, keine Gruppe, keine
  Kostenplan-Zeile). Sonst nur **ausblenden**: nicht mehr wählbar und nicht mehr Ziel einer
  neuen Gruppen-Zuordnung, aber in bestehenden Übersichten weiter sichtbar.
- Übersichten zeigen Posten in der eingestellten Reihenfolge, nur Posten mit Beträgen
  (laufende Kosten) bzw. mit Plan oder Ist (Projekt).

### Gruppe → Posten

- Auf derselben Einstellungsseite: Liste aller Kassabuch-Gruppen mit einer Auswahl
  „Posten“ (leer erlaubt).
- Gruppen von Förderprojekten haben keinen Posten: Die Auswahl ist bei ihnen gesperrt, und
  eine Gruppe mit Posten kann nicht Projektgruppe werden, solange die Zuordnung besteht.

### Posten an der Buchung

- Buchungsdialog: Feld „Posten für Förderungen“, nur bei Ausgaben sichtbar. Vorauswahl
  „aus der Gruppe: <Posten>“ bzw. „aus der Gruppe: keiner/nicht eindeutig“; wählbar sind
  „aus der Gruppe“ (= kein eigener Posten, `NULL`) oder ein aktiver Posten. Ändert der
  Nutzer im Dialog die Gruppen, aktualisiert sich der angezeigte Wert „aus der Gruppe“.
- Stapelbearbeitung: zwei neue Aktionen „Posten setzen“ und „Posten auf ‚aus der Gruppe‘
  zurücksetzen“ für markierte Ausgaben; Einnahmen in der Auswahl werden übersprungen und in
  der Rückmeldung gezählt.
- Import: keine Änderung; der Posten ergibt sich aus den Gruppen.
- Kassabuch-Liste: neue Spalte „Posten“ (wirksamer Posten, bei Ausgaben) mit Spaltenfilter
  `data-filter="choice"`, nur wenn das Modul aktiv ist.
- **Sperrzeiträume:** Der Posten ist keine Buchungsangabe im Sinn der Kassenführung (ändert
  weder Betrag, Datum, Konto noch Gruppen). Er darf deshalb **auch in abgeschlossenen
  Zeiträumen** gesetzt werden: Förderperioden überspannen den Jahresabschluss. Jede
  Änderung landet im Finanz-Journal (`FinanceJournalService::recordUpdate`, vorher/nachher
  mit Postennamen).
- Storno: Die Gegenbuchung übernimmt den Posten des Originals (zählt ohnehin nicht).
  Stornierte Buchungen und Gegenbuchungen sind von „Posten setzen“ ausgenommen: im Dialog
  nicht änderbar, in der Stapelbearbeitung übersprungen und in der Rückmeldung gezählt.

### Förderprojekte

- Felder: Name (Pflicht), Gruppe (Pflicht, eine bestehende Kassabuch-Gruppe, je Gruppe
  höchstens ein Projekt), Zeitraum (optional, nur Anzeige), Notiz (optional).
- Kostenplan: Zeilen aus Posten (aktiv), geschätzter Betrag (≥ 0), Notiz (optional). Ein
  Posten darf im Plan mehrfach vorkommen (z. B. zwei Busse); in der Abrechnung werden die
  Zeilen je Posten zusammengefasst.
- Kostenvoranschläge: Anhänge am Projekt über das bestehende Anhang-System
  (`attachments.entity_type`).
- Abrechnung: je Posten Plan, tatsächlich, Anzahl Rechnungen; Summenzeile. Posten mit Ist
  aber ohne Plan erscheinen mit Plan 0. Ausgaben der Projektgruppe ohne eindeutigen Posten
  erscheinen im Hinweis wie in der Übersicht.
- Löschen eines Projekts löscht Plan und Anhänge des Projekts, nie Buchungen.

### Hinweis „ohne Posten“

- Übersicht und Projektabrechnung zeigen oben: „N Ausgaben ohne Posten (Summe X €)“ und
  „N Ausgaben mit mehreren möglichen Posten“, aufklappbar zu einer Liste (Datum,
  Beschreibung, Betrag, Gruppen) mit Verweis auf die Buchung im Kassabuch.
- Diese Beträge sind in keiner Postenzeile enthalten und werden nicht in die Gesamtsumme
  gerechnet; der Hinweis nennt das ausdrücklich.

### Rechnungen herunterladen

- „Alle Rechnungen herunterladen“ liefert ein ZIP mit den Anhängen aller Buchungen, die in
  der aktuellen Ansicht in einer Postenzeile stehen (nicht die aus dem Hinweis).
- Aufbau: ein Ordner je Posten (`01 Chorleiterhonorar/`, nummeriert nach Reihenfolge),
  Dateiname `<laufende Nummer>_<ursprünglicher Dateiname>`; gleiche Namen werden
  durchnummeriert. Dazu eine `Aufstellung.csv` (Posten, laufende Nummer, Rechnungsdatum,
  Beschreibung, Betrag, Anteil, angerechnet, Dateien).
- Buchungen ohne Anhang stehen in der CSV mit leerem Dateifeld; die Ansicht zeigt bei
  Rechnungen ohne Anhang ein Kennzeichen „ohne Beleg“.
- Gebaut über `ZipArchive` in eine temporäre Datei, gestreamt, danach gelöscht.
- Druck/PDF: Druck-Stylesheet der Browserseite (Filter, Knöpfe und Navigation ausgeblendet,
  alle Posten aufgeklappt).

## Rechte, Modul, Navigation

- Neues Modul `grants` über `FEATURE_GRANTS`, nur wirksam mit `FEATURE_FINANCE=true` (Muster
  `budget` in `src/Settings.php`). Ohne Modul: keine Routen, keine Spalte, kein Feld.
- Neues Recht `can_manage_grants`, Label **„Förderungen verwalten“**
  (`templates/roles/index.twig`, `Role::PERMISSIONS`, Migration wie
  `20261103120000_add_can_manage_polls_to_roles`). Es erlaubt: Förderübersicht, Förderprojekte
  samt Kostenplan, Einstellungsseite der Posten und Gruppen-Zuordnung, ZIP-Download.
  Bewusst ohne `IMPLIED_PERMISSIONS`; die Übersicht zeigt die betroffenen Ausgaben samt
  Anhängen auch ohne Finanzrecht, das ist der Zweck des Rechts.
- **Zugriff auf Rechnungen (*Entscheidung Umsetzung*, geringste Rechte):** Der allgemeine
  Anhang-Weg bleibt unverändert; `AttachmentAccessRegistry` gibt `finance`-Anhänge weiter
  nur mit Finanzrecht frei. Wer nur `can_manage_grants` hat, öffnet Rechnungen über einen
  eigenen Weg unter `/grants`, der nur Anhänge von Ausgaben ausliefert, die in einer
  Förderübersicht oder Projektabrechnung stehen können (Ausgabe, nicht storniert); das ZIP
  nutzt dieselbe Prüfung. Die Anhänge der Förderprojekte (Kostenvoranschläge) bekommen
  einen eigenen Eintrag in der Registry für `can_manage_grants`.
- Die Sektion „Finanzen“ der Navigation blendet jeden Eintrag einzeln ein (wie
  „Sponsoring“); „Förderungen“ erscheint dort auch ohne Finanzrecht.
- Den Posten **an einer Buchung** setzen dürfen (Georg, 18.12.2026):
  - wer `can_manage_finances` hat, oder
  - wer die Finanzen mindestens sehen darf (`can_read_finances`) **und** `can_manage_grants`
    hat.
  Die zweite Gruppe darf dabei **nur** den Posten ändern, sonst nichts an der Buchung. Der
  Buchungsdialog bleibt für sie schreibgeschützt; sie setzt den Posten über:
  - die Stapelbearbeitung im Kassabuch, die für sie nur die beiden Posten-Aktionen anbietet
    (keine Gruppen-Aktionen),
  - eine Auswahl „Posten“ je Zeile in der Hinweisliste „ohne Posten / nicht eindeutig“ der
    Förderübersicht und der Projektabrechnung.
  Beide Wege laufen über denselben Schreibweg (`FinanceBookingService`, Journal), der nur
  `grant_item_id` ändert und die Berechtigung serverseitig prüft. Wer nur
  `can_manage_grants` ohne Finanzrecht hat, sieht in der Hinweisliste keine Auswahl.
- Navigation: Eintrag „Förderungen“ im Finanzbereich neben „Budget“, sichtbar mit Modul und
  `can_manage_grants`. Einstieg `/grants` mit zwei Reitern: „Laufende Kosten“ (Übersicht)
  und „Projekte“. Die Einstellungsseite der Posten ist von dort und aus den
  App-Einstellungen verlinkt.

## Datenmodell (Vorschlag, Phinx)

- `grant_items`: id, name (unique), sort_order int, is_active bool.
- `finance_groups.grant_item_id` nullable, FK → `grant_items`, `ON DELETE RESTRICT`.
- `finances.grant_item_id` nullable, FK → `grant_items`, `ON DELETE RESTRICT`.
- `grant_projects`: id, name, finance_group_id (unique, FK, `RESTRICT`), start_date,
  end_date (nullable), notes (nullable).
- `grant_project_plan_items`: id, grant_project_id (FK, `CASCADE`), grant_item_id (FK,
  `RESTRICT`), planned_amount decimal(10,2), note (nullable), sort_order.
- Vorzeichen der FK-Spalten nach `/phinx-migration` (Ziel-`id` unsigned oder signed prüfen).
- `down()`-Schritte mit Zählprüfung nach `/phinx-migration`.

Schichtung nach `instructions/data-access.md`: Lesen über `src/Queries/GrantQuery`
(o. ä.), Schreiben über `src/Persistence/GrantPersistence` bzw. für den Posten an der
Buchung über `FinanceBookingService` (Journal).

## Seed

- Gruppen-Zuordnungen für die vorhandenen Seed-Gruppen (`DevSeedService`, Kostenarten):
  Notenmaterial → Notenkauf, Raummiete → Raummiete Proben, Technik → Technik-Equipment,
  Reise → Fahrtkosten, Sonstiges → Sonstiges. Einnahmen-Gruppen (Mitgliedsbeiträge,
  Förderung) bleiben ohne Posten.
- „Konzert“ bleibt ohne Posten (gemischte Gruppe): einige ihrer Ausgaben mit eigenem Posten
  (Raummiete Konzert, Werbung, Gebühren (AKM)), einige ohne, damit der Hinweis sichtbar wird.
- Ein Förderprojekt „Konzertreise Südtirol“ mit eigener Gruppe, Kostenplan (6–7 Zeilen),
  Buchungen mit Anhängen.
- Admin bekommt `can_manage_grants`.

## Tests (TDD)

- Wirksamer Posten: eigener Posten schlägt Gruppe; eine Gruppe mit Posten; zwei Gruppen,
  gleicher Posten; zwei Gruppen, verschiedene Posten → nicht eindeutig; keine → ohne.
- Übersicht: Rechnungsdatum-Grenzen, nur Ausgaben, Storno-Paare raus, Projektgruppe raus,
  Anteil und Rundung, Summe = Summe der gerundeten Zeilen, Hinweis-Beträge nicht in Summe.
- Projektabrechnung: Plan zusammengefasst je Posten, Ist ohne Plan, keine Datumsgrenze.
- Posten-Liste: Löschen verweigert bei Verwendung (je Verwendungsart), Ausblenden entfernt
  aus Auswahl, nicht aus Übersicht; Name eindeutig.
- Posten an der Buchung: im gesperrten Zeitraum erlaubt und im Journal; nur Ausgaben;
  Stapelbearbeitung überspringt Einnahmen und zählt sie. Rechte: mit `can_manage_finances`
  erlaubt; mit `can_read_finances` + `can_manage_grants` erlaubt, aber Gruppen-Aktionen und
  Buchungsdialog weiter 403; nur `can_manage_grants` oder nur `can_read_finances` → 403.
- Rechte: alle `/grants`-Routen 403 ohne `can_manage_grants`, 404 ohne Modul.
- ZIP: Ordner je Posten, Namenskollision, CSV-Zeilen, Buchung ohne Anhang.
- E2E: ein Szenario (Posten über Gruppe zuordnen, Übersicht mit Anteil, Projekt mit Plan und
  Abrechnung), nur dieses Szenario laufen lassen.

## Dem Umsetzer überlassen

- Genaue Routen- und Klassennamen, Aufteilung auf Controller.
- Darstellung der Zeitraumwahl (zwei Datumsfelder genügen) und der Anteilsauswahl.
- Ob die Postenzeilen in der Übersicht per `<details>` oder per Bootstrap-Collapse aufklappen.
- Reihenfolge-Pflege der Posten (Pfeile oder Zahlenfeld).
