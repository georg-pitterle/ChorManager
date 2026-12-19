# Laufende Kosten und Posten

Die Förderübersicht für **laufende Kosten** zeigt dir die Ausgaben eines frei gewählten Zeitraums, summiert je Posten, mit allen Rechnungen. Du brauchst sie, wenn eine Förderung **im Nachhinein** für z. B. die Chorleitung, die Raummiete oder Noten eines Halbjahres beantragt wird. Hier steht auch, wie du Posten pflegst, Gruppen und einzelne Buchungen Posten zuordnest und die Rechnungen fürs Förderportal herunterlädst.

Einen Überblick, wie ein Posten zu einer Ausgabe kommt, gibt das Oberthema [Förderungen](grants).

> **Berechtigung:** Die Seiten dieses Abschnitts sind nur zugänglich, wenn das Modul in deiner Installation aktiv ist und deine Rolle das Recht **"Förderungen verwalten"** hat. Den Menüpunkt **Förderungen** findest du dann im Bereich **Finanzen**. Wer **was** im Kassabuch zuordnen darf, steht im Abschnitt [Posten an Buchungen setzen](#4-posten-an-buchungen-setzen). Fehlt dir das Recht, frag den Administrator.

## 1. Die Übersicht

Klicke im Bereich **Finanzen** auf **Förderungen**. Der Tab **Laufende Kosten** ist beim Öffnen aktiv.

![Förderübersicht: Zeitraum, Hinweis, Downloads und Postenzeilen](images/grants/01-running-costs.png)

1. **Zeitraum wählen.** Trage unter **Rechnungsdatum von** und **bis** den Zeitraum der Förderung ein und klicke auf **Anzeigen**. Maßgeblich ist das **Rechnungsdatum** der Ausgabe, nicht das Zahldatum. Der Zeitraum muss nicht mit dem Geschäftsjahr übereinstimmen.
2. **Postenzeilen lesen.** Jede Zeile zeigt den Posten (in Klammern die Anzahl der Buchungen), den **Gesamtbetrag**, den **Anteil** in Prozent und den **Angerechneten** Betrag. Unten steht die **Gesamtsumme (angerechnet)**.
3. **Rechnungen ansehen.** Ein Klick auf die Zeile klappt die Buchungen des Postens auf: Rechnungsdatum, laufende Nummer, Beschreibung, Betrag und der Beleg. Der Dateiname öffnet den Beleg in einem neuen Tab, der Pfeil daneben lädt ihn herunter. Buchungen ohne Anhang tragen das Kennzeichen **ohne Beleg**, noch nicht bezahlte Buchungen das Kennzeichen **offen**.

![Ein aufgeklappter Posten mit seinen Rechnungen](images/grants/02-item-expanded.png)

Mit **Drucken / PDF** oben rechts druckst du die Übersicht oder speicherst sie als PDF. Die Downloads und die Zuordnungs-Knöpfe erscheinen darauf nicht.

### Anteil je Posten

Wird nur ein Teil eines Postens gefördert – z. B. 50 % der Chorleitung für ein halbes Jahr –, trage den **Anteil in Prozent** (1 bis 100) in das Feld der Postenzeile ein. Der **angerechnete** Betrag und die Gesamtsumme rechnen sich daraus.

Klicke danach auf **Anteile übernehmen** (unter der Tabelle) oder auf **Anzeigen**. Die Anteile gelten **nur für diese Ansicht** und stehen in der Adresse der Seite; du kannst die Adresse also speichern oder weitergeben. Beim nächsten Öffnen ohne Anteile steht wieder überall 100 %.

### Ausgaben ohne Posten

Ausgaben, deren Posten sich nicht eindeutig ergibt, erscheinen nicht in den Postenzeilen und **nicht in der Gesamtsumme**; auf sie wirkt auch kein Anteil. Damit nichts unbemerkt fehlt, zeigt die Übersicht oben einen gelben Hinweis mit zwei möglichen Listen:

- **Ausgaben ohne Posten** – weder die Buchung noch ihre Gruppen haben einen Posten.
- **Ausgaben mit mehreren möglichen Posten** – die Gruppen der Buchung liefern verschiedene Posten.

Klappe die Liste auf. Je Buchung siehst du Datum, Nummer, Beschreibung, Betrag und Gruppen.

![Hinweis mit den Ausgaben ohne Posten und der Auswahl zum Zuordnen](images/grants/04-hint-without-item.png)

- Die Spalte **Kassabuch** mit dem Link **im Kassabuch** öffnet die Buchung selbst. Du siehst sie, wenn deine Rolle **"Finanzen nur lesen"** oder **"Finanzen lesen und schreiben"** hat.
- Die Spalte **Posten** mit Auswahl und **Setzen** siehst du, wenn du Posten an Buchungen setzen darfst (siehe [unten](#4-posten-an-buchungen-setzen)). Wähle den Posten und klicke auf **Setzen**; die Seite lädt neu, und die Buchung steht in ihrer Postenzeile.

## 2. Rechnungen herunterladen

Über der Tabelle stehen zwei Downloads. Beide gelten für den Zeitraum und die Anteile, die gerade angezeigt werden. Sie erscheinen nur, wenn der Zeitraum Ausgaben mit Posten enthält.

### Alle Rechnungen herunterladen

Liefert ein ZIP mit **jedem Beleg einzeln** und der Aufstellung als CSV-Datei. Das ist die Wahl, wenn du die Belege selbst weiterverwenden oder ablegen willst.

### Für das Förderportal

Das Förderportal nimmt nur **doc, docx, xls, xlsx, pdf, jpg und jpeg**, höchstens **10 MB je Datei** und höchstens **6 Dateien je Antrag**. Dieses Paket baut die Belege so zusammen, dass sie das möglichst einhalten; was trotzdem nicht passt, nennt die Vorab-Prüfung (siehe unten). Das ZIP enthält:

- **Rechnungen.pdf** – eine Aufstellung mit der Fundstelle jeder Rechnung, gefolgt von allen PDF- und Bildbelegen. Bilder werden dafür verkleinert. Wird die Datei größer als etwa 9,5 MB, teilt sie sich in **Rechnungen 1 von N.pdf**, **Rechnungen 2 von N.pdf** usw.
- **Office-Belege** (doc, docx, xls, xlsx) als eigene Dateien, benannt nach **"Nummer_Dateiname"** der Buchung.

### Die Vorab-Prüfung

Unter den Knöpfen steht eine aufklappbare Zeile **Paket fürs Förderportal: n Dateien, etwa x MB**, bei Problemen ergänzt um die Anzahl der **Hinweise** und ein Warnsymbol. Klappe sie auf, um die geplanten Dateien und die Hinweise zu sehen – **bevor** du das Paket herunterlädst.

![Aufgeklappte Vorab-Prüfung mit Dateiliste und Hinweisen](images/grants/03-portal-check.png)

Die Größen sind **geschätzt**; was das Paket tatsächlich ergibt, steht in der Aufstellung im Paket. Hinweise gibt es unter anderem bei:

- **Buchungen ohne Beleg** – sie nennt der Hinweis mit ihren laufenden Nummern.
- **Belegen in einem Format, das das Portal nicht annimmt** – die Datei fehlt dann im Paket.
- **Nicht lesbaren Belegen**.
- **mehr als 6 Dateien** – der Hinweis nennt, wie viele PDF-Teile und Office-Belege es sind. Verkleinere dann große Belege (etwa Scans mit geringerer Auflösung) oder speichere Office-Belege als PDF und hänge sie neu an; dann stehen sie im Sammel-PDF.
- **einer Buchung, deren Belege zusammen mehr als 10 MB** ergeben – sie bekommt eine eigene Datei, die aber über der Grenze bleibt. Verkleinere die Belege (etwa Scans mit geringerer Auflösung) und lade das Paket neu herunter.
- **einem Office-Beleg über 10 MB** – er geht unverändert mit und passt so nicht ins Portal; speichere ihn kleiner oder als PDF.

Dieselben Hinweise stehen auch in der Aufstellung am Anfang von Rechnungen.pdf.

## 3. Posten verwalten

Klicke oben rechts auf **Posten verwalten**. Die Seite hat zwei Abschnitte.

![Posten für Förderungen mit Reihenfolge, Bearbeiten und Löschen](images/grants/05-items.png)

### Posten pflegen

- **Neuer Posten:** Namen eintragen und auf **Anlegen** klicken.
- **Reihenfolge:** Mit den Pfeilen nach oben und unten verschiebst du einen Posten. In dieser Reihenfolge erscheinen die Posten in den Auswahlen und in der Übersicht.
- **Bearbeiten** (Stift): Name ändern oder den Haken bei **aktiv** entfernen. Ein **ausgeblendeter** Posten ist nicht mehr wählbar, zählt aber dort weiter, wo er schon zugeordnet ist.
- **Löschen** (Papierkorb): nur bei Posten, die noch nirgends **verwendet** werden. Verwendete Posten lassen sich nur ausblenden.

![Posten bearbeiten](images/grants/07-item-edit-modal.png)

### Gruppe zu Posten

Im Abschnitt **Gruppe zu Posten** steht jede Gruppe des Kassabuchs mit einer Auswahl. Wähle den Posten und klicke auf **Speichern**; **kein Posten** hebt die Zuordnung auf. Ab dann zählen die Ausgaben der Gruppe zu diesem Posten – sofern die Buchung keinen eigenen hat.

![Gruppen des Kassabuchs den Posten zuordnen](images/grants/06-group-to-item.png)

Gruppen eines Förderprojekts zeigen **Projektgruppe** und lassen sich nicht zuordnen; ihre Buchungen tragen den Posten selbst (siehe [Förderprojekte](grants-projects)).

Hat eine Buchung mehrere Gruppen mit **verschiedenen** Posten, ist ihr Posten nicht eindeutig – sie steht dann im gelben Hinweis, bis du ihr den Posten an der Buchung selbst gibst.

## 4. Posten an Buchungen setzen

Den Posten einer einzelnen Buchung setzt du im **Kassabuch**. Er gilt vor dem Posten der Gruppe. Voraussetzung ist, dass das Modul aktiv ist; das Kassabuch zeigt dann in der Liste die Spalte **Posten**.

Setzen darf den Posten, wer

- **"Finanzen lesen und schreiben"** hat, **oder**
- **"Finanzen nur lesen"** **und** **"Förderungen verwalten"** hat.

### Im Buchungsdialog

Öffne eine Ausgabe mit dem Stift (**Bearbeiten**) oder lege eine neue an. Im Dialog steht das Feld **Posten für Förderungen**. Die Voreinstellung **aus der Gruppe** zeigt, welchen Posten die gewählten Gruppen liefern (z. B. "aus der Gruppe: Notenkauf"); wählst du einen Posten, gilt er für diese Buchung allein. Das Feld erscheint nur bei **Ausgaben**. Bei stornierten Buchungen und Gegenbuchungen bleibt der Posten, wie er ist. Den Buchungsdialog erreichst du nur mit dem Recht **"Finanzen lesen und schreiben"**.

![Buchungsdialog mit dem Feld Posten für Förderungen](images/grants/13-booking-dialog.png)

### Für viele Buchungen auf einmal

Hake die Buchungen im Kassabuch an. In der Leiste, die oben mitläuft, wählst du unter **Posten wählen …** einen Posten und klickst auf **Posten setzen**. Mit **Posten auf „aus der Gruppe“ zurücksetzen** nimmst du den eigenen Posten wieder weg, und die Buchung folgt wieder ihrer Gruppe.

![Stapelleiste im Kassabuch mit Posten setzen](images/grants/14-bulk-grant-item.png)

Die Meldung nach dem Absenden nennt, wie viele Buchungen geändert wurden. **Übersprungen** werden **Einnahmen** und **stornierte** Buchungen samt Gegenbuchung, jeweils mit ihren laufenden Nummern. Die Gruppen-Stapelbearbeitung im Kassabuch steht weiterhin nur mit **"Finanzen lesen und schreiben"** zur Verfügung; wer die Finanzen nur lesen darf, sieht in der Leiste allein die Posten-Aktionen. Mehr zum Kassabuch: [Finanzen (Kassabuch & Auswertung)](finance).

## Häufige Stolperfallen

- **Die Gesamtsumme ist niedriger als gedacht.** Ausgaben ohne eindeutigen Posten zählen nicht mit. Schau in den gelben Hinweis.
- **Eine Rechnung fehlt im Zeitraum.** Maßgeblich ist das **Rechnungsdatum**, nicht das Zahldatum. Stornierte Buchungen und Einnahmen erscheinen nicht.
- **Die Anteile sind weg.** Sie gelten nur für die angezeigte Ansicht. Rufst du die Seite ohne die Anteile in der Adresse auf, stehen wieder 100 %.
- **Das Portal lehnt das Paket ab.** Prüfe vor dem Hochladen die Vorab-Prüfung: Dateizahl, Größe und die Hinweise zu Formaten und fehlenden Belegen.
- **Ein Posten lässt sich nicht löschen.** Er wird verwendet. Blende ihn aus.
