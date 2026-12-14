# Push-Benachrichtigungen Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Web Push als dritter Benachrichtigungskanal neben Mail und Glocke, inklusive der Anmelde-Erinnerung als regulärer Anlass.

**Architecture:** `NotificationService::notify()` reiht je Gerät eine Zeile in `push_queue` ein; `bin/process_push_queue.php` versendet sie im Takt des Mail-Workers über `minishlink/web-push` (hinter der Schnittstelle `PushSender`). Geräte stehen in `push_subscriptions`, angemeldet über Leiste, Profil und einen Abgleich bei Seitenaufrufen; der Service Worker zeigt die Nachricht und öffnet beim Klick den Link des Glocken-Eintrags.

**Tech Stack:** PHP 8.5, Slim, Eloquent, Phinx, Twig, PHPUnit, `node --test`, `minishlink/web-push`.

**Spec:** `docs/superpowers/specs/2026-12-14-push-notifications-design.md`

## Global Constraints

- Push ersetzt die Mail nicht; Mail und Glocke verhalten sich wie bisher.
- Push-Vorgabe je **Gruppe**: `polls`, `events`, `sponsoring` → an; `tasks`, `projects` → aus. Mail/Glocke behalten `default` des Anlasses.
- Ohne `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT` ist Push nicht verfügbar: keine Leiste, keine Push-Spalte, kein Profilabschnitt, nichts wird eingereiht.
- Nichts im Browser von fremden Servern laden; CSP bleibt unverändert.
- Ein Fehler beim Push-Einreihen reißt Mail und Glocke nicht mit (loggen, weiter).
- Bezeichner englisch – auch Testmethoden –, Texte/Kommentare/Commits deutsch mit echten Umlauten (`instructions/naming.md`).
- Logs mit stabilem `event`-Schlüssel, Exceptions unter `exception` (`instructions/logging.md`).
- Schema nur über Phinx (`/phinx-migration`); jede Phinx-Kette endet mit `create()`/`save()`/`update()`.
- `max_attempts` = 3; Push-TTL 24 h; `urgency` normal; Endpoint muss `https://` sein.
- Tests gefiltert laufen lassen (`ddev composer test -- --filter <Name>`), volle Suite einmal am Schluss (`/test-runs`).
- Nach jedem Task die Checkboxen dieses Plans im selben Commit abhaken.

## Review Focus

1. Push nicht verfügbar (keine VAPID-Variablen), aber Profil wird gespeichert → bestehende Push-Entscheidungen dürfen nicht als „abgewählt“ überschrieben werden. Test in Task 1.
2. Dasselbe Gerät (gleicher Endpoint) wird von einer zweiten Person angemeldet → Eintrag wandert, keine Doppelzustellung an beide. Test in Task 2.
3. Abmelde-Aufruf mit dem Endpoint einer **fremden** Person → nichts wird gelöscht. Test in Task 2.
4. Push-Dienst antwortet 410 für ein Gerät, andere Geräte derselben Person sind gesund → nur das tote Gerät verschwindet, die anderen werden beliefert. Test in Task 4.
5. `notificationclick` mit einer URL einer fremden Origin in der Nutzlast → es wird nicht dorthin navigiert, sondern `/`. Test in Task 5.

---

### Task 1: Push-Kanal, Verfügbarkeit und Vorgabe je Kanal

**Files:**
- Modify: `src/Util/NotificationChannel.php`
- Modify: `src/Util/NotificationType.php`
- Create: `src/Util/PushConfig.php`
- Modify: `src/Services/NotificationService.php` (`withoutOptedOut()`, `wantsNotification()`, `settingsFor()`, `storeSettings()`, neu `availableChannels()`, `isPushAvailable()`)
- Modify: `src/Dependencies.php` (Fabrik `NotificationService`, `PushConfig`)
- Modify: `src/Controllers/ProfileController.php` (`updateNotificationSettings()`: nur verfügbare Kanäle auswerten)
- Test: `tests/Unit/NotificationTypePushDefaultTest.php`, `tests/Feature/NotificationServiceFeatureTest.php`, `tests/Feature/ProfileNotificationSettingsFeatureTest.php`

**Interfaces:**
- Produces:
  - `NotificationChannel::PUSH = 'push'`; `NotificationChannel::all(): list<string>` = `['mail', 'in_app', 'push']`
  - `NotificationType::PUSH_DEFAULT_GROUPS = ['polls', 'events', 'sponsoring']`
  - `NotificationType::defaultEnabled(string $type, string $channel = NotificationChannel::MAIL): bool`
  - `final class PushConfig { __construct(public readonly string $publicKey, public readonly string $privateKey, public readonly string $subject); static fromEnvironment(): self; isConfigured(): bool }` – `isConfigured()` = alle drei nicht leer
  - `NotificationService::__construct(..., ?InAppNotificationStore $inAppStore = null, ?PushConfig $pushConfig = null, ?PushQueueService $pushQueue = null)` – `$pushQueue` kommt erst in Task 3 dazu
  - `NotificationService::isPushAvailable(): bool`
  - `NotificationService::availableChannels(): list<string>` – ohne `push`, wenn nicht verfügbar
  - `settingsFor()` liefert `array<string, array{mail: bool, in_app: bool, push: bool}>`

- [x] **Step 1: Failing tests schreiben**

`tests/Unit/NotificationTypePushDefaultTest.php`:
```php
public function testPushDefaultsOnForPollsEventsAndSponsoring(): void
{
    self::assertTrue(NotificationType::defaultEnabled(NotificationType::POLL_CLOSING_SOON, NotificationChannel::PUSH));
    self::assertTrue(NotificationType::defaultEnabled(NotificationType::EVENT_CANCELLED, NotificationChannel::PUSH));
    self::assertTrue(NotificationType::defaultEnabled(NotificationType::SPONSORING_FOLLOW_UP_DUE, NotificationChannel::PUSH));
}

public function testPushDefaultsOffForTasksAndProjects(): void
{
    self::assertFalse(NotificationType::defaultEnabled(NotificationType::TASK_ASSIGNED, NotificationChannel::PUSH));
    self::assertFalse(NotificationType::defaultEnabled(NotificationType::PROJECT_MEMBER_ADDED, NotificationChannel::PUSH));
}

public function testMailAndInAppKeepTypeDefault(): void
{
    self::assertTrue(NotificationType::defaultEnabled(NotificationType::TASK_ASSIGNED, NotificationChannel::MAIL));
    self::assertTrue(NotificationType::defaultEnabled(NotificationType::TASK_ASSIGNED, NotificationChannel::IN_APP));
}
```
`NotificationServiceFeatureTest` (neu):
- `testSettingsForReturnsPushDefaultPerGroup`: frische Person → `settingsFor($id)[TASK_ASSIGNED]['push'] === false`, `[EVENT_CREATED]['push'] === true`.
- `testStoreSettingsDropsPushRowMatchingDefault`: `storeSettings($id, [TASK_ASSIGNED => ['push' => false]])` → keine Zeile in `user_notification_settings`; mit `true` → eine Zeile `channel='push', enabled=1`.
- `testAvailableChannelsWithoutPushConfig`: Service mit `new PushConfig('', '', '')` → `availableChannels() === ['mail', 'in_app']`; mit gesetzten Werten → enthält `'push'`.

`ProfileNotificationSettingsFeatureTest` (neu, Review Focus 1):
- `testSavingWithoutPushKeepsStoredPushDecision`: Zeile `TASK_ASSIGNED/push/enabled=1` anlegen, Push nicht konfiguriert, Formular ohne `push`-Felder absenden → Zeile existiert unverändert.

- [x] **Step 2: Tests laufen lassen, sie schlagen fehl**

Run: `ddev composer test -- --filter 'NotificationTypePushDefaultTest|NotificationServiceFeatureTest|ProfileNotificationSettingsFeatureTest'`
Expected: FAIL (`Undefined constant NotificationChannel::PUSH` u. a.)

- [x] **Step 3: Implementieren**

`defaultEnabled()` mit Kanal: bei `PUSH` → `in_array(group, PUSH_DEFAULT_GROUPS, true)`, sonst `definition['default']`. Alle vier Lesestellen in `NotificationService` übergeben den Kanal. `ProfileController::updateNotificationSettings()` iteriert `availableChannels()` statt `NotificationChannel::all()`. `PushConfig::fromEnvironment()` liest über `EnvHelper::read()`; die DI-Fabrik reicht es an `NotificationService` durch.

- [x] **Step 4: Tests laufen lassen, sie bestehen**

Run: wie Step 2, danach `--filter 'Notification|Profile'`
Expected: PASS

- [x] **Step 5: Commit**

```bash
git add src/Util src/Services/NotificationService.php src/Dependencies.php src/Controllers/ProfileController.php tests docs/superpowers/plans/2026-12-14-push-notifications.md
git commit -m "feat(push): Push-Kanal mit Vorgabe je Gruppe"
```

---

### Task 2: Geräte anmelden und abmelden

**Files:**
- Create: `db/migrations/20261214130000_create_push_subscriptions.php`
- Create: `src/Models/PushSubscription.php`
- Create: `src/Services/PushSubscriptionService.php`
- Create: `src/Controllers/PushSubscriptionController.php`
- Modify: `src/routes.php` (bei den `/profile`-Routen), `src/Dependencies.php`
- Test: `tests/Feature/PushSubscriptionFeatureTest.php`

**Interfaces:**
- Consumes: `NotificationService::isPushAvailable()` (Task 1)
- Produces:
  - Tabelle `push_subscriptions`: `id`, `user_id` (FK `users.id` ON DELETE CASCADE), `endpoint` TEXT, `endpoint_hash` CHAR(64) UNIQUE, `public_key` VARCHAR(255), `auth_token` VARCHAR(255), `user_agent` VARCHAR(255) NULL, `created_at`, `last_success_at` NULL
  - `PushSubscription` (Eloquent, `$timestamps = false`)
  - `PushSubscriptionService::register(int $userId, string $endpoint, string $publicKey, string $authToken, ?string $userAgent): PushSubscription` – Upsert über `hash('sha256', $endpoint)`; wirft `\InvalidArgumentException` bei Nicht-`https://`-Endpoint oder Schlüsseln, die nicht Base64url sind (`public_key` dekodiert 65 Byte, `auth_token` 16 Byte)
  - `PushSubscriptionService::remove(int $userId, string $endpoint): bool` – löscht nur, wenn `user_id` passt
  - `PushSubscriptionService::countFor(int $userId): int`
  - Routen: `POST /profile/push-subscriptions` → `PushSubscriptionController::store`, `POST /profile/push-subscriptions/delete` → `::delete`; JSON-Body `{endpoint, keys: {p256dh, auth}}` bzw. `{endpoint}`; Antworten `{"ok": true, "devices": <int>}`, bei Fehler 422 `{"ok": false}`; 404, wenn Push nicht verfügbar

- [x] **Step 1: Failing tests schreiben** (`PushSubscriptionFeatureTest`)
- `testStoreRegistersDevice`: POST mit gültigem Body und CSRF → 200, `{"ok":true,"devices":1}`, eine Zeile mit `user_id` der Person.
- `testStoreSameEndpointTwiceKeepsOneRow`: zweimal POST → `PushSubscription::count() === 1`.
- `testSameEndpointMovesToOtherUser` (Review Focus 2): Anna meldet an, Bernd meldet denselben Endpoint an → genau eine Zeile, `user_id === bernd`.
- `testHttpEndpointRejected`: `endpoint = 'http://…'` → 422, keine Zeile.
- `testMalformedKeysRejected`: `p256dh = 'abc'` → 422.
- `testDeleteRemovesOwnDevice`: → Zeile weg, `devices: 0`.
- `testDeleteForeignDeviceRemovesNothing` (Review Focus 3): Annas Endpoint, Bernd ruft delete → Zeile bleibt.
- `testGuestIsRedirected`: ohne Session → 302 auf Login.
- `testWithoutPushConfigReturns404`: `PushConfig` leer → 404.
- `testWithoutCsrfRejected`: ohne Token → Ablehnung durch die bestehende CSRF-Middleware.

- [x] **Step 2: Laufen lassen, schlägt fehl**

Run: `ddev composer test -- --filter PushSubscriptionFeatureTest`
Expected: FAIL (Route/Tabelle fehlt)

- [x] **Step 3: Migration anlegen und ausführen** (über `/phinx-migration`), dann Model, Service, Controller, Routen, DI.

- [x] **Step 4: Laufen lassen, besteht**

Run: wie Step 2
Expected: PASS

- [x] **Step 5: Commit** – `feat(push): Geräte für Push an- und abmelden`

---

### Task 3: Push einreihen

**Files:**
- Create: `db/migrations/20261214130100_create_push_queue.php`
- Create: `src/Models/PushQueueEntry.php`
- Create: `src/Services/PushQueueService.php`
- Modify: `src/Services/NotificationService.php` (`notify()`, neu privat `enqueuePush()`)
- Modify: `src/Dependencies.php`
- Test: `tests/Feature/NotificationPushEnqueueFeatureTest.php`

**Interfaces:**
- Consumes: `PushSubscription` (Task 2), `NotificationService::availableChannels()` (Task 1), `InAppMessage`
- Produces:
  - Tabelle `push_queue`: `id`, `push_subscription_id` (FK ON DELETE CASCADE), `notification_type` VARCHAR(64), `payload` JSON, `status` ENUM(`pending`,`sending`,`sent`,`failed`,`dead`), `attempts` INT default 0, `max_attempts` INT default 3, `next_attempt_at` DATETIME NULL, `last_error` VARCHAR(500) NULL, `created_at`, `updated_at`, `sent_at` NULL; Index `(status, next_attempt_at)`
  - `PushQueueEntry` mit Konstanten `STATUS_PENDING|STATUS_SENDING|STATUS_SENT|STATUS_FAILED|STATUS_DEAD`
  - `PushQueueService::enqueueForUsers(string $type, InAppMessage $message, list<int> $userIds): int` – eine Zeile je Gerät; Payload `{"title","body","url","tag"}`, `url = $message->link`, `tag = $type . ':' . ($message->entityType ?? '') . ':' . ($message->entityId ?? '')`; gibt die Zahl der Zeilen zurück
  - `notify()` loggt zusätzlich `push_count` im Eintrag `notification.enqueued`; Fehler → Log `notification.push_failed`

- [x] **Step 1: Failing tests schreiben** (`NotificationPushEnqueueFeatureTest`, Push konfiguriert)
- `testOneRowPerDevice`: Anna mit 2 Geräten, `notify(EVENT_CREATED, [anna], …)` → 2 Zeilen `pending`, Payload `title`/`url` aus `InAppMessage`.
- `testTasksOffByDefault`: `notify(TASK_ASSIGNED, [anna])` ohne eigene Einstellung → 0 Zeilen.
- `testOptOutRespected`: Anna wählt `EVENT_CREATED/push` ab → 0 Zeilen; Mail weiterhin eingereiht.
- `testNothingWithoutPushConfig`: Push nicht konfiguriert → 0 Zeilen.
- `testActorGetsNothing`: `actorUserId = anna` → 0 Zeilen für Anna.
- `testPushFailureDoesNotStopMail`: `PushQueueService`-Double wirft → Mail und Glocke trotzdem eingereiht, Log `notification.push_failed`.

- [x] **Step 2: Laufen lassen, schlägt fehl**

Run: `ddev composer test -- --filter NotificationPushEnqueueFeatureTest`
Expected: FAIL

- [x] **Step 3: Implementieren.** Migration (über `/phinx-migration`), Model, `PushQueueService`, Einhängen in `notify()` nach `enqueueMails()`; Filter über `withoutOptedOut($type, NotificationChannel::PUSH, $candidates)`.

- [x] **Step 4: Laufen lassen, besteht** – danach `--filter Notification` für Regressionen.

- [x] **Step 5: Commit** – `feat(push): Benachrichtigungen je Gerät einreihen`

---

### Task 4: Versand, Worker und Schlüssel

**Files:**
- Modify: `composer.json`/`composer.lock` (`ddev composer require minishlink/web-push`)
- Create: `src/Services/Push/PushSender.php` (Interface), `src/Services/Push/WebPushSender.php`, `src/Services/Push/PushSendResult.php`
- Create: `src/Services/PushDeliveryService.php`
- Create: `src/Commands/ProcessPushQueueCommand.php`, `bin/process_push_queue.php`, `bin/generate_vapid_keys.php`
- Modify: `bin/mail-queue-worker.sh`, `.env.example`, `dist/docker-compose.prod.yml` (`x-app-environment`), `src/Dependencies.php`
- Ggf. Modify: `Dockerfile` (Extension `gmp`; laut Spec dem Builder überlassen)
- Test: `tests/Feature/PushDeliveryFeatureTest.php`

**Interfaces:**
- Consumes: `PushQueueEntry`, `PushSubscription`, `PushConfig`
- Produces:
  - `interface PushSender { /** @param list<PushQueueEntry> $entries @return array<int, PushSendResult> nach Entry-ID */ public function send(array $entries): array; }`
  - `final class PushSendResult { __construct(public readonly bool $success, public readonly bool $subscriptionGone, public readonly ?string $error = null) }` – `subscriptionGone` bei HTTP 404/410
  - `WebPushSender` nutzt `Minishlink\WebPush\WebPush` mit VAPID aus `PushConfig`, `TTL` 86400, `urgency` `normal`, `topic` aus `payload.tag` (gehasht und auf 32 Base64url-Zeichen gekürzt), `queueNotification()` + `flush()`
  - `PushDeliveryService::processDueEntries(int $batchSize = 100): array{sent: int, failed: int, dead: int, gone: int}` – Claim per bedingtem Update `pending|failed → sending` wie `MailDeliveryService`; Erfolg → `sent`, `sent_at`, `last_success_at` am Gerät; `subscriptionGone` → Gerät löschen (Zeile fällt per Cascade); sonst `attempts+1`, `failed` mit `next_attempt_at` (Abstand nach Vorbild Mail-Warteschlange) bzw. `dead` bei `attempts >= max_attempts`
  - `PushDeliveryService::pruneSent(int $days): int` – Aufbewahrung nach Vorbild Mail-Warteschlange
  - Command-Name `push:process-queue`; `bin/process_push_queue.php` wie `bin/process_mail_queue.php`, beendet sich still mit 0, wenn `PushConfig` nicht konfiguriert
  - `mail-queue-worker.sh`: nach `php bin/process_mail_queue.php || true` die Zeile `php bin/process_push_queue.php || true`
  - `bin/generate_vapid_keys.php` gibt `VAPID_PUBLIC_KEY=…` und `VAPID_PRIVATE_KEY=…` aus (`Minishlink\WebPush\VAPID::createVapidKeys()`); Kommentar: ein Schlüsselwechsel macht alle Abos ungültig
  - Env: `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT` (leer vorbelegt) in `.env.example` und `dist/docker-compose.prod.yml` (`${VAPID_PUBLIC_KEY:-}` usw.)

- [x] **Step 1: Failing tests schreiben** (`PushDeliveryFeatureTest` mit Fake-`PushSender`)
- `testSuccessMarksSent`: → `status = sent`, `sent_at` gesetzt, `last_success_at` am Gerät gesetzt.
- `testGoneDeviceRemovesOnlyThatDevice` (Review Focus 4): Anna mit Gerät A (410) und B (Erfolg) → A samt Zeile weg, B `sent`.
- `testTransientFailureIsRetried`: Fehler → `failed`, `attempts = 1`, `next_attempt_at > now`.
- `testThirdFailureIsDead`: `attempts = 2`, Fehler → `dead`.
- `testFutureEntryIsNotSent`: `next_attempt_at` in der Zukunft → Sender bekommt sie nicht.
- `testCommandWithoutConfigDoesNothing`: `push:process-queue` ohne VAPID → Exit 0, Sender nicht aufgerufen.

- [x] **Step 2: Laufen lassen, schlägt fehl** – `ddev composer test -- --filter PushDeliveryFeatureTest` → FAIL

- [x] **Step 3: Implementieren.** Abhängigkeit installieren, Sender, Dienst, Command, Worker-Zeile, Env-Vorlagen, Schlüssel-Skript.

- [x] **Step 4: Laufen lassen, besteht.** Zusätzlich: `ddev php bin/generate_vapid_keys.php` gibt zwei Zeilen aus.

- [x] **Step 5: Commit** – `feat(push): Versand der Push-Warteschlange im Mail-Worker`

---

### Task 5: Service Worker

**Files:**
- Modify: `public/sw.js`
- Create: `public/js/push-target.js` (reine Funktion; `sw.js` lädt sie per `importScripts('/js/push-target.js')`, Node per `require`)
- Test: `tests/js/push-target.test.mjs`

**Interfaces:**
- Produces: `resolvePushTarget(url: string|undefined, origin: string): string` – gleiche Origin → absolute URL; sonst oder ungültig → `origin + '/'`

- [x] **Step 1: Failing test** (`push-target.test.mjs`)
- `'/events/5'` mit Origin `https://chor.example` → `'https://chor.example/events/5'`
- `'https://evil.example/x'` → `'https://chor.example/'` (Review Focus 5)
- `'//evil.example/x'` → `'https://chor.example/'`
- `undefined` → `'https://chor.example/'`

- [x] **Step 2: Laufen lassen, schlägt fehl** – `ddev exec npm run test:js` → FAIL (Modul fehlt)

- [x] **Step 3: Implementieren.** `sw.js`: `push` → `event.waitUntil(self.registration.showNotification(title, { body, icon, badge, tag, data: { url } }))`, Icon-Pfade aus `public/manifest.webmanifest`; `notificationclick` → `close()`, Ziel über `resolvePushTarget`, offenes Fenster derselben Origin fokussieren und `navigate()`, sonst `clients.openWindow()`.

- [x] **Step 4: Laufen lassen, besteht.**

- [x] **Step 5: Commit** – `feat(push): Service Worker zeigt Push und öffnet das Ziel`

---

### Task 6: Leiste, Abgleich, Logout und Profil

**Files:**
- Create: `public/js/push-subscription.js`, `templates/partials/push_banner.twig`
- Modify: `public/js/install-banner.js` (Vorrang der Push-Leiste), `templates/layout.twig` (Skript, `data-push-public-key`, Partial), `templates/profile/index.twig` (Abschnitt „Push auf diesem Gerät“, Spalte „Push“), `src/Controllers/ProfileController.php` (Variablen `push_available`, `push_device_count`), Layout-Variable `push_public_key` (nur wenn verfügbar), `public/css/style.css` falls nötig
- Test: `tests/js/push-subscription.test.mjs`, `tests/js/install-banner.test.mjs`, `tests/Feature/PushProfileRenderFeatureTest.php`

**Interfaces:**
- Consumes: Routen aus Task 2, `NotificationService::availableChannels()`, `PushSubscriptionService::countFor()`
- Produces (`push-subscription.js`, CommonJS-Export wie `install-banner.js`):
  - `pushBannerMode(state: {available, supported, standalone, ios, permission, subscribed, dismissed}): 'enable'|null` – `null`, wenn nicht verfügbar, nicht unterstützt, `permission === 'denied'`, schon abonniert, weggeklickt oder iOS nicht standalone
  - `DISMISS_KEY = 'chormanager.pushBanner.dismissed'` (localStorage), `SYNC_KEY = 'chormanager.pushSync.done'` (sessionStorage)
  - Abgleich: Hat der Browser ein Abo und ist `SYNC_KEY` in dieser Sitzung nicht gesetzt → `POST /profile/push-subscriptions`, dann `SYNC_KEY` setzen
  - Logout: `submit`-Listener am Formular `form[action="/logout"]` → `POST /profile/push-subscriptions/delete` mit `keepalive: true`; Browser-Abo bleibt; `SYNC_KEY` löschen; Formular geht danach normal raus
  - Profil „Aus“: `subscription.unsubscribe()` + Delete-Aufruf; „Ein“: wie Leiste
  - `install-banner.js`: `bannerMode(state)` bekommt `state.pushBannerVisible`; ist er wahr → `null`
- Texte: Leiste „Benachrichtigungen auf dieses Gerät holen“, Knöpfe „Einschalten“ / „Nicht mehr anzeigen“; Profil bei `denied`: Satz, dass die Erlaubnis in den Browser-Einstellungen wieder erteilt werden muss; iPhone im Browser: Satz, dass Push erst nach „Zum Home-Bildschirm“ geht.

- [x] **Step 1: Failing tests**

`push-subscription.test.mjs`:
- verfügbar, unterstützt, `permission: 'default'`, nicht abonniert → `'enable'`
- `permission: 'denied'` → `null`
- `subscribed: true` → `null`
- `dismissed: true` → `null`
- `ios: true, standalone: false` → `null`; `ios: true, standalone: true` → `'enable'`
- `available: false` → `null`

`install-banner.test.mjs` (neu):
- `bannerMode({ ...base, hasPrompt: true, pushBannerVisible: true }) === null`

`PushProfileRenderFeatureTest`:
- `testProfileShowsPushColumnWhenConfigured`: Profil enthält `name="notifications[event_created][push]"` angehakt, `name="notifications[task_assigned][push]"` nicht angehakt, Abschnitt „Push auf diesem Gerät“; Layout enthält `data-push-public-key="<key>"`.
- `testProfileHidesPushWithoutConfig`: keine `[push]`-Felder, kein Abschnitt, kein `data-push-public-key`.

- [x] **Step 2: Laufen lassen, schlägt fehl** – `ddev exec npm run test:js` und `ddev composer test -- --filter PushProfileRenderFeatureTest` → FAIL

- [x] **Step 3: Implementieren.** Spaltenköpfe im Profil: `{mail: "E-Mail", in_app: "Glocke", push: "Push"}`, `push` nur, wenn verfügbar.

- [x] **Step 4: Laufen lassen, besteht.** Danach `ddev composer twigcs`; Sichtprüfung headless im ddev-Container (Profil schmal und breit, Leiste).
  - Sichtprüfung auf Task 9 verschoben: ddev läuft ohne VAPID-Schlüssel.

- [x] **Step 5: Commit** – `feat(push): Leiste, Profilschalter und Abgleich des Geräts`

---

### Task 7: Anmelde-Erinnerung als Anlass

**Files:**
- Modify: `src/Util/NotificationType.php` (neu `EVENT_REGISTRATION_DUE`)
- Modify: `src/Services/RegistrationReminderService.php`
- Modify: `src/Services/NotificationService.php` (Rückmeldung über Fehlschläge)
- Modify: `templates/emails/registration_reminder.twig`
- Modify: `src/Dependencies.php` (falls Autowire nicht mehr reicht)
- Test: `tests/Feature/RegistrationReminderServiceFeatureTest.php`, `tests/Feature/RegistrationReminderMailFeatureTest.php`, `tests/Feature/NotificationTemplatesRenderFeatureTest.php`

**Interfaces:**
- Consumes: `NotificationService::notify()`, `PushQueueService` (indirekt)
- Produces:
  - `NotificationType::EVENT_REGISTRATION_DUE = 'event_registration_due'`, Gruppe `events`, Modul `registration`, `default` true, Label „Anmeldefrist läuft ab“, Beschreibung „Kurz vor Ende der Anmeldefrist eines Termins, zu dem du dich noch nicht angemeldet hast.“; in `DEFINITIONS` direkt nach `EVENT_NOTE`
  - `NotificationService::lastFailureCount(): int` – Zahl der Empfänger, bei denen das Mail-Einreihen im letzten `notify()`-Aufruf scheiterte (zu Beginn jedes Aufrufs auf 0)
  - `RegistrationReminderService::__construct(NotificationService $notifications, LoggerInterface $logger, EventAudienceService $audience = new EventAudienceService())`
  - Aufruf: `notify(EVENT_REGISTRATION_DUE, $recipients, 'Erinnerung: Anmeldung zu "<Titel>"', 'emails/registration_reminder.twig', new InAppMessage('Anmeldung: <Titel>', 'Anmeldefrist <d.m.Y H:i>', '/registrations/<id>', 'event', <id>), ['event' => …, 'deadline' => …, 'link' => …, 'profile_url' => …])`
  - Claim freigeben, wenn `notify()` 0 Mails einreihte **und** `lastFailureCount() > 0`
  - `MailQueue::MAIL_TYPE_REGISTRATION_REMINDER` bleibt unverändert stehen

- [x] **Step 1: Failing tests** (bestehende Dateien erweitern)
- `testOptedOutMemberGetsNoMail`: Person hat `EVENT_REGISTRATION_DUE/mail` abgewählt → keine Mail für sie, die anderen bekommen sie.
- `testBellEntryIsCreated`: → `UserNotification` mit Typ `event_registration_due` und Link `/registrations/<id>`.
- `testPushIsEnqueued`: Push konfiguriert, Person mit Gerät → eine `push_queue`-Zeile.
- `testAdminSwitchOffSendsNothing`: `AppSetting notification_event_registration_due_enabled = '0'` → nichts eingereiht, Claim bleibt `null`.
- `testTotalFailureReleasesClaim`: Twig wirft für alle → `registration_reminder_sent_at` wieder `null`.
- `NotificationTemplatesRenderFeatureTest`: Vorlage rendert mit Anlass-Fuß (`notification_label`, `profile_url`).
- Bestehende Tests der Anmelde-Erinnerung an den neuen Mailtyp anpassen; Verhalten sonst unverändert.

- [x] **Step 2: Laufen lassen, schlägt fehl** – `ddev composer test -- --filter 'RegistrationReminder|NotificationTemplatesRender'` → FAIL

- [x] **Step 3: Implementieren.**

- [x] **Step 4: Laufen lassen, besteht** – danach `--filter 'Registration|Notification'`.

- [x] **Step 5: Commit** – `feat(registrations): Anmelde-Erinnerung als abbestellbarer Anlass mit Push`

---

### Task 8: Seed-Daten

**Files:**
- Modify: `src/Services/DevSeedService.php`
- Test: `tests/Feature/DevSeedNotificationCoverageFeatureTest.php` (erweitern)

**Interfaces:**
- Consumes: `PushSubscription`, `PushQueueEntry`, `NotificationType::EVENT_REGISTRATION_DUE`
- Produces: Seed legt für mindestens drei Mitglieder je 1–2 Geräte an (Endpoints `https://push.invalid/<n>`, gültig geformte Base64url-Schlüssel), mindestens eine abweichende Push-Einstellung (z. B. `TASK_ASSIGNED/push = true`), je eine `push_queue`-Zeile in `sent`, `failed` und `dead`; der Anmelde-Erinnerungs-Seed nutzt den neuen Mailtyp

- [x] **Step 1: Failing test** – `testSeedCoversPush`: `PushSubscription::count() >= 3`, Statuswerte `sent|failed|dead` in `push_queue` vorhanden, mindestens eine `user_notification_settings`-Zeile mit `channel = 'push'`, Glocken-Eintrag mit Typ `event_registration_due`.
  Notiz: als Quellprüfung `testTheSeedCoversPush` im Stil der bestehenden Datei umgesetzt; die Zahlen belegt der echte Seed-Lauf (5 Geräte, 3 Warteschlangen-Einträge).
- [x] **Step 2: Laufen lassen, schlägt fehl** – `ddev composer test -- --filter DevSeedNotificationCoverageFeatureTest`
- [x] **Step 3: Seed erweitern** (Checkliste `/dev-seed-completeness`); Seed-Reset nur mit umgelenktem `BACKUP_DIR`.
- [x] **Step 4: Laufen lassen, besteht.**
- [x] **Step 5: Commit** – `feat(push): Seed-Daten für Geräte und Warteschlange`

---

### Task 9: Abschluss

- [x] **Step 1:** `/feature-finish`: Hilfe `help/notifications/docs/notifications.md` auf drei Wege und Push-Spalte nachziehen (inkl. Screenshots, nur bestehende Seiten), E2E-Entscheidung für Leiste/Profil, `ddev composer phpcs`, `ddev composer twigcs`, volle Suite (`ddev composer test:parallel`), Review mit behobenen Befunden.
- [x] **Step 2:** Übergabe an `/git-commit` (ein Commit nach `main`, kein Push).
- [x] **Step 3:** Georg die Server-Schritte für Live und Demo nennen (VAPID erzeugen, in Portainer eintragen) – über `/prod-ops`.
