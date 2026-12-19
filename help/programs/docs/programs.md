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

Die Detailseite eines Programms heißt im Kopf wie der Termin und zeigt darunter Datum, Ort und
Projekt. Oben rechts stehen **Zurück** (zur Übersicht), **Zum Termin** und **Löschen**.

![Der Programmplaner](images/programs/03-planner.png)

Jede Zeile unter **Ablauf** zeigt Nummer, Beginn, Art, Titel, Dauer und – falls vorhanden – die
Notiz und die Ausführenden. Eine Zeile gehört zu einer der **Arten** *Lied*, *Lied (extern)*,
*Rede/Moderation*, *Pause*, *Umbau* oder *Sonstiges*.

**Reihenfolge ändern:** Ziehe eine Zeile am Griff links (⋮) an die neue Stelle, oder nutze die
Pfeilknöpfe **nach oben** und **nach unten** in der Zeile. Die Seite lädt dabei nicht neu;
Nummern und Beginnzeiten werden sofort angepasst und die Reihenfolge im Hintergrund
gespeichert. Gelingt das Speichern nicht, lädt die Seite neu und zeigt den gespeicherten Stand.

**Beginn:** Er wird ab dem Terminbeginn aus den Dauern der Punkte davor berechnet. Fehlt bei
einem Punkt die Dauer, sind alle späteren Zeiten nur geschätzt und mit „≈“ markiert. Bei
ganztägigen Terminen gibt es keine Beginn-Spalte.

**Gesamtdauer:** Rechts über der Liste steht **Gesamt**. Fehlen Dauern, nennt die Zeile das
(„1 Punkt ohne Dauer“) – ein Klick darauf springt zum ersten betroffenen Punkt. So täuscht die
Summe keine Vollständigkeit vor.

### Projektlieder, die fehlen

Stehen Lieder des Projekts noch nicht im Programm, zeigt ein blauer Kasten „n Projektlieder
fehlen im Programm“. Je Lied hängt **ans Ende anhängen** nur dieses Lied an; **Alle ans Ende
anhängen** (ab zwei fehlenden Liedern) hängt alle gesammelt an. Ein Lied darf mehrfach im
Programm stehen, etwa als Zugabe – „fehlt“ heißt: kommt kein einziges Mal vor. Lieder vom Typ
*Lied (extern)* zählt der Abgleich nicht mit.

### Markierungen an Liedern

Ein Lied-Punkt, dessen Lied nicht mehr dem Projekt zugeordnet ist, trägt die Marke
**nicht mehr im Projekt**. Wurde das Lied aus dem Repertoire gelöscht, steht dort
**Lied gelöscht**; der Punkt bleibt mit dem zuletzt bekannten Titel erhalten, damit die Lücke
im Ablauf sichtbar ist.

### Projekt ändern

Das Projekt eines Programms lässt sich im Planer nicht frei wechseln. Nur wenn das Projekt
gelöscht wurde, erscheint oben der Hinweis **Projekt gelöscht – bitte neu wählen** mit
Auswahlfeld und **Projekt übernehmen**. Bis dahin ruhen Liedauswahl und Abgleich; die
vorhandenen Punkte bleiben unverändert.

## 4. Punkte bearbeiten und hinzufügen

**Punkt bearbeiten:** Der Stift in der Zeile klappt das Formular darunter auf. **Speichern**
übernimmt die Änderung, **Abbrechen** schließt es wieder.

![Einen Lied-Punkt bearbeiten](images/programs/04-edit-item.png)

**Punkt hinzufügen:** Unter der Liste öffnet **Punkt hinzufügen** dasselbe Formular. Welche
Felder es zeigt, hängt von der **Art** ab:

| Art | Felder |
|---|---|
| Lied | **Lied aus dem Projekt** (Auswahl); Titel, Komponist und Arrangeur kommen aus dem Repertoire |
| Lied (extern) | **Titel**, **Komponist**, **Arrangeur**, **Dauer** – für Stücke, die nicht in eurem Repertoire stehen, etwa die Lieder eines Gastchors |
| Rede/Moderation, Pause, Umbau, Sonstiges | **Titel**, **Dauer** |

Bei jeder Art gibt es außerdem:

- **Ausführende** – leer lassen, wenn ihr allein singt; sonst z. B. „Chor XY“ oder „beide
  Chöre“. Sie stehen hinter dem Titel und erscheinen im Programmheft.
- **Notiz** – intern, auch für Technik-Hinweise; erscheint nie im Programmheft.
- **Im Programmheft** – Häkchen, ob der Punkt im Programmheft steht. Beim Anlegen ist es für
  *Umbau* und *Sonstiges* aus, für alle anderen Arten an; danach kannst du es frei setzen. Punkte
  ohne Häkchen tragen in der Liste den Vermerk „nicht im Programmheft“.

Hat das Programm kein Projekt (gelöscht), lässt sich die Art *Lied* nicht wählen; *Lied
(extern)* und die freien Arten gehen weiter.

![Punkt hinzufügen](images/programs/05-add-item.png)

Der Papierkorb in der Zeile entfernt einen Punkt nach einer Rückfrage.

## 5. Liedlängen

Die **Dauer** eines Liedes gehört dem Repertoire (siehe [Lied bearbeiten](repertoire-songs)).
Im Planer zeigt ein Lied-Punkt diese Dauer; fehlt sie, steht **Dauer fehlt** an der Zeile und
das Lied zählt in der Gesamtdauer als „ohne Dauer“. Trägst du beim Bearbeiten oder Hinzufügen
eines Lieds eine Dauer ein, wird sie ins Repertoire zurückgeschrieben – aber nur mit dem Recht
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

**Löschen** oben rechts im Planer entfernt das Programm samt allen Punkten nach einer
Rückfrage. Der Termin und die Lieder im Repertoire bleiben unberührt. Wird ein **Termin**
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
