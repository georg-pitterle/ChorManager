# Programmplaner mit Palette

Entwurf aus `/impeccable shape`, freigegeben am 20.12.2026. Ausgangspunkt ist die Critique
des Programm-Moduls vom selben Tag (`.impeccable/critique/2026-12-20T20-53-56Z__templates-programs.md`,
25/40).

## Warum

Der Planer ist heute eine Sortierliste mit einem Formular am Ende. Neue Punkte landen immer
hinten, jede Zeile trägt fünf Bedienelemente, am Handy ergeben 8 Punkte rund 2300 px, und ein
Prüffehler wirft das ganze Eintragsformular weg. Der Ablauf sieht nicht aus wie ein Konzert:
Die Pause ist eine Zeile wie jede andere, und ob das Programm in den Abend passt, muss man
selbst rechnen.

## Für wen

Wer Programme verwalten darf (`can_manage_programs`). Geplant wird am Laptop, nachgesehen und
kurz korrigiert am Handy oder Tablet. Modus: Operate – bekannte Muster, Präzision statt
Ausdruck, im bestehenden Stil aus `DESIGN.md`.

## Ziele

- Punkte entstehen an der richtigen Stelle, ohne Neuladen: aus einer Palette einfügen, in der
  Zeile fertig bearbeiten.
- Keine Eingabe geht verloren, auch nicht bei einem Fehler oder Netzausfall.
- Der Ablauf liest sich wie ein Konzert: Teile, Pause dazwischen, Ende gegen Terminende.
- Am Handy gleich gut bedienbar wie am Desktop.

## Nicht-Ziele

- Programmliste (`index.twig`) und Anlegen-Seite (`create.twig`) – ihre Befunde aus der
  Critique (leere Liste, Kopierquelle) kommen gesondert.
- Datenmodell, Arten, PDF- und Textausgabe, die Projektwahl bei gelöschtem Projekt.
- Eine Leseansicht ohne Bearbeitungsrecht.

## Anti-Ziele

- Baukasten-Look mit bunten Kacheln je Art.
- Eine Bearbeitungsansicht, in der der Ablauf nicht mehr lesbar ist.
- Ziehen als einzige Möglichkeit, einen Punkt einzufügen (Handy, Tastatur, Screenreader).

## Ansätze

| Weg | Bewertung |
|---|---|
| **A: Palette + Einfügestellen + Bearbeiten in der Zeile mit automatischem Speichern** | gewählt: ein Bedienweg für alle Geräte, Ziehen nur als Abkürzung am Desktop |
| B: Palette, Antippen hängt ans Ende | verworfen: verschiebt die Arbeit nur ins Umsortieren |
| C: Ziehen auch am Handy | verworfen: Daumen verdeckt das Ziel, Ziehen über lange Listen braucht Autoscroll |

Beim Speichern: automatisch beim Verlassen eines Felds (gewählt) statt Formular mit
Speichern-Knopf. In der Palette: Projektlieder einzeln (gewählt) statt nur die Art „Lied“.

## Entscheidungen

### Palette

- Inhalt: die sechs Arten (Lied (extern), Rede/Moderation, Pause, Umbau, Sonstiges; „Lied“
  erscheint nicht als Art, sondern über die Projektlieder) und darunter **„Projektlieder“**:
  die Lieder des Projekts, die noch nicht im Programm stehen, je mit Länge.
- Ein Projektlied aus der Palette ist sofort fertig: Titel, Komponist, Arrangeur und Länge
  kommen aus dem Repertoire. Es verschwindet danach aus der Palette.
- Der bisherige Hinweis „Projektlied fehlt im Programm“ samt „ans Ende anhängen“ entfällt;
  „Alle Projektlieder anhängen“ bleibt als Aktion unter der Liedliste, solange mehr als
  eines fehlt.
- Alle Projektlieder verplant: „Alle Projektlieder im Programm ✓“.
- Ohne Projekt: nur die Arten; an Stelle der Lieder der bestehende Hinweis zur Projektwahl.
- Desktop (≥ 992 px): links neben dem Ablauf, bleibt beim Scrollen stehen.
- Handy und Tablet hochkant: eine Leiste unten „＋ Punkt einfügen“, die die Palette als
  Blatt von unten öffnet.

### Einfügen

- Desktop: aus der Palette an eine Stelle im Ablauf ziehen (SortableJS, Gruppe mit
  `pull: "clone"`).
- Überall, auch am Desktop: Art oder Lied antippen bzw. mit Enter wählen. Dann erscheinen
  zwischen allen Punkten, vor dem ersten und nach dem letzten, Einfügestellen
  „hier einfügen“, dazu „Abbrechen“ (auch Escape). Die Wahl einer Stelle fügt ein.
- Der neue Punkt steht an dieser Stelle und ist **zum Bearbeiten offen**, der Fokus im
  ersten Feld (Titel, bei Rede die Ausführenden).
- Leeres Programm: eine große Ablagefläche „Hierher ziehen oder einen Punkt wählen“.

### Wann ein neuer Punkt gespeichert wird

- Projektlied, Pause, Umbau, Rede/Moderation: sofort beim Einfügen.
- Lied (extern) und Sonstiges: zuerst als Entwurf in der Zeile („noch nicht gespeichert“),
  gespeichert, sobald der Titel ausgefüllt ist und das Feld verlassen wird. Ein Entwurf ohne
  Titel verschwindet mit „Abbrechen“ oder Escape. Grund: das Programmheft braucht für diese
  beiden einen Titel.
- **Titel sind für Pause, Umbau und Rede/Moderation optional.** Ohne Titel zeigt die Zeile die
  Art („Pause“, „Umbau“, „Rede/Moderation“) und dahinter gedämpft die Ausführenden oder den Anfang
  der Notiz. Dieselbe Rückfallregel gilt für PDF und Programmheft-Text.

### Bearbeiten in der Zeile

- Ein Klick auf die Zeile (oder Enter auf ihr) öffnet sie an Ort und Stelle zu den Feldern
  ihrer Art – dieselben Felder wie heute im Formular, nach Art ein- und ausgeblendet.
- Gespeichert wird je Feld beim Verlassen (`change`/`blur`), ohne Neuladen; daneben kurz
  „Gespeichert ✓“. Danach rechnen Zeiten, Teilsummen und Ende neu.
- Fehler: das Feld bekommt `is-invalid` und die Meldung darunter; der getippte Wert bleibt
  stehen. Netzfehler: „Nicht gespeichert – erneut versuchen“ an der Zeile, nichts wird
  verworfen. Die Zeile bleibt offen, bis gespeichert ist.
- Lied-Zeilen können das Lied tauschen (Auswahl der Projektlieder). Die Liedlänge geht nur mit
  `can_manage_song_library` ins Repertoire zurück, mit den bestehenden Regeln
  (`duration_song_id`, `duration_original`).
- In der offenen Zeile außerdem: „nach oben“, „nach unten“ (Tastatur-Ersatz fürs Ziehen),
  „Entfernen“, „Fertig“.
- Es ist immer nur eine Zeile offen; das Öffnen einer anderen schließt die vorige, nachdem
  ihre Felder gespeichert sind.

### Entfernen

- Ohne Rückfrage. Danach 8 Sekunden lang „Entfernt · Rückgängig“. Rückgängig legt den Punkt
  mit denselben Werten an derselben Stelle wieder an.

### Zeile im Ruhezustand

- Links Nummer und Beginnzeit, Mitte: Art als leiser Hinweis in normalem Schriftgewicht und
  der Titel als stärkstes Element, rechts die Dauer. Zweite Zeile gedämpft: Credits,
  Ausführende, Notiz-Anfang, „nicht im Programmheft“, Hinweise wie „Lied gelöscht“.
- Keine Knopfreihe. Ein Griff zum Ziehen (am Handy langes Drücken, wie heute 200 ms).
- Dauer einheitlich: „4:30“ und „20:00“ statt gemischt „4:30 min“/„20 min“; die Spalte trägt
  die Einheit nicht in jeder Zeile.

### Pause als Trenner

- Eine Pause erscheint nicht als Zeile, sondern als Trenner über die volle Breite:
  „Pause · 20 min“, darüber rechtsbündig die Summe des Teils davor („1. Teil · 42 min“).
- Jede Pause schließt einen Teil ab; nach der letzten Pause folgt am Ende die Summe des
  letzten Teils. Ohne Pause keine Teilsummen.
- Fehlt in einem Teil eine Dauer, steht die Teilsumme mit „≈“.
- Die Pause bleibt ein Programmpunkt: ziehbar, bearbeitbar (Dauer, Notiz, Programmheft).

### Kopfzeile des Ablaufs

- „Gesamt 1:12 · Ende ≈ 20:12 · Termin bis 21:00“. Hat der Termin kein Ende oder ist
  ganztägig, entfällt der Vergleich bzw. die Uhrzeiten wie heute.
- Endet das Programm nach dem Terminende: Warnung in `text-warning-emphasis` mit Symbol,
  „Programm endet 12 min nach Terminende“.
- „≈“ bekommt eine sichtbare Erklärung („≈ geschätzt: 1 Punkt ohne Dauer“) statt nur `title`.

### Seitenkopf

- „Programm löschen“ wandert vom Seitenkopf ans Seitenende unter „Ausgabe“, als
  Outline-Danger-Knopf mit der bestehenden Rückfrage.
- Unterzeile des Titels beginnt mit „Programm ·“.

### Ohne JavaScript

- Die Zeilen werden serverseitig gerendert und bleiben lesbar. Ein schlichtes Formular
  „Punkt hinzufügen“ am Ende hängt hinten an (heutiges Verhalten, POST mit Weiterleitung).
  Bearbeiten in der Zeile, Palette und Rückgängig brauchen JavaScript.

## Schnittstellen (Rahmen)

- JSON-Endpunkte unter `/programs/{id}` hinter derselben Rechte-Middleware und CSRF wie heute:
  Punkt anlegen an Position, Punkt ändern, Punkt entfernen. Antworten liefern die gerenderte
  Zeile (dieselbe Twig-Partial wie beim Seitenaufbau) und bei Prüffehlern 422 mit Feld und
  Meldung.
- Bestehende Endpunkte `reorder` und die Formular-Endpunkte bleiben (Fallback, PDFs).
- Zeiten, Teilsummen und Ende rechnet der Browser wie `ProgramTimeline` auf dem Server; beide
  Rechnungen werden gegeneinander getestet.

## Barrierefreiheit

- Alles mit der Tastatur: Palette als Liste von Knöpfen, Einfügestellen als Knöpfe,
  Escape bricht ab, Zeilen per Enter öffnen, „nach oben/unten“ in der offenen Zeile.
- Statusmeldungen (gespeichert, entfernt, Fehler) über eine `role="status"`-Region.
- Klickziele am Handy mindestens 44 px.

## Dem Umsetzenden überlassen

Markup und Klassen, die genaue Gestaltung von Trenner und Einfügestellen im Rahmen von
`DESIGN.md`, die Animation beim Einfügen (ruhig, mit `prefers-reduced-motion`), die
Aufteilung der Endpunkte auf Controller-Methoden.

## Von Claude entschieden (nach Freigabe des Entwurfs bestätigt)

- Pause, Umbau, Rede werden beim Einfügen sofort gespeichert; Lied (extern) und Sonstiges
  erst mit Titel.
- Rückgängig statt Rückfrage beim Entfernen eines Punkts.
- Palette am Desktop links.
- Lied-Zeilen können das Lied tauschen.
- Jede Pause schließt einen Teil ab.
