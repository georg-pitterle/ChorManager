# Mehrfachauswahl in Tabellenfiltern: Sponsoring und Kassabuch-Gruppen

## Anlass

- Sponsoring: Die Filter Zustand, Kategorie und Zuständig erlauben nur einen Wert. Gefragt ist
  z. B. „angefragt oder in Verhandlung“.
- Kassabuch: Es gibt keinen Filter nach Gruppe. Georg will ihn trotz des geplanten
  Förderungsmoduls, um Einträge einer oder mehrerer Gruppen schnell zu sehen.

## Verhalten (mit Georg abgestimmt)

- Innerhalb eines Filters gilt „oder“, zwischen Filtern weiter „und“.
- Leere Auswahl heißt „alle“ (wie bisher „Alle“).
- Kassabuch: Ein Eintrag mit mehreren Gruppen trifft, wenn eine seiner Gruppen gewählt ist.
  Zusätzlich die Option „Ohne Gruppe“ (Entscheidung Claude, Gegenstück zu „Niemand“ bei
  Zuständig im Sponsoring).
- Der Gruppenfilter steht in beiden Kassabuch-Tabellen: Buchungen und offene Posten.

## Umsetzung

- Ein gemeinsamer Baustein `public/js/table-plugins/multi-select-filter.js`:
  - Bootstrap-Dropdown mit Kontrollkästchen, Knopf zeigt „Alle“, den einen gewählten Wert oder
    „n gewählt“.
  - Reine Funktionen `normalizeSelection(value, allowed)` und `matchesAny(selected, tokens)`,
    über `module.exports` testbar (Muster wie `event-time-fields.js`).
- Die drei Sponsoring-Plugins nutzen den Baustein; ihr Zustand wird zum Array.
  - Gemerkte Einzelwerte aus `localStorage` (Zeichenkette) werden beim Laden in ein Array mit
    diesem Wert übernommen, damit gespeicherte Ansichten nicht still verloren gehen.
  - Werte, deren Option es nicht mehr gibt, fallen weg (bisheriges Verhalten bei Zuständig).
- ~~Neues Plugin `financeGroup` (`finance-group-plugin.js`) mit `data-groups` und
  `data-group-options`~~ – durch den Nachtrag „Spaltenfilter“ ersetzt.

## Nachtrag: Spaltenfilter in der Table-Engine

Georg (nach der ersten Runde): Im Kassabuch sollen alle sinnvollen Spalten filterbar sein,
Datum und Betrag als Bereich. Statt je Spalte ein eigenes Plugin zu schreiben, bekommt die
Table-Engine Filter als Eigenschaft der Spalte.

### Deklaration

- Ein Filter wird an der Spaltenüberschrift erklärt: `<th data-sort-key="account"
  data-filter="choice">`. Beschriftung = Text der Überschrift.
- Filterarten:
  - `choice`: Mehrfachauswahl (Baustein `multi-select-filter.js`). Die Optionen ergeben sich aus
    den Werten, die in der Tabelle vorkommen, alphabetisch (deutsch). Gibt es Zeilen ohne Wert,
    steht oben „Ohne <Beschriftung>“.
  - `date`: Bereich „von – bis“ mit zwei Datumsfeldern, beide Grenzen einschließlich, jede
    Grenze darf leer bleiben.
  - `amount`: Bereich „von – bis“ auf den Betrag **ohne Vorzeichen**, dazu ein Umschalter
    „Alle / Einnahmen / Ausgaben“ (Entscheidung Claude: „Ausgaben zwischen 100 und 500 €“ ist
    die natürliche Frage, nicht „zwischen −500 und −100“). Eingabe mit Komma oder Punkt.
- Werte je Zeile: `data-filter-<key>` an der Zeile, wenn vorhanden, sonst `data-sort-<key>`.
  Bei `choice` darf `data-filter-<key>` eine JSON-Liste sein (mehrere Gruppen) und trägt die
  Anzeigeform (Groß-/Kleinschreibung); verglichen wird ohne Rücksicht darauf. Datum als
  `Y-m-d`, Betrag mit Vorzeichen als Zahl.
- Knopfbeschriftung: „Konto: Alle“, „Zahldatum: 01.03.2027 – 30.06.2027“, „Zahldatum: ab
  01.03.2027“, „Betrag: Ausgaben, 100–500 €“. Aktiver Filter wie bisher hervorgehoben.
- Zustand je Spalte unter `pluginFilters["column:<key>"]`, also gemerkt wie die anderen Filter;
  „Filter zurücksetzen“ und der Filterzähler am Telefon zählen sie mit. Ungültige oder
  verschwundene Werte fallen beim Laden weg.
- Eigene Plugins bleiben möglich, wenn die Optionen vom Server kommen müssen (Sponsoring:
  Zuständige samt „Niemand“, Zustände in fester Reihenfolge). Die Sponsoring-Plugins bleiben
  daher wie umgesetzt.

### Kassabuch

| Spalte | Buchungen | Offene Posten | Art |
|---|---|---|---|
| Rechnungsdatum | ja | ja | `date` |
| Zahldatum | ja | – (keins vorhanden) | `date` |
| Gruppe | ja | ja | `choice`, mehrere je Zeile |
| Betrag | ja | ja | `amount` |
| Konto | ja | – (keine Spalte) | `choice` |
| Lfd. Nr., Beschreibung | nein, dafür die Suche | | |

- Das Plugin `financeGroup` und `data-group-options` entfallen; die Gruppe läuft über den
  Spaltenfilter.
- Die Summe der Treffer unter der Liste rechnet weiter über das, was Suche und Filter übrig
  lassen.
- Grenze: Die Tabelle zeigt ein Geschäftsjahr. Ein Datumsbereich über die Jahresgrenze geht
  damit nicht; das löst das geplante Förderungsmodul.

### Nicht in diesem Schritt

- Andere Tabellen (Mitglieder, Lieder, Budget …) auf Spaltenfilter umstellen: erst auf Anfrage.

## Verworfen

- Tom Select als Mehrfachauswahl in der Werkzeugleiste: Die Chips machen die Leiste breit und
  umbrechend; ein Dropdown mit Häkchen bleibt so kompakt wie das bisherige Auswahlfeld.
- Serverseitiger Filter: Beide Listen sind clientseitige Tabellen (table-engine); ein
  Serverfilter wäre ein zweiter, abweichender Weg.

## Tests

- `tests/js/multi-select-filter.test.mjs`: Normalisierung (Zeichenkette, Array, unbekannte
  Werte) und Treffer-Logik.
- `tests/js/multi-select-filter-plugins.test.mjs`: je Sponsoring-Plugin Oder-Verknüpfung und
  Übernahme eines gemerkten Einzelwerts.

Nachtrag Spaltenfilter:

- `tests/js/table-column-filters.test.mjs`: reine Funktionen für Optionen aus Zeilenwerten
  („Ohne …“, Sortierung, JSON-Liste), Datumsbereich (offene Grenzen, einschließlich), Betrag
  (ohne Vorzeichen, Einnahmen/Ausgaben, Komma), Knopfbeschriftungen, Laden gemerkter Zustände.
- Feature-Test Kassabuch: Überschriften tragen `data-filter` mit der richtigen Art, Zeilen die
  Filterwerte (Gruppen als Liste, Konto) in beiden Tabellen.
- Sichtprüfung fensterlos am Desktop und Telefon.
