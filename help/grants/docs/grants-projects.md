# Förderprojekte

Ein **Förderprojekt** ist die Förderung **im Vorhinein**: Für ein größeres Vorhaben – etwa eine Konzertreise oder ein Jubiläum – reichst du vor dem Projekt einen **Kostenplan je Posten** ein und rechnest nach dem Projekt ab. Die Abrechnung stellt den Plan den **tatsächlichen Ausgaben** gegenüber und liefert die Rechnungen dazu.

> **Berechtigung:** Die Seiten sind nur zugänglich, wenn das Modul in deiner Installation aktiv ist und deine Rolle das Recht **"Förderungen verwalten"** hat. Den Menüpunkt **Förderungen** findest du dann im Bereich **Finanzen**. Fehlt dir das Recht, frag den Administrator.

## 1. Projekt anlegen

Öffne **Förderungen** und wechsle auf den Tab **Projekte**. Dort stehen die vorhandenen Projekte als Links; der Knopf **Förderprojekte öffnen** führt zur Projektliste.

![Tab Projekte der Förderübersicht](images/grants/08-tab-projects.png)

Die Projektliste zeigt je Projekt den **Zeitraum**, die **Gruppe** im Kassabuch, die **Plan**-Summe und die bisher **tatsächlichen** Ausgaben. Darunter legst du unter **Neues Projekt** ein weiteres an:

![Projektliste und Formular für ein neues Projekt](images/grants/09-projects.png)

- **Name** und **Gruppe im Kassabuch** sind Pflicht. Jedes Projekt gehört zu **genau einer Gruppe** des Kassabuchs; alle Ausgaben dieser Gruppe werden dem Kostenplan gegenübergestellt.
- **Beginn**, **Ende** und **Notiz** sind optional.
- Zur Auswahl stehen nur Gruppen, die **noch kein Projekt** haben und **keinem Posten zugeordnet** sind. Ist keine Gruppe frei, lege zuerst im Kassabuch eine Buchungsgruppe für das Projekt an – oder entferne unter [Posten verwalten](grants-running-costs#3-posten-verwalten) die Posten-Zuordnung einer Gruppe.

Eine Projektgruppe liefert **keinen Posten**. Buchst du eine Ausgabe in der Projektgruppe, setze den Posten **an der Buchung selbst** (Buchungsdialog oder Stapelleiste im Kassabuch, siehe [Posten an Buchungen setzen](grants-running-costs#4-posten-an-buchungen-setzen)). Ohne Posten erscheint sie in der Abrechnung im gelben Hinweis.

## 2. Kostenplan

Öffne das Projekt über seinen Namen. Im Abschnitt **Kostenplan** trägst du die geschätzten Kosten je Posten für den Antrag ein.

![Kostenplan mit Posten, Betrag und Notiz](images/grants/11-project-plan.png)

1. Wähle je Zeile den **Posten**, trage den **Betrag in €** und – wenn du magst – eine **Notiz** ein.
2. Mit **Zeile hinzufügen** kommt eine weitere Zeile dazu, mit dem **×** rechts entfernst du eine.
3. Klicke auf **Plan speichern**.

Jeder Posten steht im Plan **höchstens einmal**. Wählst du denselben Posten in zwei Zeilen, weist das Speichern mit **"Ein Posten steht zweimal im Plan"** ab und der bisherige Plan bleibt unverändert stehen – fasse die beiden Zeilen zu einer zusammen. Ausgeblendete Posten sind nur dann wählbar, wenn sie schon im Plan stehen.

## 3. Abrechnung

Der Abschnitt **Abrechnung** steht oben auf der Projektseite. Er stellt den Plan **allen Ausgaben der Projektgruppe** gegenüber – **ohne Datumsgrenze** und **ohne stornierte Buchungen**.

![Abrechnung: Plan, Tatsächlich und aufgeklappte Rechnungen](images/grants/10-project-settlement.png)

- Je Posten siehst du **Plan**, **Tatsächlich** und die Anzahl der **Rechnungen**; ganz unten die **Summe**. Ein Posten steht auch dann da, wenn er nur geplant ist (Tatsächlich 0,00 €) oder wenn Ausgaben ohne Plan angefallen sind.
- **Rechnungen zu …** klappt die Buchungen des Postens auf, mit Beleg zum Öffnen und Herunterladen. Buchungen ohne Anhang tragen das Kennzeichen **ohne Beleg**.
- Ausgaben der Projektgruppe ohne Posten stehen im gelben **Hinweis** über der Tabelle und zählen nicht in der Summe. Wer Posten an Buchungen setzen darf (siehe [Posten an Buchungen setzen](grants-running-costs#4-posten-an-buchungen-setzen)), ordnet sie dort direkt zu.

### Rechnungen herunterladen

Wie bei den laufenden Kosten gibt es zwei Downloads: **Alle Rechnungen herunterladen** (jeder Beleg einzeln samt Aufstellung als CSV) und **Für das Förderportal** (Paket mit Rechnungen.pdf, gegebenenfalls in Teilen, und Office-Belegen als eigene Dateien). Die aufklappbare **Vorab-Prüfung** darunter nennt Dateizahl, geschätzte Größe und Hinweise – z. B. Buchungen ohne Beleg oder mehr als 6 Dateien. Die Grenzen des Portals und der Aufbau des Pakets stehen unter [Rechnungen herunterladen](grants-running-costs#2-rechnungen-herunterladen).

## 4. Stammdaten und Kostenvoranschläge

Weiter unten auf der Projektseite:

![Stammdaten des Projekts](images/grants/12-project-data.png)

- **Stammdaten:** Name, Beginn, Ende und Notiz ändern und mit **Speichern** übernehmen. Die Gruppe lässt sich hier nicht mehr ändern.
- **Projekt löschen:** Nach einer Rückfrage werden das Projekt, sein **Kostenplan** und die **Kostenvoranschläge** gelöscht. Die **Buchungen bleiben** im Kassabuch.
- **Kostenvoranschläge:** Hier hängst du Angebote und Unterlagen zum Antrag an (Ablegefläche zum Hochladen); vorhandene Dateien lassen sich öffnen, herunterladen und mit dem Papierkorb löschen.

Mit **Zurück** oben rechts kommst du zur Projektliste.

## Häufige Stolperfallen

- **Im Formular fehlt die Gruppe.** Es sind nur Gruppen wählbar, die noch kein Projekt haben und keinem Posten zugeordnet sind.
- **Der Plan lässt sich nicht speichern.** Steht derselbe Posten in zwei Zeilen, wird das Speichern abgewiesen. Trage den Betrag in einer Zeile zusammen und entferne die zweite mit dem **×**.
- **Die Abrechnung zeigt weniger als gebucht.** Ausgaben ohne Posten fehlen in der Summe und stehen im gelben Hinweis. Stornierte Buchungen zählen nie mit.
- **Ein Posten fehlt in der Plan-Auswahl.** Er ist ausgeblendet. Blende ihn unter **Posten verwalten** wieder ein.
