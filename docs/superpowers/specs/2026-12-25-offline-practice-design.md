# Offline üben – Design

Stand: 2026-12-25

## Warum

Ausgangspunkt war der Wunsch, eine native App (Flutter) auszuprobieren. Sie scheidet aus: Im
Chor gibt es Apple-Geräte, und der Weg über Apple-Konto und Mac ist nicht gewollt. Der größte
Mehrwert einer nativen App – Noten und Übungsdateien ohne Netz – geht auch in der vorhandenen
PWA, für Android und iPhone zugleich.

## Ziele

- Ein Mitglied lädt das Probenmaterial eines Projekts auf sein Gerät und kann ohne Netz Noten
  ansehen sowie Übe-Audio und MIDI abspielen.
- Vor dem Laden sieht es, wie viel Platz und Datenvolumen das braucht.
- Es ist immer klar, ob ein Projekt vollständig auf dem Gerät liegt.

## Nicht-Ziele

- Steuerung am Sperrbildschirm.
- Termine, Umfragen oder andere Bereiche offline; Schreiben ohne Netz.
- Links zu externen Seiten offline.
- Filter nach Stimme: Die Stimme steht nur im Dateinamen, ohne Konvention.
- Ein Hilfethema (nur auf ausdrückliche Anforderung).

## Anti-Ziele

- Ein halb geladenes Projekt darf nie als offline verfügbar erscheinen.
- Der Service Worker darf den übrigen Betrieb nicht verändern: Mit Netz kommt jede Seite
  weiterhin frisch vom Server.
- Kein Laden großer Datenmengen ohne Knopfdruck.
- Keine persönlichen Seiteninhalte, CSRF-Token oder WebDAV-Zugangswörter im Speicher.

## Ansätze

1. **Eigene Offline-Seite** – Dateien, Liederliste und eine schlanke Seite liegen auf dem
   Gerät. Mehr neue Oberfläche, dafür klar getrennt vom übrigen Betrieb. **Gewählt.**
2. **Probenmaterial-Seite zwischenspeichern** – weniger neue Oberfläche, aber die Seite enthält
   persönliche Daten, CSRF-Token und zeitweise das WebDAV-Zugangswort; offline wären viele
   Knöpfe tot. Verworfen.
3. **Native App** – siehe oben. Verworfen.

## Mit Georg festgelegt

- Auswahl je Projekt und Dateiart, mit Größenangabe.
- Geänderte Dateien werden angezeigt, geladen wird erst auf Knopfdruck.
- Abmelden löscht alles vom Gerät.
- Wer nicht mehr im Projekt ist, verliert dessen Dateien beim nächsten Öffnen von
  „Probenmaterial“ mit Netz.
- Zu wenig Platz oder ein abgebrochenes Laden wird klar gemeldet.

## Oberfläche

### Probenmaterial (`/downloads`)

Oben im aufgeklappten Projekt:

```
[⤓ Offline verfügbar machen]
   ☑ Noten       38 MB
   ☑ Übe-Audio  410 MB
   ☑ MIDI         1 MB
   [Speichern]
```

| Zustand | Anzeige |
|---|---|
| lädt | „12 von 48 Dateien“, Balken, „Abbrechen“; Hinweis, die Seite offen zu lassen |
| vollständig | „Offline · 449 MB“, „Aktualisieren“ nur bei Änderungen, „Entfernen“ |
| unvollständig | „Nicht vollständig geladen“, „Fortsetzen“, „Entfernen“ |
| veraltet | „3 Dateien geändert“, „Aktualisieren“; bei einer neuen Dateiart erst die Auswahl mit Größen |

- Angeboten werden nur Arten, die das Projekt hat. „Weitere Dateien“ sind wählbar, aber nicht
  vorausgewählt.
- Ohne Service Worker oder Cache-Speicher erscheint der Bereich nicht.
- Sobald etwas gespeichert ist, führt ein Link zur Offline-Seite. Er hilft auch bei schwachem
  Netz, wenn die normale Seite hängt.

### Offline-Seite (`/offline`)

- Eigene, schlanke Vorlage ohne Navigation, Name der Person und CSRF-Token. Sie ist ohne
  Anmeldung abrufbar, weil sie selbst keine Daten enthält; die Liste baut JavaScript aus dem
  Gerätespeicher auf.
- Zeigt die Projekte mit Liedern und Dateigruppen wie auf „Probenmaterial“, dieselbe
  Notenvorschau und dieselben Abspieler. Fehlen Dateien, steht „Nicht vollständig geladen“ dabei,
  und das Vorhandene bleibt nutzbar.
- Ist nichts gespeichert, sagt sie das. „Erneut verbinden“ führt zum Dashboard.
- Schlägt ein Seitenaufruf wegen fehlender Verbindung fehl, zeigt der Service Worker diese Seite,
  sofern sie auf dem Gerät liegt. Fehlerantworten des Servers (auch Wartung) bleiben unberührt.

## Technik

### Server

- `GET /downloads/offline-manifest` (angemeldet, JSON): Kennung der Person und alle Projekte, in
  denen sie mitsingt, mit Liedern, Gruppen und Dateien (`id`, `kind`, `label`, `name`, `mime`,
  `size`). Projektabfrage und Gliederung teilen sich Seite und Route, damit beide dasselbe zeigen
  (`RehearsalFileGroups` bleibt die einzige Quelle).
- Dateien kommen über das vorhandene `/attachments/{id}/preview` beziehungsweise für Typen ohne
  Vorschau über `/download`. Die Rechteprüfung bleibt damit unverändert.
- Keine Schemaänderung. Neue Seed-Daten sind nicht nötig, weil nichts auf dem Server gespeichert
  wird.

### Gerät

- Zwei Cache-Speicher: Oberfläche (Offline-Seite, Styles, Skripte, Schriften, pdf.js, Tone) und
  Dateien. Dazu ein Verzeichnis mit Kennung der Person, Projekten, Auswahl und Zustand.
- Die Oberfläche wird erst beim ersten Speichern geladen (rund 5 MB, überwiegend pdf.js). Wer die
  Funktion nicht nutzt, lädt nichts. Nach einem Update der Anwendung wird sie beim Öffnen von
  „Probenmaterial“ erneuert, wenn Projekte gespeichert sind.
- Anhänge ändern ihren Inhalt nicht; eine ersetzte Datei bekommt eine neue ID. Ein Vergleich der
  IDs genügt deshalb, um Änderungen zu erkennen.
- Geladen wird nacheinander. Eine Datei zählt nur, wenn die Antwort erfolgreich war, nicht auf die
  Anmeldung umgeleitet wurde und die erwartete Größe hat. Vollständig wird ein Projekt erst nach
  der letzten Datei. Ist eine einzelne Datei unbrauchbar, laden die übrigen weiter, und sie wird
  beim Namen genannt.
- Beim Aktualisieren bleibt der bisherige Stand nutzbar, bis der neue vollständig ist.
- Dateien, die mehrere Projekte teilen, liegen einmal auf dem Gerät und verschwinden erst mit dem
  letzten Projekt, das sie braucht.
- Vor dem Laden wird der freie Platz geschätzt und dauerhafter Speicher angefragt. Beides ist nur
  eine Hilfe: Meldet der Browser beim Schreiben „voll“, gilt das.

### Service Worker

- Fängt nur drei Dinge ab: gescheiterte Seitenaufrufe, gespeicherte Anhänge und Dateien der
  Offline-Oberfläche. Push bleibt unverändert.
- Gespeicherte Anhänge kommen zuerst vom Gerät, auch mit Netz. Das spart Datenvolumen und hilft
  bei schwacher Verbindung.
- Range-Anfragen beantwortet er selbst mit 206 und dem passenden Ausschnitt; ohne das spielt
  Safari Audio nicht ab.
- Dateien der Offline-Oberfläche liefert er nur aus dem Speicher, wenn das Netz fehlt oder die
  Offline-Seite sie anfordert.

### Zugriff und Löschen

- Nach einer echten Abmeldung setzt der Server das Cookie `offline_purge`, auch bei der Abmeldung
  über eine angeschlossene Anwendung. Das eigene Abmeldeformular setzt es zusätzlich im Browser,
  weil der Server ein Formular mit abgelaufener Sitzung vorher abweist. Die nächste eigene Seite – meist die Anmeldung – löscht
  daraufhin beide Speicher und das Verzeichnis. Der Service Worker löscht nicht selbst: Er sähe
  nur die Anfrage, und die kann auch eine fremde Seite abschicken.
- Meldet sich auf demselben Gerät eine andere Person an, werden fremde Daten auf der ersten Seite
  nach der Anmeldung gelöscht. Dafür steht die Benutzerkennung im angemeldeten Layout.
- Eine bloß abgelaufene Sitzung löscht nichts; sonst wäre das Material gerade dann weg, wenn man
  es braucht.
- **Grenze:** Ein Gerät, das nie wieder online geht, behält seine Dateien. Das ist wie bei
  heruntergeladenen Dateien.

## Randbedingungen

- iPhone und iPad können gespeicherte Daten bei Platzmangel oder langer Nichtnutzung löschen. Die
  Seite prüft deshalb, ob die Dateien wirklich da sind, und zeigt das Projekt sonst als
  unvollständig.
- Speicher von Safari-Tab und Home-Bildschirm-App sind auf iOS getrennt. Der Bereich weist im
  Safari-Tab darauf hin, zuerst die installierte App zu öffnen.
- Alles bleibt auf der eigenen Herkunft; die CSP ändert sich nicht.

## Tests

- **PHP-Feature:** Die Dateiliste enthält nur eigene Projekte, stimmt mit der Seite überein und
  verlangt eine Anmeldung; die Offline-Seite enthält weder Token noch Personendaten.
- **JavaScript (`tests/js`):** Range-Ausschnitte, Vollständigkeit, Abbruch und Fortsetzen, voller
  Speicher, Umleitung auf die Anmeldung, geteilte Dateien, Änderungen erkennen, Löschen bei
  Abmeldung und Personenwechsel.
- **Headless-Sichtprüfung im ddev-Container:** speichern, Netz trennen, Noten öffnen, Audio
  abspielen.
- **Von Hand am echten iPhone:** Audio abspielen und spulen, Verhalten der installierten App ohne
  Netz. Das lässt sich hier nicht ersetzen.

## Offen für die Umsetzung

Aufteilung der Skripte, genaue Namen der Speicher, Format des Verzeichnisses und Feinschliff der
Oberfläche im Rahmen von `DESIGN.md`.
