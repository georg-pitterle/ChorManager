# Termine

Im Bereich **Termine** planst du alle Proben, Auftritte, Sitzungen und sonstigen Ereignisse deines Chors. Du siehst Termine als Terminplan, im Kalender oder – mit Verwaltungsrecht – als Tabelle, kannst wiederkehrende Serien anlegen, die Zielgruppe eines Termins einschränken und einen persönlichen Kalenderlink zum Abonnieren erzeugen.

> **Berechtigung:** Termine ansehen kann jedes eingeloggte Mitglied. Termine anlegen, bearbeiten oder löschen, die Tabellenansicht **Liste** sowie Termin-Typen verwalten gibt es nur mit dem Recht **"Termine verwalten"**. Siehst du die entsprechenden Buttons nicht, frag den Administrator unter **Administration → Rollen & Rechte**.

## 1. Ansichten

Unter **Termine → Termine** wählst du oben rechts die Ansicht:

- **Plan** – der Terminplan, gedacht zum Lesen. Ohne das Recht "Termine verwalten" startest du hier.
- **Kalender** – Monats-, Wochen- oder Terminübersicht.
- **Liste** – die Tabelle mit Suche, Sortierung und den Verwaltungsaktionen. Sie gibt es nur mit dem Recht "Termine verwalten", und für diese Personen ist sie auch der Einstieg.

Die zuletzt gewählte Ansicht merkt sich die Seite pro Gerät: Am Handy kann der Plan offen sein, am Rechner die Liste.

In allen Ansichten schränkst du die Termine nach **Projekt** und **Typ** ein; mit **Vergangene (bis 1 Jahr)** blendest du zusätzlich die Termine des letzten Jahres ein. Ohne diesen Haken zeigt die Seite die kommenden Termine und die der letzten zwei Wochen. Zurück zu allen Terminen geht es über **Alle Projekte** und **Alle Typen**.

Termine einer Terminart, die als hervorgehoben markiert ist (z. B. Auftritte, siehe [Termin-Typen](events-event-types)), tragen in Plan und Liste einen farbigen Balken am Rand und heben sich so von den regelmäßigen Proben ab.

## 2. Terminplan

Der Plan zeigt ganz oben den nächsten Termin mit einer relativen Angabe wie „morgen“ oder „in 3 Tagen“. Darunter folgen die Termine nach Monaten gegliedert, jeweils mit Wochentag, Uhrzeit, Ort und Terminart.

![Terminplan mit dem nächsten Termin und Monatsgruppen](images/events/14-plan.png)

Ein Klick auf einen Termintitel öffnet die Detailseite. Ein Wiederholungssymbol kennzeichnet Serientermine.

## 3. Terminliste

Die Liste zeigt dieselben Termine als Tabelle. Projekt, Typ und „Vergangene“ stehen dort in der Werkzeugleiste über der Tabelle, neben Suche, Sortierung und Seitengröße.

![Terminliste mit Werkzeugleiste](images/events/01-list.png)

Jede Zeile zeigt Datum mit Wochentag und Uhrzeit, Titel, Ort, Typ und Zielgruppe. Für die nächsten Tage steht unter dem Datum zusätzlich „in 2 Tagen“ o. ä.; vergangene Termine erscheinen blasser. Der Titel führt zur Detailseite, **Anwesenheit** (falls für dich sichtbar) zur Anwesenheitsliste dieses Termins, und das Menü **…** am Zeilenende enthält die Verwaltungsaktionen.

Hat ein Termin Bemerkungen, steht neben dem Titel ein Hinweis wie **2 Bemerkungen** – in Plan und Liste. Ein Klick darauf springt direkt zu den Bemerkungen auf der Detailseite. Gezählt werden die öffentlichen Bemerkungen und deine eigenen privaten.

## 4. Kalenderansicht

Über **Kalender** oben rechts wechselst du zur Monats-, Wochen- oder Terminübersichtsansicht.

![Kalenderansicht der Termine](images/events/02-calendar.png)

Ein Klick auf einen Termin im Kalender öffnet dessen Detailseite. Mit dem Recht "Termine verwalten" öffnet ein Klick auf einen freien Tag direkt das Formular für einen neuen Termin an diesem Datum. Ganztägige Termine stehen oben im Tag ohne Uhrzeit, mehrtägige als Balken über alle ihre Tage.

## 5. Termin anlegen

Über **Termin erstellen** öffnest du das Formular für einen neuen Termin: Titel, Datum, Beginn und Ende, Typ und optional ein Ort sind Pflicht bzw. gängige Angaben.

- **Datum von / bis**: Für einen Termin an einem Tag lässt du **bis** einfach stehen – es folgt dem Startdatum. Für ein Probenwochenende oder eine Konzertreise trägst du den letzten Tag ein, z. B. Fr bis So mit Beginn 18:00 und Ende 14:00. Ein Termin darf höchstens 31 Tage dauern.
- **ganztägig**: Für einen Termin, dessen Uhrzeit noch nicht feststeht („Blocker“). Die Felder für Beginn und Ende verschwinden; in Liste, Plan und Mails steht „ganztägig“. Sobald die Uhrzeit feststeht, bearbeitest du denselben Termin, nimmst den Haken weg und trägst die Zeiten ein – Zu- und Absagen bleiben dabei erhalten.

![Formular zum Anlegen eines Termins mit Datum von/bis, ganztägig und Zielgruppe](images/events/03-new-event-modal.png)

Zusätzlich kannst du festlegen:

- **Zielgruppe**: Ohne Auswahl gilt der Termin für alle aktiven Mitglieder. Du kannst ihn stattdessen auf bestimmte Projektmitglieder, Rollen, Stimmgruppen oder einzelne Personen einschränken. Diese Zielgruppe bestimmt, wer in der Anwesenheitsliste, bei der Anmeldung und im persönlichen Kalenderabo erscheint.

> **Hinweis:** Die Auswahl der Zielgruppe hat sich geändert. Eine Zielgruppe besteht jetzt aus Zeilen mit den Feldern Rolle, Stimmgruppe, Untergruppe, Projekt und Mitglied: Mehrere Werte in einem Feld genügen einzeln, mehrere Felder müssen alle zutreffen (z. B. „Stimmgruppe Sopran“ **und** „Projekt Frühjahrskonzert“), mehrere Zeilen gelten nebeneinander. Für alle Mitglieder gilt ein Termin nur noch mit dem Häkchen „Alle Mitglieder“; ein neuer Termin startet damit. Diese Seite wird noch überarbeitet.
- **Anwesenheitsliste führen**: Aktiviert die Anwesenheitserfassung für diesen Termin (siehe [Anwesenheit erfassen](events-attendance)).
- **Mitglieder benachrichtigen**: Schickt der Zielgruppe eine Mail über den neuen Termin. Solange der Haken gesetzt ist, heißt der Knopf **Speichern und benachrichtigen**; bei einer reinen Korrektur nimmst du den Haken besser weg.
- **Anmeldung freischalten** (wenn das Anmeldungsmodul aktiv ist): Mitglieder können zu-/absagen (siehe [Anmeldungen](events-registrations)). Erst mit diesem Haken erscheint das Feld für den Anmeldeschluss; bleibt es leer, gilt der Terminbeginn.
- **Termin wiederholen**: Legt eine Serie an – Intervall (täglich/wöchentlich/monatlich/jährlich), bei wöchentlicher Wiederholung zusätzlich die Wochentage, sowie ein Enddatum der Serie. Jeder Serientermin liegt an einem einzigen Tag; das Feld **bis** verschwindet deshalb, sobald du eine Wiederholung wählst. Ganztägige Serien sind möglich.

## 6. Termin bearbeiten und löschen

Mit dem Recht "Termine verwalten" öffnest du in der Liste über das Menü **…** am Zeilenende **Termin bearbeiten** oder **Termin löschen**. Auf der Detailseite gibt es dafür den Knopf **Termin bearbeiten**.

![Formular zum Bearbeiten eines Termins](images/events/04-edit-event.png)

**Mitglieder benachrichtigen** ist beim Bearbeiten nicht vorausgewählt: Meist korrigierst du nur etwas. Willst du die Zielgruppe über eine Verschiebung oder einen neuen Ort informieren, setzt du den Haken bewusst.

Bei Serienterminen erscheint zusätzlich die Option **"Änderungen auf zukünftige Termine der Serie anwenden?"** – ist sie aktiviert, werden deine Änderungen auf alle noch bevorstehenden Termine der Serie übertragen, nicht nur auf den aktuellen.

Darunter wählst du unter **"Was wird übertragen?"** die Bereiche aus, die tatsächlich auf die Folgetermine wirken: Titel und Terminart, Ort, Uhrzeit (samt „ganztägig“), Anmeldung und Anmeldeschluss, Anwesenheitspflicht sowie Zielgruppe. Standardmäßig sind alle angehakt. Nimm den Haken weg, wenn einzelne Termine der Serie bewusst abweichen – etwa eine Generalprobe an einem anderen Ort oder mit engerer Zielgruppe. Nicht angehakte Bereiche bleiben bei den Folgeterminen unverändert.

Der Anmeldeschluss wird bei Serien nie als fester Zeitpunkt übernommen, sondern als **Vorlauf** zum jeweiligen Terminbeginn: Trägst du beim bearbeiteten Termin zwei Tage vorher ein, gilt bei jedem Folgetermin ebenfalls "zwei Tage vorher". Das gilt genauso beim Anlegen einer Serie.

Über **Serie löschen** im Menü **…** der Liste entfernst du alle Termine der Serie ab dem gewählten Termin.

## 7. Termin-Detail und Bemerkungen

Ein Klick auf einen Termintitel – in Plan, Liste oder Kalender – öffnet die Detailseite mit Datum, Ort und den Bemerkungen zu diesem Termin.

![Termin-Detailseite mit Bemerkungen](images/events/05-event-detail.png)

Jedes Mitglied kann Bemerkungen hinzufügen und dabei wählen, ob sie **öffentlich** (für alle mit Zugriff auf den Termin sichtbar) oder **privat** (nur für dich selbst) sind. Deine eigenen Bemerkungen kannst du jederzeit bearbeiten oder löschen, öffentliche wie private. Fremde öffentliche Bemerkungen können nur Personen mit dem Recht "Termine verwalten" moderieren; fremde private Bemerkungen sieht ohnehin niemand außer ihrem Verfasser.

Ist das Modul aktiv und hat deine Rolle das Recht **"Konzertprogramme verwalten"**, steht auf der Detailseite zusätzlich der Knopf **Programm**. Er führt zum Ablauf des Termins, etwa für ein Konzert oder einen Auftritt – siehe [Konzertprogramme](programs).

## 8. Kalender abonnieren

Über den Button **Kalender abonnieren** (auf der Terminseite und auf der Detailseite) erhältst du einen persönlichen, dauerhaften Link im iCal-Format.

![Modal mit dem persönlichen Kalenderabo-Link](images/events/06-calendar-subscription-modal.png)

Kopiere den Link in deine Kalender-App (z. B. als "URL-Kalender abonnieren"). Der Kalender zeigt automatisch nur die für dich relevanten, zukünftigen Termine und aktualisiert sich von selbst, sobald sich Termine ändern.

Die Adresse wird dir nur beim Erzeugen angezeigt. Gespeichert ist danach ausschließlich eine Prüfsumme davon, damit ein Datenbank-Auszug keine funktionierenden Kalenderlinks hergibt – auch nicht für dein bestehendes Abo. Hast du den Link verloren, erzeugst du im selben Fenster eine neue Adresse; die bisherige gilt dann nicht mehr.

### Aufgaben mit im Kalender

Ist das Aufgaben-Modul aktiv, können deine Aufgaben im selben Abo mitkommen. Unter **Profil → Kalender** entscheidest du:

- **Zusammen mit den Terminen in einem Abo** (Voreinstellung) – ein Link genügt, Termine und Aufgaben stehen darin nebeneinander.
- **In einem eigenen Abo** – der Termin-Link bleibt frei von Aufgaben; im Abo-Fenster erscheint zusätzlich ein zweiter Link nur für die Aufgaben.
- **Gar nicht** – Aufgaben bleiben aus beiden Links draußen.

Dazu wählst du die Darstellung: als **ganztägiger Termin** am Fälligkeitstag oder als **Aufgabe mit Fälligkeit**. Apple Kalender und Google Kalender zeigen echte Aufgaben aus abonnierten Kalendern nicht an – wer einen davon nutzt, bleibt besser beim ganztägigen Termin.

Aufgenommen werden nur Aufgaben, die dir zugewiesen sind, ein Fälligkeitsdatum tragen und noch nicht abgeschlossen sind. Beide Links nutzen denselben Zugang: Erzeugst du eine neue Adresse, gilt die alte für Termine **und** Aufgaben nicht mehr.

## 9. Termin-Typen

Jeder Termin trägt einen Typ – Probe, Auftritt, Sitzung –, und dieser Typ bestimmt die Farbe in Plan, Liste und Kalender, den Filter darüber und ob seine Termine hervorgehoben werden. Gepflegt werden die Typen unter **Administration → Termin-Typen**; der Menüpunkt braucht dasselbe Recht wie das Anlegen von Terminen.

![Übersicht der Termin-Typen mit Farbcodierung](images/events/07-event-types.png)

Anlegen, Umbenennen, Umfärben und was beim Löschen mit den bestehenden Terminen passiert, steht in der eigenen Anleitung [Termin-Typen](events-event-types).

## Anleitungen

- [Anwesenheit erfassen](events-attendance) – Anwesenheitslisten je Termin führen und auswerten.
- [Anmeldungen (Zu-/Absagen)](events-registrations) – Wie Mitglieder sich zu Terminen an- und abmelden und wie Vertretungen funktionieren.
- [Termin-Typen](events-event-types) – Kategorien und Farben der Termine anlegen, ändern und löschen.

## Häufige Stolperfallen

- **Serie löschen ist endgültig** – es löscht alle Termine der Serie ab dem gewählten Termin, nicht nur den aktuellen. Liegt der gewählte Termin in der Vergangenheit, trifft es auch die vergangenen Termine der Serie. Mit ihnen verschwinden ihre Anwesenheitslisten und Anmeldungen; die Erfolgsmeldung nennt deshalb Datum und Anzahl der gelöschten Termine.
- **Termin löschen nimmt die Historie mit** – Anwesenheiten und Anmeldungen hängen am Termin und werden zusammen mit ihm entfernt. Soll die Historie erhalten bleiben, verschiebe den Termin, statt ihn zu löschen.
- **Wochentage gelten nur bei wöchentlicher Wiederholung** – bei täglich, monatlich und jährlich haben sie keine Wirkung. Eine monatliche Serie hängt am Tag im Monat des ersten Termins; gibt es diesen Tag in einem Monat nicht (etwa den 31. im Februar), rückt der Termin auf den Monatsletzten und kehrt im nächsten Monat auf den ursprünglichen Tag zurück.
- **Keine Zielgruppe gewählt** bedeutet nicht "niemand", sondern **alle aktiven Mitglieder** – schränke die Zielgruppe bewusst ein, wenn ein Termin nur für einen Teil des Chors gilt.
- **Anmeldeschluss ohne Angabe** fällt automatisch auf den Terminbeginn zurück.
- **Aufgaben als "Aufgabe mit Fälligkeit" bleiben in manchen Kalendern unsichtbar** – Apple und Google verwerfen Aufgaben aus abonnierten Kalendern stillschweigend. Fehlen sie, stelle im Profil auf den ganztägigen Termin um.
