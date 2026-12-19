# Finanzen (Kassabuch & Auswertung)

Im Finanzmodul führst du das Kassabuch des Vereins: Einnahmen und Ausgaben
erfassen, Belege anhängen und das Geschäftsjahr auswerten. Für Rechnungsprüfer
und zur Ablage kannst du ein Geschäftsjahr als PDF herunterladen.

> **Berechtigung:** Dieses Modul ist nur sichtbar, wenn deine Rolle das Recht
> **"Finanzen nur lesen"** (oder **"Finanzen lesen und schreiben"**) hat.
> Siehst du den Menüpunkt **Kassa** nicht, frag den Administrator unter
> **Administration → Rollen & Rechte**. Nur mit dem Recht **"Finanzen lesen und schreiben"**
> kannst du Buchungen anlegen, bearbeiten und stornieren; mit "Finanzen nur lesen"
> siehst du das Kassabuch, aber ohne die Schaltflächen zum Ändern.

## 1. Einstieg

Klickpfad: **Finanzen → Kassa**. Der Menüpunkt **Kassa** erscheint nur, wenn das
Finanzmodul aktiv ist und deine Rolle das Recht "Finanzen nur lesen" oder
"Finanzen lesen und schreiben" besitzt.

Ganz oben steht der **Kassastand**: je Konto der Anfangsbestand, die Einnahmen
(+), die Ausgaben (−) und rechts der Stand mit allen Zahlungen bis zum Ende des
Geschäftsjahres. Bei mehreren Konten folgt eine Zeile **Gesamt**. Offene Posten
zählen nicht mit. Über **"Mit Bargeld und Kontoauszug abstimmen"** kommst du zum
ausführlichen Kassabericht in der Auswertung.

Darunter listet das Kassabuch alle Buchungen des gewählten Geschäftsjahres mit
laufender Nummer, Rechnungs- und Zahldatum, Beschreibung, Gruppen, Betrag und Konto
(Barkassa oder Bankkonto). Eine Buchung kann mehrere Gruppen tragen, die als kleine
Schilder in der Spalte **Gruppe** stehen. Ob eine Buchung Einnahme oder Ausgabe ist, zeigt der
Betrag: Einnahmen stehen grün mit **+**, Ausgaben rot mit **−**. Hat eine Buchung
Belege, steht neben der Beschreibung eine Büroklammer mit ihrer Anzahl.

Oben rechts wählst du im Feld **Jahr** das Geschäftsjahr; über **Suche** und die
Tabellenleiste kannst du filtern und sortieren. Gefiltert wird über die Knöpfe unter
der Suche (am Telefon hinter **Filter**):

- **Rechnungsdatum** und **Zahldatum**: ein Zeitraum mit "von" und "bis"; jede Grenze
  darf leer bleiben, etwa für "ab 1. März".
- **Gruppe** und **Konto**: Häkchen bei einem oder mehreren Einträgen. Eine Buchung
  zählt, wenn eine ihrer Gruppen angehakt ist; **Ohne Gruppe** findet Buchungen, denen
  noch keine Gruppe zugeordnet ist.
- **Betrag**: **Einnahmen** oder **Ausgaben** und ein Bereich, etwa Ausgaben von 100
  bis 500 €. Der Bereich gilt ohne Vorzeichen.

![Filter "Betrag" geöffnet: Ausgaben ab 100 €](images/finance/18-filters.png)

Die Filter wirken zusammen, und **Auswahl aufheben** im jeweiligen Knopf nimmt einen
einzelnen Filter zurück. Unter der Liste steht die **Summe der Treffer**: Einnahmen,
Ausgaben und Saldo genau der Buchungen, die Suche und Filter übrig lassen. Wählst du
etwa eine Gruppe und einen Zeitraum, siehst du sofort, was sie in dieser Zeit
eingebracht oder gekostet hat. Die Liste zeigt immer ein Geschäftsjahr; einen
Zeitraum über den Jahreswechsel siehst du in zwei Schritten.

Mit dem Recht **"Finanzen lesen und schreiben"** steht vor jeder Zeile außerdem ein
Kästchen für die Stapelbearbeitung der Gruppen (Abschnitt "Mehrere Buchungen auf einmal Gruppen zuordnen" weiter unten).

Selten gebrauchte Funktionen – Konten, Änderungsjournal, CSV-Export und, mit
Schreibrecht, Kontoauszug-Import und Einstellungen – findest du oben rechts im
Menü **"Mehr"**.

> **Wann zählt eine Buchung zu welchem Jahr?** Maßgeblich ist das **Zahldatum**,
> nicht das Rechnungsdatum – eine Rechnung vom 20. August, die erst am
> 10. September bezahlt wird, zählt zum neuen Geschäftsjahr. Das entspricht dem
> Zufluss-Abfluss-Prinzip einer Einnahmen-Ausgaben-Rechnung.

![Kassabuch mit Kassastand und Buchungsliste](images/finance/01-kassabuch.png)

### Offene Posten

Buchungen ohne Zahldatum sind noch nicht geflossen. Sie erscheinen unterhalb der
Buchungsliste im eigenen Abschnitt **Offene Posten** – unabhängig vom gewählten
Jahr – und zählen in kein Geschäftsjahr und in keine Auswertung. Sobald du das
Zahldatum nachträgst, wandert die Buchung ins passende Geschäftsjahr. Auch hier
filterst du nach Rechnungsdatum, Gruppe und Betrag.

![Abschnitt Offene Posten unterhalb der Buchungsliste](images/finance/11-open-items.png)

### Neue Buchung erfassen

Mit **"Neue Buchung"** (nur mit dem Recht "Finanzen lesen und schreiben")
öffnest du das Formular. Die Felder stehen in der Reihenfolge, in der du einen
Beleg liest:

1. **Art**: Ausgabe oder Einnahme, per Klick umschalten.
2. **Betrag** in Euro, z. B. `12,50` oder `1.234,00`.
3. **Beschreibung**.
4. **Konto**: Das Formular schlägt das Konto vor, auf das du zuletzt gebucht hast.
5. **Rechnungsdatum** und **Zahldatum**: Beide sind mit dem heutigen Datum
   vorbelegt. Ist die Rechnung noch nicht bezahlt, hake **"Noch nicht bezahlt
   (offener Posten)"** an – dann landet die Buchung bei den offenen Posten.
6. Optional **Gruppen** und **Belege** als Bild oder PDF. Das Feld **Gruppen** ist eine
   Mehrfachauswahl: Wähle eine oder mehrere vorhandene Gruppen aus der Liste. Eine neue
   Gruppe tippst du einfach ein und bestätigst den Eintrag **"Neu: …"** mit Enter.
   Gruppennamen dürfen kein Semikolon enthalten.

Hast du einen ganzen Stapel Belege vor dir, nimm **"Speichern und nächste"**:
Die Buchung wird gespeichert und das Formular öffnet sich gleich wieder. Art,
Konto, Daten und Gruppen bleiben stehen, nur Betrag und Beschreibung trägst du
neu ein.

Stimmt etwas nicht – etwa ein Tippfehler im Betrag –, öffnet sich das Formular
wieder mit allen Eingaben und der Meldung, was zu korrigieren ist. Nur
ausgewählte Belege musst du dann erneut anhängen, weil der Browser Dateien nicht
vorbelegen kann.

Bereits hochgeladene Belege erreichst du in der Kassabuch-Liste über die
Büroklammer neben der Beschreibung. Dort steht je Datei ein Augen-Symbol für die
**Vorschau** – sie öffnet die Datei in einem Fenster, ohne dass du sie
herunterladen musst – und ein Pfeil-Symbol für den **Download**. Bei Dateien,
die sich im Browser nicht anzeigen lassen (etwa Word- oder Excel-Dokumente),
entfällt die Vorschau und es bleibt der Download.

![Formular für eine neue Buchung mit zwei gewählten Gruppen](images/finance/02-new-entry-modal.png)

#### Mehrere Gruppen je Buchung

Eine Buchung kann mehrere Gruppen haben – etwa eine **Kostenart** (z. B. Notenmaterial)
und einen **Anlass** (z. B. Herbstkonzert). So lässt sich später sowohl fragen, was das
Notenmaterial insgesamt gekostet hat, als auch, was das Herbstkonzert gekostet hat.

Eine Regel gilt dabei: **Pro Geschäftsjahr darf eine Buchung nur eine Gruppe tragen, die
in diesem Geschäftsjahr eine Budget-Kategorie hat** – gleichgültig, ob die Kategorie für
Einnahmen oder Ausgaben angelegt ist. Sonst würde die Buchung im [Budget](finance-budget)
doppelt zählen. Das Geschäftsjahr ergibt sich aus dem Zahldatum, bei offenen Posten aus
dem Rechnungsdatum. Versuchst du, zwei solche Gruppen zu vergeben, weist der Dialog die
Buchung mit einer Meldung ab, die beide Gruppen und das Geschäftsjahr nennt; nimm dann
eine der beiden Gruppen heraus. Stornobuchungen sind von der Prüfung ausgenommen.

Ist in deiner Installation das Modul **Förderungen** aktiv, enthält der Dialog bei Ausgaben
zusätzlich das Feld **Posten für Förderungen**; wie es wirkt, steht unter
[Posten an Buchungen setzen](grants-running-costs#4-posten-an-buchungen-setzen).

### Mehrere Buchungen auf einmal Gruppen zuordnen

Sollen viele Buchungen dieselbe Gruppe bekommen – oder verlieren –, musst du nicht jede
einzeln öffnen. Die Stapelbearbeitung steht in der Liste **Buchungen** und im Abschnitt
**Offene Posten** zur Verfügung, aber nur mit dem Recht **"Finanzen lesen und schreiben"**;
wer nur lesen darf, sieht weder Kästchen noch Leiste.

1. Hake die gewünschten Buchungen an. Das Kästchen im Tabellenkopf wählt **alle Zeilen
   aus, die Suche und Filter gerade übrig lassen** – auch die auf anderen Seiten der
   Tabelle, nicht nur die gerade sichtbaren. So wählst du mit einer Suche nach
   "Notenmaterial" und einem Klick auf das Kopf-Kästchen alle passenden Buchungen.
2. Sobald mindestens eine Buchung angehakt ist, erscheint oben eine mitlaufende Leiste.
   Sie zeigt die **Anzahl** der ausgewählten Buchungen und den Knopf
   **"Auswahl aufheben"**.
3. Wähle in der Leiste im Feld **Gruppe** eine vorhandene Gruppe oder tippe eine neue ein.
   Ohne Gruppe verweigert die Leiste das Absenden mit dem Hinweis "Bitte zuerst eine
   Gruppe wählen."
4. Mit **"Hinzufügen"** bekommen alle ausgewählten Buchungen die Gruppe, mit **"Entfernen"**
   verlieren sie sie. Die übrigen Gruppen der Buchung bleiben unberührt.

![Stapelbearbeitung: angehakte Buchungen und die Leiste oben](images/finance/16-bulk-selection.png)

Ändert sich die Suche, verlieren Zeilen, die nicht mehr zu den Treffern gehören, ihren
Haken – eine Änderung trifft also nie Buchungen, die gerade niemand sieht.

Die Meldung nach dem Absenden nennt, wie viele Buchungen geändert wurden und wie viele
schon so waren (die Gruppe also schon hatten bzw. gar nicht trugen). **Übersprungen** werden – jeweils mit den
laufenden Nummern in der Meldung:

- Buchungen im **abgeschlossenen Zeitraum**,
- **stornierte** Buchungen und Stornobuchungen (das Paar soll dieselben Gruppen behalten),
- Buchungen, die mit dem Hinzufügen eine **zweite Budget-Gruppe** desselben
  Geschäftsjahres bekämen.

Jede geänderte Buchung bekommt einen Eintrag im Änderungsjournal.

### Konten (Zahlungskreise)

Jede Buchung gehört zu genau einem Konto – der Barkassa oder einem Bankkonto.
Im Kassabuch unter **Mehr → Konten** legst du diese Zahlungskreise an. Je Konto erfasst
du:

- **Name** und **Art** (Bar oder Bank),
- **IBAN** (optional, nur bei Bankkonten): Wird sie eingetragen, schlägt der
  Kontoauszug-Import das passende Konto automatisch vor.
- **Anfangsbestand** und **Stichtag**: der Bestand zu Beginn dieses Tages. Ab
  dem Stichtag werden alle Zahlungen des Kontos aufgerechnet.

Die Kontenliste zeigt jederzeit den aktuellen Bestand. Dieser Wert muss mit dem
gezählten Bargeld bzw. dem Saldo auf dem Kontoauszug übereinstimmen – genau das
prüfen die Rechnungsprüfer.

Konten mit Buchungen lassen sich nicht löschen. Wird ein Konto nicht mehr
benutzt, setze es auf **inaktiv**: Bestehende Buchungen bleiben erhalten, das
Konto steht aber bei neuen Buchungen nicht mehr zur Auswahl.

![Kontenliste mit Anfangsbestand und aktuellem Bestand](images/finance/09-accounts.png)

![Formular für ein Konto](images/finance/10-account-modal.png)

### Korrigieren und stornieren

Buchungen lassen sich nicht löschen. Eine falsche Buchung wird über den kleinen
Pfeil neben dem Stift der Zeile und **Stornieren** aufgehoben. Die Rückfrage
nennt Nummer, Beschreibung und Betrag, damit du die richtige Buchung erwischst.
Das System legt dann automatisch eine
Gegenbuchung mit umgekehrter Richtung und gleichem Betrag an
("Storno zu Nr. 42: …"). Original und Storno bleiben beide im Kassabuch stehen
und sind mit **storniert** bzw. **Storno** gekennzeichnet; in Summe heben sie
sich auf. Anschließend erfasst du die Buchung neu.

Weil beide Buchungen stehen bleiben, zählen sie auch in den Summen "Einnahmen"
und "Ausgaben" des Kassaberichts mit – der Saldo stimmt trotzdem, weil sie
einander aufheben. Der Bericht weist unter den beiden Summen aus, wie viel davon
auf Stornopaare entfällt. Die Budgetauswertung rechnet solche Paare dagegen
heraus; ihre Ist-Werte liegen deshalb genau um diesen Betrag niedriger.

Das ist keine Schikane, sondern Vorgabe: Eine Korrektur darf den
ursprünglichen Inhalt nicht unkenntlich machen. Aus demselben Grund wird jede
Änderung an einer Buchung mitprotokolliert.

### Änderungsjournal

Im Kassabuch unter **Mehr → Änderungsjournal** siehst du, wer wann welche Buchung angelegt,
geändert oder storniert hat – bei Änderungen mit dem alten und dem neuen Wert.
Auch das Verschieben des Buchungsabschlusses steht dort, als Eintrag
**Abschluss** ohne Bezug zu einer einzelnen Buchung. Das Journal ist für alle
sichtbar, die das Kassabuch lesen dürfen, und damit die erste Anlaufstelle der
Rechnungsprüfer.

Der Name der handelnden Person wird im Eintrag selbst festgehalten. Er bleibt
deshalb auch dann lesbar, wenn das Mitglied den Chor verlassen hat und gelöscht
wurde. Nur Einträge, die ohne Person entstanden sind, stehen als **System**.

![Änderungsjournal mit Anlage, Änderung und Storno](images/finance/15-journal.png)

### Geschäftsjahr abschließen

Ist ein Jahr geprüft und in der Generalversammlung entlastet, trägst du unter
**Mehr → Einstellungen** bei **Buchungen abgeschlossen bis** das Enddatum ein.
Solange eine Sperre gilt, steht im Kopf des Kassabuchs neben dem Geschäftsjahr
**"Abgeschlossen bis …"** mit einem Schloss.
Zahlungen bis zu diesem Tag lassen sich danach nicht mehr ändern; auch neue
Buchungen in diesem Zeitraum werden abgelehnt. Nötige Korrekturen laufen dann
über eine Stornobuchung, die automatisch auf den ersten wieder offenen Tag
gebucht wird – das geprüfte Jahr bleibt also unverändert. Ein leeres Feld hebt
die Sperre auf. Jede Änderung an diesem Datum landet im Änderungsjournal,
einschließlich einer Rückdatierung, die einen bereits geprüften Zeitraum wieder
öffnet.

### Beginn des Geschäftsjahres einstellen

Unter **Mehr → Einstellungen** (ebenfalls nur mit Schreibrecht) legst du fest, an
welchem Tag das Geschäftsjahr beginnt. Das Geschäftsjahr rechnet sich automatisch
vom eingestellten Startdatum bis zum Tag davor im Folgejahr. Format: **TT.MM.**
(z. B. `01.09.` für den 1. September).

![Kassabuch-Einstellungen mit Geschäftsjahr-Beginn und Abschluss](images/finance/03-settings-modal.png)

## 2. Kontoauszug importieren

Statt jede Bankbewegung abzutippen, kannst du die **Umsatzübersicht** aus dem
Online-Banking als CSV-Datei hochladen. Den Eintrag **"Kontoauszug importieren"**
findest du im Kassabuch unter **Mehr**; er ist nur mit dem Recht
**"Finanzen lesen und schreiben"** sichtbar.

Der Ablauf hat zwei Schritte:

1. **Datei einlesen.** Im Fenster **"Kontoauszug importieren"** wählst du die
   CSV-Datei aus und klickst auf **"Datei einlesen"**. Es wird noch nichts
   verbucht.
2. **Vorschau prüfen und übernehmen.** Die Vorschau zeigt jede erkannte Zeile
   mit Buchungsdatum, Zahldatum, Beschreibung, Ein-/Ausgang und Betrag. Du
   kannst einzelne Zeilen abwählen und jeder Zeile über die Mehrfachauswahl
   **Gruppen** eine oder mehrere Gruppen zuordnen; neue Gruppen tippst du wie im
   Buchungsformular einfach ein.
   Erst **"… Zeilen übernehmen"** legt die Buchungen an – mit fortlaufender
   Nummer wie bei manuell erfassten Buchungen. Über **"Abbrechen"** verwirfst du
   den Import vollständig.

![Fenster zum Auswählen der CSV-Datei](images/finance/12-import-modal.png)

![Vorschau des eingelesenen Kontoauszugs](images/finance/13-import-preview.png)

Trägt eine Zeile zwei Gruppen, die im Geschäftsjahr der Buchung beide im Budget stehen
(siehe "Mehrere Gruppen je Buchung" in Abschnitt 1), wird **nichts**
importiert – auch nicht die einwandfreien Zeilen. Die Vorschau kommt mit allen deinen
Eingaben zurück, markiert die betroffenen Zeilen rot und nennt den Grund. Entferne bei
diesen Zeilen eine der beiden Gruppen und übernimm den Import erneut.

So werden die Spalten der Datei übernommen:

| Kontoauszug | Kassabuch |
| --- | --- |
| Buchungsdatum | Rechnungsdatum |
| Valutadatum | Zahldatum |
| Betrag mit Minus | Ausgang |
| Betrag mit Plus | Eingang |
| Gegenpartei + Verwendungszweck | Beschreibung |
| IBAN des Auszugs | Konto (wird vorbelegt) |

Als **Gegenpartei** wird immer die Seite verwendet, die nicht das eigene Konto
ist – bei einer Lastschrift also der Auftraggeber, bei einer Überweisung der
Empfänger.

### Doppelte Buchungen

Jede importierte Zeile bekommt einen Fingerabdruck aus Datum, Betrag,
Gegenkonto und Verwendungszweck. Lädst du dieselbe Datei erneut hoch oder
überschneiden sich zwei Auszüge, erkennt der Import die betroffenen Zeilen,
markiert sie in der Vorschau als **"bereits importiert"** und sperrt sie. Sie
können also nicht doppelt verbucht werden. Zwei tatsächlich identische
Buchungen am selben Tag bleiben davon unberührt und werden beide übernommen.

## 3. Auswertung des Geschäftsjahres

Über **"Auswertung"** öffnest du die Jahresübersicht (Klickpfad:
**Finanzen → Kassa → Auswertung**). Oben rechts wählst du im Feld
**Geschäftsjahr** das gewünschte Jahr. Die Auswertung zeigt Kennzahlen
(Einnahmen, Ausgaben, Saldo), den **Kassabericht je Konto**, die Salden nach
Zahlungsart und nach Gruppe sowie den vollständigen Verlauf aller Buchungen.

Der **Kassabericht** ist der Teil, den die Rechnungsprüfer brauchen: je Konto
Anfangsbestand, Einnahmen, Ausgaben und Endbestand, darunter die Gesamtsumme.
Der Endbestand des einen Jahres ist automatisch der Anfangsbestand des nächsten.

![Kassabericht je Konto in der Auswertung](images/finance/14-account-statement.png)

![Finanzauswertung mit Kennzahlen und Salden](images/finance/04-report.png)

Hat eine Buchung mehrere Gruppen, zählt sie in **jeder** dieser Gruppen voll. Darauf
weist ein Hinweis unter **Saldo nach Gruppe** hin: Die Summe der Gruppen kann deshalb vom
Kassenergebnis abweichen. Der Hinweis erscheint nur, wenn es im Geschäftsjahr mindestens
eine solche Buchung gibt.

![Saldo nach Gruppe mit Hinweis auf Buchungen mit mehreren Gruppen](images/finance/17-report-group-overlap.png)

## 4. Kassabuch als CSV exportieren

Der Eintrag **Mehr → Als CSV exportieren** im Kassabuch lädt alle Buchungen des gewählten
Geschäftsjahres als Tabelle herunter – gedacht für Rechnungsprüfer und
Steuerberater, die mit Excel oder LibreOffice weiterrechnen wollen. Dafür
genügt das Recht **"Finanzen nur lesen"**.

Die Datei ist semikolongetrennt und UTF-8-kodiert, öffnet sich also per
Doppelklick direkt in Excel. Enthalten sind laufende Nummer, Rechnungs- und
Zahldatum, Beschreibung, Gruppe, Art, Betrag, Konto, Zahlungsart, der Bezug
einer Stornobuchung und die Anzahl der Anhänge. Hat eine Buchung mehrere Gruppen,
stehen sie alle in der Spalte **Gruppe**, alphabetisch sortiert und mit **"; "**
getrennt (z. B. `Herbstkonzert; Notenmaterial`).

Ausgaben tragen im Betrag ein Minus, Einnahmen kein Vorzeichen – damit lässt
sich die Spalte in der Tabellenkalkulation direkt aufsummieren und ergibt den
Saldo des Geschäftsjahres. Offene Posten ohne Zahldatum sind nicht enthalten,
weil sie zu keinem Geschäftsjahr gehören.

## 5. Geschäftsjahr als PDF herunterladen

Auf der Seite **Finanzauswertung** findest du oben rechts den Button
**"PDF herunterladen"**. Er erzeugt ein PDF des aktuell gewählten
Geschäftsjahres zum Speichern, Drucken oder Weitergeben an die Rechnungsprüfer.

Das PDF enthält:

- oben das Vereins-/Chorlogo, den Vereins-/Chornamen und den
  Geschäftsjahr-Zeitraum,
- die Kennzahlen Einnahmen, Ausgaben und Saldo,
- alle Bewegungen des Geschäftsjahres in chronologischer Reihenfolge mit Datum,
  laufender Nummer, Beschreibung, Zahlungsart, Einnahme und Ausgabe,
- bei jedem Seitenwechsel einen **Übertrag** (die kumulierten Zwischensummen für
  Einnahmen, Ausgaben und Saldo werden unten fortgeschrieben und oben auf der
  Folgeseite wiederholt), wie in einem Geschäftsbericht,
- am Ende den Gesamtsaldo.

Das PDF wird im **Querformat** erzeugt, damit die Bewegungstabelle genügend
Platz hat.

Der Dateiname ist zum Ablegen sprechend, z. B.
`Kassabuch_Geschäftsjahr_2025-2026.pdf`.

Möchtest du ein anderes Geschäftsjahr ausdrucken, stelle zuerst das
**Geschäftsjahr** oben um und klicke dann erneut auf **"PDF herunterladen"**.

## Anleitungen

- [Budget planen und mit dem Kassabuch vergleichen](finance-budget) – geplante
  Einnahmen und Ausgaben je Gruppe erfassen und dem tatsächlichen Ist
  gegenüberstellen.

## Häufige Stolperfallen

- **Buchung lässt sich nicht speichern: "… beide im Budget".** Die Buchung trägt zwei
  Gruppen, die im selben Geschäftsjahr eine Budget-Kategorie haben. Nimm eine davon heraus.
- **Stapelbearbeitung überspringt Buchungen.** Die Meldung nennt die laufenden Nummern und
  den Grund: abgeschlossener Zeitraum, storniert oder zweite Budget-Gruppe.
- **Anhänge sind nicht im PDF.** Belege bleiben im Kassabuch gespeichert und
  werden dort geöffnet; das Geschäftsjahr-PDF enthält bewusst nur die
  Bewegungen und Kennzahlen.
- **Beginn des Geschäftsjahres.** Welcher Zeitraum ein Geschäftsjahr umfasst,
  richtet sich nach dem eingestellten Geschäftsjahr-Beginn. Passt der Zeitraum
  nicht, lässt sich der Beginn im Kassabuch unter **Mehr → Einstellungen** ändern
  (Recht "Finanzen lesen und schreiben" nötig).
- **Buchung fehlt in der Auswertung.** Fast immer fehlt das Zahldatum. Ohne
  Zahldatum steht die Buchung unter **Offene Posten** und zählt in kein
  Geschäftsjahr. Prüfe, ob beim Erfassen versehentlich **"Noch nicht bezahlt"**
  angehakt war. Ebenso möglich: Die Zahlung fiel in ein anderes Geschäftsjahr
  als die Rechnung – dann zählt sie dort.
- **Import wird abgelehnt.** Der Import erwartet eine semikolongetrennte
  CSV-Datei mit den Spalten *Buchungsdatum* und *Betrag* sowie dem Datumsformat
  **TT.MM.JJJJ**, maximal 2 MB. Exportiert dein Online-Banking Excel- oder
  PDF-Dateien, wähle beim Export ausdrücklich **CSV**.
- **Fremdwährungen.** Es werden nur EUR-Buchungen übernommen; Zeilen in anderen
  Währungen erscheinen in der Vorschau gesperrt mit Hinweis.
- **Bareinnahmen.** Der Import setzt die Zahlungsart immer auf "Überweisung".
  Bargeldbewegungen erfasst du weiterhin über **"Neue Buchung"**.
