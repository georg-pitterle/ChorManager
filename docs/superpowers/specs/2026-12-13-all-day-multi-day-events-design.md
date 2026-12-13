# Ganztägige und mehrtägige Termine – Entwurf

Stand: 2026-12-13

## Wozu

- **Mehrtägig:** Probenwochenenden und Konzertreisen sollen als *ein* Termin über mehrere
  Tage angelegt werden können, statt als mehrere Einzeltermine oder als eintägiger Termin
  mit falschem Ende.
- **Ganztägig:** „Blocker“ – das Datum steht fest, die Uhrzeit noch nicht. Der Termin soll
  schon angelegt werden können und später, wenn die Zeit bekannt ist, durch Bearbeiten
  seine Uhrzeiten bekommen. Zu- und Absagen bleiben dabei erhalten.
- **Terminänderung ohne Mail:** Beim Bearbeiten eines Termins wird meist korrigiert; die
  Benachrichtigung soll dort nicht mehr vorausgewählt sein.

## Ziele

- Ein Termin hat ein Start- und ein Enddatum; Enddatum ist im Formular mit dem
  Startdatum vorbelegt.
- Ein Termin kann als „ganztägig“ markiert werden, dann entfallen die Uhrzeiten.
- Beides kombinierbar (z. B. Konzertreise „ganztägig, Do–So“).
- Überall, wo Termine angezeigt oder verschickt werden, steht bei ganztägigen Terminen
  „ganztägig“ statt Uhrzeiten, bei mehrtägigen der Zeitraum.
- Kalender-Feed (ICS): ganztägige Termine als `VALUE=DATE` mit exklusivem `DTEND`
  (Tag nach dem letzten Tag) – wie bei den Aufgaben-Fristen bereits umgesetzt.
- Bearbeiten-Formular: „Mitglieder benachrichtigen“ standardmäßig **abgewählt**.
  Beim Anlegen bleibt es vorausgewählt.

## Nicht-Ziele

- Anwesenheit pro Tag. Es bleibt **ein** Anwesenheits-Eintrag pro Termin und Mitglied
  (entschieden: Variante A).
- Mehrtägige Serien. Serien dürfen ganztägig sein, aber jeder Serientermin liegt an
  einem einzigen Tag.
- Hilfethema – wird nur auf ausdrückliche Anforderung angepasst (siehe AGENT.md);
  bestehende Hilfe und E2E werden in `/feature-finish` nachgezogen.

## Anti-Ziele

- Ein ganztägiger Termin darf im Kalender nicht als Block 00:00–23:59 erscheinen.
- Bestehende Termine dürfen sich durch die Migration nicht verändern.
- Kein Bruch bei Sortierung, „vergangen/kommend“, Anmeldeschluss oder Auswertungen.

## Ansätze

1. **Gewählt: `starts_at`/`ends_at` bleiben, neue Spalte `is_all_day`.** Ganztägige
   Termine speichern `starts_at` = erster Tag 00:00:00, `ends_at` = letzter Tag
   23:59:59. Alle Abfragen und Vergleiche funktionieren unverändert; nur die Darstellung
   muss das Kennzeichen beachten. Mehrtägig heißt schlicht: `ends_at` liegt an einem
   späteren Tag als `starts_at`.
2. Verworfen: Uhrzeiten nullable machen. Jede der ~15 Stellen, die mit `starts_at`/
   `ends_at` rechnen, müsste fehlende Zeiten behandeln – viel Risiko, kein Gewinn.
3. Verworfen: Datum und Uhrzeit in getrennten Spalten. Großer Umbau aller Abfragen für
   dasselbe Ergebnis.

## Entschieden

- Datenmodell nach Ansatz 1; Migration über Phinx (`is_all_day` TINYINT(1) NOT NULL
  DEFAULT 0), Bestand bleibt `0`.
- Formular (Anlegen in `templates/events/index.twig`, Bearbeiten in
  `templates/events/edit.twig`):
  ```
  Datum von [14.03.2027]  bis [16.03.2027]   ☐ ganztägig
  Beginn    [18:00]       Ende [14:00]        ← ausgeblendet bei „ganztägig“
  ```
  Neues Feld `ends_on` (Enddatum). Validierung: Ende darf nicht vor Beginn liegen;
  bei gleichem Tag und nicht ganztägig muss die Endzeit nach der Beginnzeit liegen.
  Bei „ganztägig“ werden Uhrzeiten nicht verlangt und ignoriert.
- Serien: „ganztägig“ erlaubt, Enddatum = Startdatum erzwungen (Feld bei Serie
  ausgeblendet bzw. serverseitig abgewiesen).
- Anmeldeschluss: ohne eigenen Schluss gilt wie bisher `starts_at`, bei ganztägigen
  Terminen also 00:00 des ersten Tags.
- Änderungsmail (`EventController`, Vergleich Beginn/Ende): zeigt Datum und Zeit bzw.
  „ganztägig“, damit auch Datums- und Ganztägig-Wechsel sichtbar sind.
- Darstellung zentral über `EventScheduleFormatter`, damit Liste, Detail, Dashboard,
  Mails und Newsletter-Platzhalter dieselbe Formulierung nutzen.
- Seed-Daten: mindestens ein ganztägiger Blocker, ein mehrtägiges Probenwochenende mit
  Uhrzeiten und eine ganztägige mehrtägige Konzertreise.

## Dem Umsetzer überlassen

- Genaue Formulierungen der Anzeige („Sa, 14.03. ganztägig“, „Fr 14.03. 18:00 –
  So 16.03. 14:00“ o. ä.), solange sie überall gleich sind.
- Wie das Ein-/Ausblenden der Zeitfelder im Formular umgesetzt wird (lokales JS, kein CDN).
- Welche Stellen außer den genannten den Formatter noch brauchen – per Suche nach
  `starts_at`/`ends_at`-Formatierungen in `src/` und `templates/` ermitteln.
