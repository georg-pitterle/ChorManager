# Konzertprogramme

Mit dem Programmplaner legst du den Ablauf eines Konzerts oder Auftritts fest: die Lieder aus
dem Repertoire in einer Reihenfolge, dazu Moderation, Pausen und Umbauten. ChorManager rechnet
Gesamtdauer und ungefähre Beginnzeiten mit und erzeugt zwei Ausdrucke: eine **Planung** für
Chorleitung und Bühne und ein **Programmheft** als Vorlage für den Druck.

> **Berechtigung:** Alle Seiten des Programmplaners verlangen das Recht
> **"Konzertprogramme verwalten"**. Dieses Recht gibt es nur, wenn das Modul in eurer
> Installation aktiv ist. Siehst du den Menüpunkt **Programme** nicht, frag den Administrator
> unter **Administration → Rollen & Rechte**. Weitere Rechte brauchst du nicht, um Lieder aus dem
> Repertoire anzuhängen. Nur wer zusätzlich **"Repertoire verwalten"** hat, kann beim
> Bearbeiten eines Lieds dessen Dauer ins Repertoire zurückschreiben (siehe Abschnitt 5).

Pro Termin gibt es höchstens ein Programm. Es gehört fest zu einem **Projekt**; Lieder aus der
Bibliothek kommen nur aus diesem Projekt.

## 1. Übersicht

Klickpfad: **Noten & Dateien → Programme**. Der Menüpunkt erscheint nur, wenn das Modul aktiv
ist und deine Rolle das Recht **"Konzertprogramme verwalten"** hat.

Die Tabelle zeigt je Programm den Termin (Link zum Planer), Datum, Projekt, die Zahl der
Punkte und die Gesamtdauer. Fehlt bei Punkten die Dauer, steht darunter „n Punkte ohne Dauer“.
Standardmäßig siehst du die Programme **kommender** Termine; **Vergangene Termine** oben rechts
wechselt zu den früheren, **Kommende Termine** wieder zurück.

![Übersicht der Programme](images/programs/01-list.png)

Ein neues Programm legst du nicht hier an, sondern am Termin (nächster Abschnitt).

## 2. Programm anlegen

Öffne den Termin (**Termine** → Titel anklicken). Mit dem Recht **"Konzertprogramme verwalten"**
steht dort der Knopf **Programm**. Hat der Termin noch keins, führt er zum Anlegen; sonst
direkt in den Planer.

![Programm anlegen](images/programs/02-create.png)

1. **Projekt** wählen. Nennt die Zielgruppe des Termins genau ein Projekt, ist es schon
   vorausgewählt. Aus diesem Projekt kommen die Lieder. Das Projekt bleibt fest, auch wenn du
   später die Zielgruppe des Termins änderst.
2. Unter **Beginnen mit** wählen:
   - **Allen Liedern des Projekts** – alle Projektlieder, alphabetisch; umsortiert wird danach im Planer.
   - **Leerem Programm** – du fügst alles selbst hinzu.
   - **Kopie eines anderen Programms** – übernimmt alle Punkte eines bestehenden Programms
     (Auswahlliste **Programm zum Kopieren**). Diese Möglichkeit erscheint nur, wenn es schon
     ein Programm gibt. Stammen kopierte Lieder nicht aus dem gewählten Projekt, markiert sie
     der Planer (siehe Abschnitt 4).
3. **Programm anlegen** öffnet den Planer.

## 3. Der Planer

Die Detailseite eines Programms heißt im Kopf wie der Termin und zeigt darunter „Programm“,
Datum, Ort und Projekt. Oben rechts stehen **Zurück** (zur Übersicht) und **Zum Termin**.

![Der Programmplaner](images/programs/03-planner.png)

Links steht die **Palette** mit allem, was du einfügen kannst, rechts der **Ablauf**. Jede Zeile
im Ablauf zeigt Nummer, Beginn, Titel und Dauer, darunter Komponist, Ausführende und den Anfang
der Notiz. Die **Art** – *Lied*, *Lied (extern)*, *Rede/Moderation*, *Pause*, *Umbau* oder
*Sonstiges* – steht klein vor dem Titel; bei Liedern aus dem Projekt fehlt sie.

**Reihenfolge ändern:** Ziehe eine Zeile am Griff links (⋮) an die neue Stelle, oder öffne die
Zeile und nutze **nach oben** und **nach unten**. Die Seite lädt dabei nicht neu; Nummern und
Beginnzeiten werden sofort angepasst und die Reihenfolge im Hintergrund gespeichert. Gelingt
das Speichern nicht, lädt die Seite neu und zeigt den gespeicherten Stand.

**Beginn:** Er wird ab dem Terminbeginn aus den Dauern der Punkte davor berechnet. Fehlt bei
einem Punkt die Dauer, sind alle späteren Zeiten nur geschätzt und mit „≈“ markiert. Bei
ganztägigen Terminen gibt es keine Beginn-Spalte.

**Kopfzeile:** Rechts über dem Ablauf stehen **Gesamt**, das berechnete **Ende** und – wenn der
Termin eines hat – **Termin bis**. Fehlen Dauern, nennt die Zeile darunter das („≈ geschätzt:
1 Punkt ohne Dauer“); ein Klick darauf springt zum ersten betroffenen Punkt. Endet das Programm
nach dem Terminende, warnt ein Hinweis „Programm endet n min nach Terminende“.

**Pausen teilen das Programm:** Über jeder Pause steht die Dauer des Teils davor („1. Teil ·
42 min“), unter dem Ablauf die des letzten Teils. Die Pause selbst zählt in keinen Teil, nur in
die Gesamtzeit.

### Projektlieder in der Palette

Unter **Projektlieder** stehen die Lieder des Projekts, die noch nicht im Programm sind, jeweils
mit ihrer Dauer. Fügst du eines ein, verschwindet es aus der Palette; entfernst du es wieder aus
dem Ablauf, taucht es dort wieder auf. Stehen alle im Programm, zeigt die Palette „Alle
Projektlieder im Programm“. Ab zwei offenen Liedern hängt **Alle Projektlieder anhängen** sie
gesammelt ans Ende. Ein Lied darf mehrfach im Programm stehen, etwa als Zugabe: Füge dafür einen
Punkt ein und stelle in der offenen Zeile die Art auf *Lied* und das gewünschte Lied.

### Markierungen an Liedern

Ein Lied-Punkt, dessen Lied nicht mehr dem Projekt zugeordnet ist, trägt die Marke
**nicht mehr im Projekt**. Wurde das Lied aus dem Repertoire gelöscht, steht dort
**Lied gelöscht**; der Punkt bleibt mit dem zuletzt bekannten Titel erhalten, damit die Lücke
im Ablauf sichtbar ist.

### Projekt ändern

Das Projekt eines Programms lässt sich im Planer nicht frei wechseln. Nur wenn das Projekt
gelöscht wurde, erscheint oben der Hinweis **Projekt gelöscht – bitte neu wählen** mit
Auswahlfeld und **Projekt übernehmen**. Bis dahin ruhen die Projektlieder in der Palette; die
vorhandenen Punkte bleiben unverändert.

## 4. Punkte einfügen und bearbeiten

**Einfügen:** Tippe in der Palette auf eine Art oder ein Projektlied. Im Ablauf erscheinen dann
zwischen allen Zeilen Stellen **hier einfügen** – tippe auf die gewünschte. **Abbrechen** oder
die Escape-Taste beenden das, ohne etwas einzufügen. Am Computer kannst du einen Eintrag auch
direkt aus der Palette an die Stelle im Ablauf ziehen.

![Einfügestellen nach der Wahl von „Pause“](images/programs/05-insert.png)

Was dann passiert, hängt von der Art ab:

- **Projektlied, Pause, Umbau, Rede/Moderation** werden sofort gespeichert und öffnen sich zum
  Bearbeiten. Ein Titel ist bei Pause, Umbau und Rede freiwillig; ohne Titel steht dort die Art,
  auch im Programmheft – praktisch etwa für eine Moderation, bei der nur die Ausführenden zählen.
- **Lied (extern)** und **Sonstiges** brauchen einen Titel. Es erscheint zuerst nur ein
  Titelfeld; gespeichert wird, sobald dort etwas steht und du das Feld verlässt oder Enter
  drückst. **Verwerfen** nimmt den Entwurf wieder weg.

Am Handy liegt die Palette als Leiste **Punkt einfügen** am unteren Rand und klappt beim
Antippen auf. Sobald du einen Eintrag wählst, klappt sie zu und gibt den Blick auf die
Einfügestellen frei.

**Bearbeiten:** Ein Klick auf eine Zeile klappt sie auf; es ist immer nur eine Zeile offen.
Jede Änderung wird gespeichert, sobald du ein Feld verlässt – einen Speichern-Knopf gibt es
nicht. **Fertig** klappt die Zeile wieder zu.

![Einen Lied-Punkt bearbeiten](images/programs/04-edit-item.png)

Welche Felder eine Zeile zeigt, hängt von der **Art** ab:

| Art | Felder |
|---|---|
| Lied | **Lied aus dem Projekt** (Auswahl); Titel, Komponist und Arrangeur kommen aus dem Repertoire |
| Lied (extern) | **Titel**, **Komponist**, **Arrangeur**, **Dauer** – für Stücke, die nicht in eurem Repertoire stehen, etwa die Lieder eines Gastchors |
| Rede/Moderation, Pause, Umbau, Sonstiges | **Titel**, **Dauer** |

Bei jeder Art gibt es außerdem:

- **Ausführende** – wer singt, spielt oder spricht, z. B. „Chor XY“, „beide Chöre“ oder bei
  einer Rede die Person, die redet. Leer heißt: euer Chor. Die Ausführenden stehen unter dem
  Titel und erscheinen im Programmheft.
- **Notiz** – intern, auch für Technik-Hinweise; erscheint nie im Programmheft.
- **Im Programmheft** – Häkchen, ob der Punkt im Programmheft steht. Beim Einfügen ist es für
  *Umbau* und *Sonstiges* aus, für alle anderen Arten an; danach kannst du es frei setzen. Punkte
  ohne Häkchen tragen in der Liste den Vermerk „nicht im Programmheft“.

Ist eine Eingabe ungültig – etwa eine Dauer, die keine Minuten:Sekunden sind –, wird das Feld
rot und nennt den Grund; dein Wert bleibt stehen, damit du ihn nur korrigieren musst. Ohne
Verbindung zeigt die Zeile **Nicht gespeichert – erneut versuchen**.

**Entfernen:** In der offenen Zeile entfernt **Entfernen** den Punkt ohne Rückfrage. Über dem
Ablauf steht dann für einige Sekunden **Entfernt · Rückgängig**; ein Klick holt den Punkt mit
allen Angaben an dieselbe Stelle zurück.

## 5. Liedlängen

Die **Dauer** eines Liedes gehört dem Repertoire (siehe [Lied bearbeiten](repertoire-songs)).
Im Planer zeigt ein Lied-Punkt diese Dauer; fehlt sie, steht **Dauer fehlt** an der Zeile und
das Lied zählt in der Gesamtdauer als „ohne Dauer“. Trägst du in der offenen Zeile eines Lieds
eine Dauer ein, wird sie ins Repertoire zurückgeschrieben – aber nur mit dem Recht
**"Repertoire verwalten"**. Ohne dieses Recht steht dort der Hinweis, dass die Länge im
Repertoire gepflegt wird.

## 6. Ausgabe: Planung und Programmheft

Unter der Liste, im Bereich **Ausgabe**:

![Ausgabe mit Programmheft-Text](images/programs/06-output.png)

- **Planung als PDF** – das Arbeitsblatt für Chorleitung und Bühne: jeder Punkt mit Nummer,
  Beginn, Art, Titel, Komponist/Arrangeur, Ausführenden, Notiz und Dauer, am Ende die
  Gesamtdauer.
- **Programmheft als PDF** – nur die Punkte mit Häkchen **Im Programmheft**, in Reihenfolge:
  Titel, Komponist und Arrangeur (bei Liedern) und, falls gesetzt, die Ausführenden. Keine
  Dauern, Uhrzeiten oder Notizen. Das ist die Vorlage für den Grafiker.
- **Als Text kopieren** – derselbe Inhalt wie das Programmheft als Text in der Zwischenablage.
  **Programmheft-Text ansehen** zeigt ihn zum Nachlesen.

Die PDFs werden beim Klick erzeugt und heruntergeladen; sie spiegeln immer den aktuellen Stand.
Mitglieder sehen das Programm nicht; wer es verteilen will, legt das PDF z. B. in der
Dateiablage ab.

## 7. Programm löschen

**Programm löschen** ganz unten im Planer, unter der Ausgabe, entfernt das Programm samt allen
Punkten nach einer Rückfrage. Der Termin und die Lieder im Repertoire bleiben unberührt. Wird ein **Termin**
gelöscht, verschwindet auch sein Programm.

## Häufige Stolperfallen

- **Kein Menüpunkt „Programme“:** Das Modul ist nicht aktiv oder deiner Rolle fehlt das Recht
  **"Konzertprogramme verwalten"**. Frag den Administrator.
- **Falsches Projekt gewählt:** Das Projekt lässt sich später nicht ändern, solange es existiert.
  Lösche in diesem Fall das Programm und lege es neu an.
- **Ein Lied lässt sich nicht auswählen:** Es muss dem Projekt des Programms zugeordnet sein
  (siehe [Lied bearbeiten](repertoire-songs), Projektzuordnungen). Lieder außerhalb des
  eigenen Repertoires trägst du als *Lied (extern)* ein.
- **Beginnzeiten mit „≈“:** Davor fehlt bei einem Punkt die Dauer – trag sie nach, dann stimmen
  die Zeiten.
