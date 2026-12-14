# Push-Benachrichtigungen – Design

Stand: 2026-12-14

## Warum

Die Mitglieder ignorieren Mails. Wichtige Anlässe – ein abgesagter Termin, eine Umfrage, die
bald endet – kommen deshalb nicht an. Push-Nachrichten erreichen die Leute direkt am Gerät
(Handy-Sperrbildschirm, Desktop-Benachrichtigung).

Push ist ein **dritter Kanal** neben Mail und Glocke. Er **ersetzt die Mail nicht**: Wer Push
bekommt, bekommt die Mail weiterhin, sofern nicht im Profil abbestellt.

## Ziele

- Jeder Anlass aus `NotificationType` (inklusive der neuen Anmelde-Erinnerung, siehe unten) kann zusätzlich per Push kommen, je Person und Anlass
  abschaltbar – wie heute Mail und Glocke.
- Standardmäßig an für Push: alle Anlässe der Gruppen **Umfragen** (`polls`), **Termine**
  (`events`) und **Sponsoring** (`sponsoring`) – auch Umfrage-Anlässe, die künftig dazukommen.
  Standardmäßig aus: **Aufgaben** und **Projekte**. Mail- und Glocken-Vorgaben bleiben, wie sie
  sind.
- Mitglieder kommen mit einem Klick zu Push: über eine Leiste oben im Inhalt und über einen
  Schalter im Profil.
- Ein Klick auf die Nachricht öffnet dieselbe Seite wie der Glocken-Eintrag.

## Nicht-Ziele

- Keine Übersicht für die Verwaltung, wer Push eingeschaltet hat.
- Mail wird nicht unterdrückt, wenn Push zugestellt wurde.
- Keine native App; Push läuft über die vorhandene PWA (Web Push).
- Kein Hilfethema in dieser Runde (wird nur auf ausdrückliche Anforderung erstellt).

## Anti-Ziele

- **Push darf nicht zur zweiten ignorierten Mailflut werden.** Wer die Browser-Erlaubnis
  einmal verweigert, ist kaum zurückzuholen. Deshalb die knappe Vorgabe oben und keine
  Nachfrage beim Seitenaufruf.
- Kein Skript, kein SDK und keine Ressource von fremden Servern im Browser
  (Sicherheitsregel). Kein externer Push-Anbieter (OneSignal, Firebase-SDK).
- Das Speichern eines Termins darf nicht auf Push-Dienste warten.

## Randbedingungen

- **iPhone/iPad:** Web Push nur, wenn ChorManager zum Home-Bildschirm hinzugefügt wurde
  (iOS 16.4+). Im Safari-Tab gibt es keine `PushManager`-Schnittstelle.
- **Browser-Erlaubnis** darf nur auf eine Nutzeraktion hin angefragt werden.
- **Push-Dienste der Browserhersteller** (Google FCM, Apple, Mozilla) stellen zu. Der Inhalt
  ist Ende-zu-Ende verschlüsselt (RFC 8291); der Dienst sieht nur Metadaten. Das ist
  serverseitiger Versand, kein Nachladen im Browser – die Sicherheitsregel bleibt gewahrt.
- Ohne VAPID-Schlüssel in der Umgebung ist Push auf dieser Installation **nicht verfügbar**:
  keine Leiste, kein Profilschalter, nichts wird eingereiht.
- Die Live-Instanz bekommt neue Einträge in der `.env` (siehe Betrieb).

## Ansätze

1. **Bibliothek `minishlink/web-push` plus eigene Warteschlange** – Verschlüsselung und
   Versand über die gängige PHP-Bibliothek; `NotificationService` reiht ein, ein Skript
   versendet im Takt des vorhandenen Mail-Workers. Speichern bleibt schnell,
   Wiederholungen sind möglich, keine Änderung am Docker-Setup. Verzögerung bis ~20 s wie
   bei der Mail. **Gewählt.**
2. **Bibliothek, sofort senden** – weniger Code, aber das Formular wartet auf alle
   Push-Dienste, und Fehlschläge werden nicht wiederholt. Verworfen.
3. **Verschlüsselung selbst bauen** – keine Abhängigkeit, aber selbstgeschriebene
   Kryptografie, deren Fehler sich nur als still verworfene Nachrichten zeigen. Verworfen.

Ein externer Push-Anbieter mit Browser-SDK schied von vornherein aus (Sicherheitsregel).

## Entscheidungen

### Kanal und Vorgaben

- `NotificationChannel::PUSH = 'push'`, aufgenommen in `NotificationChannel::all()`.
- Die Vorgabe „an/aus“ gilt künftig **je Kanal**. Mail und Glocke behalten die heutige
  Vorgabe des Anlasses (`default`); für Push leitet sich die Vorgabe aus der **Gruppe** ab:
  `polls`, `events`, `sponsoring` → an; `tasks`, `projects` → aus. Damit sind neue
  Umfrage-Anlässe automatisch an.
  `NotificationType::defaultEnabled($type)` bekommt dafür den Kanal als Parameter; alle
  Stellen, die die Vorgabe lesen (`withoutOptedOut()`, `wantsNotification()`,
  `settingsFor()`, `storeSettings()` – letztere löscht Zeilen, die der Vorgabe entsprechen),
  nutzen die kanalbezogene Fassung.
- Modul- und Verwaltungsschalter gelten weiter für alle Kanäle gemeinsam (unverändert).
- `NotificationService::notify()` reiht nach Glocke und Mail die Push-Sendungen ein. Ein
  Fehler beim Push-Einreihen wird geloggt und reißt Mail und Glocke nicht mit (wie heute
  bei der Glocke). Inhalt der Nachricht ist das vorhandene `InAppMessage`: `title`, `body`,
  `link`.

### Geräte (`push_subscriptions`)

- Ein Eintrag je Browser/Gerät: `id`, `user_id` (FK, löscht mit), `endpoint` (Text),
  `endpoint_hash` (SHA-256, eindeutig), `public_key` (p256dh), `auth_token`,
  `user_agent` (gekürzt, zur Anzeige), `created_at`, `last_success_at`.
- Anmelden ist ein Upsert über `endpoint_hash`: Meldet sich auf demselben Browser eine
  andere Person an und schaltet Push ein, wandert der Eintrag zu ihr.
- Der Endpoint muss `https://` sein; Schlüssel werden auf Base64url und Länge geprüft.
- Meldet der Push-Dienst 404 oder 410, wird der Eintrag gelöscht.
- **Das Abo folgt der angemeldeten Person** (Entscheidung Georg):
  - Hat der Browser ein Abo, meldet das Layout-Skript es bei Seitenaufrufen an
    `POST /profile/push-subscriptions` (Upsert auf die angemeldete Person). Gedrosselt,
    z. B. einmal je Sitzung über `sessionStorage` – *Drosselung dem Builder überlassen*.
    Meldet sich auf einem Gerät jemand anderes an, gehen die Nachrichten ab dann an diese
    Person; auch nach abgelaufener Sitzung oder OIDC-Logout.
  - Klick auf „Abmelden“ löscht nur den Eintrag am Server; das Browser-Abo bleibt. Nach
    dem nächsten Login meldet der Abgleich das Gerät von selbst wieder an – ohne Klick,
    ohne Rückfrage des Browsers.
  - „Auf diesem Gerät aus“ im Profil kündigt das Browser-Abo **und** löscht den Eintrag;
    dann gibt es nichts mehr abzugleichen.
  - Bewusst hingenommen: Ist die Sitzung abgelaufen und hat sich niemand Neues angemeldet,
    bekommt das Gerät weiter die Nachrichten der letzten Person.

### Warteschlange (`push_queue`)

- Eine Zeile **je Gerät und Nachricht**: `id`, `push_subscription_id` (FK, löscht mit),
  `notification_type`, `payload` (JSON: `title`, `body`, `url`, `tag`), `status`,
  `attempts`, `max_attempts` (3, wie bei der Mail), `next_attempt_at`, `last_error`,
  `created_at`, `sent_at`. Je Gerät, damit ein vorübergehender Fehler bei einem Gerät
  nicht die anderen erneut beliefert.
- `bin/process_push_queue.php` versendet fällige Zeilen über `WebPush::queueNotification()`
  und `flush()` in Stapeln. Wiederholung mit wachsendem Abstand nach dem Vorbild der
  Mail-Warteschlange. Versendete Zeilen werden nach einer Frist gelöscht (Frist dem Builder
  überlassen, Vorbild Mail-Warteschlange).
- `bin/mail-queue-worker.sh` ruft das Skript in derselben Schleife nach
  `process_mail_queue.php` auf, ebenfalls mit `|| true`. Kein neuer Prozess, keine
  Änderung an Dockerfile oder Compose.
- Der Bibliotheksaufruf liegt hinter einer kleinen Schnittstelle (`PushSender`), damit
  Tests ohne Netz auskommen.
- Push-Parameter: TTL 24 h, `urgency` normal, `topic`/`tag` aus Anlass + Objekt, damit eine
  spätere Nachricht zum selben Termin die ältere auf dem Gerät ersetzt.

### Service Worker (`public/sw.js`)

- `push`: Nutzlast lesen, `showNotification(title, { body, icon, badge, tag, data: { url } })`.
  Icon und Badge aus den vorhandenen PWA-Icons.
- `notificationclick`: Nachricht schließen; die URL nur übernehmen, wenn sie zur eigenen
  Origin gehört. Ein offenes ChorManager-Fenster fokussieren und dorthin navigieren, sonst
  `clients.openWindow(url)`.
- Keine Caching-Logik (unverändert nicht Teil des Service Workers).

### Leiste „Benachrichtigungen auf dieses Gerät“

- Oben im Inhalt, im Stil der Installationsleiste (`install-banner.js`), eigenes Skript.
  Text: „Benachrichtigungen auf dieses Gerät holen“, Knöpfe „Einschalten“ und
  „Nicht mehr anzeigen“ (Wunsch im `localStorage`, Server braucht ihn nicht).
- Sichtbar nur, wenn: angemeldet, Push auf der Installation verfügbar, Browser kann Push,
  `Notification.permission` nicht `denied`, auf diesem Gerät noch kein Abo, nicht
  weggeklickt.
- iPhone/iPad im Browser (nicht installiert): Die Leiste erscheint nicht; die vorhandene
  Installationsleiste übernimmt. Nach dem Installieren erscheint im installierten
  ChorManager die Push-Leiste. Es steht nie mehr als eine der beiden Leisten da.
  *Meine Entscheidung.*
- Android/Desktop, nicht installiert, beide Leisten möglich: **Push zuerst**, weil Push das
  Ziel dieser Runde ist. Die Installationsleiste erscheint erst, wenn Push eingeschaltet
  oder weggeklickt ist – beim nächsten Seitenaufruf. Beide Leisten nutzen dieselbe
  Entscheidungsfunktion. *Meine Entscheidung.*
- „Einschalten“: Erlaubnis anfragen → `pushManager.subscribe()` mit dem öffentlichen
  VAPID-Schlüssel (aus einem `data-*`-Attribut im Layout) → `POST` an den Server mit
  CSRF-Token. Bei Ablehnung verschwindet die Leiste; der Profilschalter erklärt dann, wie
  man es in den Browser-Einstellungen wieder erlaubt.
- Die Entscheidungslogik (wann welche Leiste) als reine Funktion wie `bannerMode()`, damit
  sie in `tests/js` prüfbar ist.

### Profil

- Abschnitt „Push auf diesem Gerät“ mit Schalter Ein/Aus (dieselben Abläufe wie die
  Leiste) und dem Hinweis, auf wie vielen Geräten Push insgesamt eingeschaltet ist.
  Bei verweigerter Erlaubnis oder fehlender Browser-Unterstützung (iPhone im Browser) ein
  erklärender Satz statt des Schalters.
- In der vorhandenen Tabelle der Anlässe kommt eine Spalte **Push** neben Mail und Glocke,
  mit den Vorgaben oben. Die Spalte erscheint nur, wenn Push auf der Installation
  verfügbar ist.

### Routen

- `POST /profile/push-subscriptions` – Gerät anmelden (Upsert), CSRF, nur angemeldet.
- `POST /profile/push-subscriptions/delete` – Gerät abmelden; löscht nur einen Eintrag der
  eigenen Person.
- Antworten als JSON; Fehler werden mit `event`-Schlüssel geloggt.

### Betrieb

- Neue Umgebungsvariablen: `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT`
  (`mailto:`-Adresse der Installation). Ein Skript `bin/generate_vapid_keys.php` erzeugt
  das Paar. Eintrag in `.env.example` und in den Vorlagen unter `dist/`, insbesondere im
  `x-app-environment`-Block von `dist/docker-compose.prod.yml` – die Live-Instanz bekommt
  ihre Umgebung über Portainer, nicht über eine `.env` im Container.
- Live- und Demo-Instanz: Schlüssel einmal erzeugen und in die Stack-Umgebung eintragen –
  Befehle für den Server über `/prod-ops`. Ohne Eintrag bleibt Push dort aus, sonst
  ändert sich nichts.
- Ein Schlüsselwechsel macht alle bestehenden Abos ungültig; das wird im Kommentar des
  Skripts festgehalten.
- Neue Abhängigkeit: `minishlink/web-push` per `ddev composer require`. Die benötigten
  Extensions (openssl, bcmath bzw. gmp) sind im Image vorhanden bzw. werden ergänzt.

## Abgleich mit main (02b1a330, 2026-12-14)

- `POLL_CLOSING_SOON` („Umfrage endet bald“) ist gelandet. `NotificationReminderService::processClosingPolls()`
  ruft `notify()` je fehlendem Mitglied auf, abgesichert über `claim()` im
  `notification_dispatch_log` – Push kommt damit automatisch und genau einmal je Frist mit,
  standardmäßig an (Gruppe `polls`). Keine Anpassung nötig.
- Alle Anlässe aus `NotificationType` laufen über `NotificationService::notify()`
  (auch `EventAudienceNotifier` und die Erinnerungen) – ein Einhängepunkt genügt.
- Die **Anmelde-Erinnerung** zu Terminen (`RegistrationReminderService`) läuft *nicht* über
  `notify()`, sondern direkt in die Mail-Warteschlange, und ist kein `NotificationType`.
  **Entscheidung Georg: wird in dieser Runde ein normaler Anlass** (siehe nächster Abschnitt).
- Die Hilfe `help/notifications/docs/notifications.md` spricht von „zwei Wegen“ und zeigt
  Screenshots der Profil-Tabelle. Sie wird beim Abschluss (`/feature-finish`) auf drei Wege
  und die Push-Spalte nachgezogen; ein neues Hilfethema gibt es nicht.

## Anmelde-Erinnerung wird ein Anlass

Warum: Die Erinnerung an die Anmeldefrist ist der typische Fall „Mail ignoriert, Frist
verpasst“. Bisher ist sie reine Mail, im Profil nicht abschaltbar.

- Neuer Anlass `NotificationType::EVENT_REGISTRATION_DUE` (`event_registration_due`),
  Gruppe `events`, Modul `registration`, `default` true. Label „Anmeldefrist läuft ab“,
  Beschreibung sinngemäß „Kurz vor Ende der Anmeldefrist eines Termins, zu dem du dich noch
  nicht angemeldet hast.“ Push damit standardmäßig an (Gruppe `events`).
- `RegistrationReminderService` versendet über `NotificationService::notify()` statt direkt
  über `MailQueueService`. Folgen:
  - Abschaltbar je Person und Kanal im Profil; neu auch ein Glocken-Eintrag
    (`InAppMessage`: Titel „Anmeldung: <Termin>“, Zeile mit der Frist, Link
    `/registrations/<id>`).
  - Ein Verwaltungsschalter je Anlass kommt dazu. Die vorhandene Einstellung
    „Tage vorher“ (`KEY_REGISTRATION_REMINDER_DAYS_BEFORE`, 0 = aus) bleibt und bestimmt
    weiter das Fenster; beide müssen „an“ sein. *Meine Entscheidung.*
  - Bleibt: Empfänger (`unregisteredEligibleUsers()`), Betreff, der Claim je Termin über
    `registration_reminder_sent_at` und das Freigeben des Claims, wenn für **keinen**
    Empfänger etwas eingereiht werden konnte. Dafür braucht der Dienst von `notify()` eine
    Rückmeldung über Fehlschläge – wie, ist dem Builder überlassen.
  - Die Mail läuft künftig als Benachrichtigungs-Mail (`enqueueNotificationMail`) mit dem
    gewohnten Fuß „welcher Anlass, Link ins Profil“. `emails/registration_reminder.twig`
    wird entsprechend angepasst. `MailQueue::MAIL_TYPE_REGISTRATION_REMINDER` bleibt für
    Altbestände in der Warteschlange und im Admin-Filter stehen; neue Mails nutzen ihn
    nicht mehr. Seed: `DevSeedService` entsprechend nachziehen.
- Wer bisher die Mail bekam, bekommt sie weiter (Vorgabe an); niemand hat dazu eine
  abweichende Einstellung, also keine Datenmigration der Profileinstellungen nötig.
- Tests: bestehende Tests der Anmelde-Erinnerung grün halten; neu: Abbestellen per Profil
  wirkt, Glocken-Eintrag entsteht, Push wird eingereiht, Claim-Freigabe bei Totalausfall.

## Tests und Seed

- Feature-Tests: An-/Abmelden (Auth, CSRF, Validierung, Upsert bei fremdem Eintrag,
  Löschen nur eigener Einträge); `notify()` reiht je Gerät ein und beachtet Push-Vorgabe je
  Gruppe, Abbestellung und Verfügbarkeit; ein Fehler beim Push reißt Mail und Glocke nicht
  mit; Profil speichert und zeigt die Push-Spalte.
- Unit/Feature für den Versand mit gefälschtem `PushSender`: Erfolg, 410 löscht das Gerät,
  vorübergehender Fehler wird wiederholt und nach `max_attempts` aufgegeben.
- `tests/js`: Entscheidungslogik der Leiste.
- Seed: einige Mitglieder mit Push-Geräten (Endpoints unter `https://push.invalid/...`),
  einzelne mit abweichender Push-Einstellung. In ddev ohne VAPID-Schlüssel wird nichts
  versendet.
- Kein E2E-Szenario für die Zustellung selbst (Push-Dienste sind im Test nicht erreichbar);
  ob ein Szenario für Leiste und Profilschalter sinnvoll ist, entscheidet `/feature-finish`.

## Dem Builder überlassen

- Genaue Abstände der Wiederholung und Aufbewahrungsfrist der Warteschlange
  (Vorbild Mail-Warteschlange).
- Stapelgröße beim Versand.
- Gestaltung von Leiste und Profilabschnitt im vorhandenen Stil.
- Ob `gmp` ins Image kommt (schnellere Verschlüsselung) oder `bcmath` genügt.
