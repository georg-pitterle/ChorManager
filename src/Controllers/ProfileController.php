<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\FlashMessages;
use App\Util\PasswordHasher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use App\Queries\UserQuery;
use App\Logging\ExceptionLogContext;
use App\Models\User;
use App\Models\UserMailAccount;
use App\Models\VoiceGroup;
use App\Models\SubVoice;
use App\Services\AccountLoginRevocationService;
use App\Services\ImapConnectionProbe;
use App\Services\MailCredentialCryptoService;
use App\Services\MailQueueService;
use App\Services\NameFormatterService;
use App\Services\NotificationService;
use App\Services\PasswordPolicyService;
use App\Services\PushSubscriptionService;
use App\Util\Csrf;
use App\Util\NotificationType;
use App\Util\RequestFormat;
use App\Util\InputValidator;
use App\Util\MailBranding;
use App\Util\MailboxAllowlist;
use Psr\Log\LoggerInterface;
use Slim\Exception\HttpNotFoundException;

class ProfileController
{
    use FlashMessages;

    /**
     * Ohne Verschlüsselung ging das IMAP-Passwort des Mitglieds im Klartext über
     * das Netz - MailBadgeService baut die Verbindung wirklich auf. `none` ist
     * deshalb nicht mehr wählbar. Bestehende Zeilen behalten ihren Wert (die
     * Spalte kennt ihn weiterhin); wer seine Anbindung das nächste Mal
     * speichert, muss sich für ssl oder tls entscheiden.
     *
     * Heißt deshalb `SELECTABLE_...` und nicht wie die Spalte: Der vollständige
     * Satz steht als `UserMailAccount::IMAP_ENCRYPTIONS` am Modell und spiegelt
     * das ENUM. Dieselbe Trennung wie bei `Attendance::RECORDED_STATUSES`
     * gegenüber `SUPPORTED_STATUSES` - eine bewusste Teilmenge heißt anders,
     * sonst liest sie sich wie die Spalte und wird irgendwann dagegen geprüft.
     */
    private const SELECTABLE_IMAP_ENCRYPTIONS = [
        UserMailAccount::IMAP_ENCRYPTION_SSL,
        UserMailAccount::IMAP_ENCRYPTION_TLS,
    ];

    private Twig $view;
    private UserQuery $userQuery;
    private PasswordPolicyService $passwordPolicyService;
    private LoggerInterface $logger;
    private MailCredentialCryptoService $crypto;
    private AccountLoginRevocationService $loginRevocation;
    private ImapConnectionProbe $imapProbe;

    /**
     * Optional und am Ende, wie in den übrigen Controllern: Bestehende Tests
     * bauen diesen Controller mit festen Positionsargumenten. Im Betrieb reicht
     * ihn die ausdrückliche Registrierung in `Dependencies.php` durch.
     */
    private ?NotificationService $notificationService;

    /**
     * Welche Postfächer hinterlegt werden dürfen. Ohne Angabe gilt die Liste aus
     * der .env; Tests reichen ihre eigene herein.
     */
    private MailboxAllowlist $mailboxAllowlist;

    /** Zählt die eigenen Push-Geräte für den Profilabschnitt. */
    private PushSubscriptionService $pushSubscriptions;

    /**
     * Derselbe Namensbauer, den SessionAuthService beim Anmelden benutzt. Der
     * Anzeigename der Sitzung entsteht nur an diesen beiden Stellen und muss an
     * beiden dem eingestellten Format folgen.
     */
    private NameFormatterService $nameFormatter;

    /**
     * Für die Hinweismail an die bisherige Adresse, wenn jemand seine
     * E-Mail-Adresse ändert. Eingereiht statt direkt verschickt, wie jede
     * andere Mail der Anwendung: Der Versand darf das Speichern nicht aufhalten
     * und nicht mit ihm scheitern.
     */
    private MailQueueService $mailQueue;

    public function __construct(
        Twig $view,
        UserQuery $userQuery,
        PasswordPolicyService $passwordPolicyService,
        LoggerInterface $logger,
        MailCredentialCryptoService $crypto,
        AccountLoginRevocationService $loginRevocation,
        ImapConnectionProbe $imapProbe,
        ?NotificationService $notificationService = null,
        ?MailboxAllowlist $mailboxAllowlist = null,
        ?PushSubscriptionService $pushSubscriptions = null,
        ?NameFormatterService $nameFormatter = null,
        ?MailQueueService $mailQueue = null
    ) {
        $this->view = $view;
        $this->userQuery = $userQuery;
        $this->passwordPolicyService = $passwordPolicyService;
        $this->logger = $logger;
        $this->crypto = $crypto;
        $this->loginRevocation = $loginRevocation;
        $this->imapProbe = $imapProbe;
        $this->notificationService = $notificationService;
        $this->mailboxAllowlist = $mailboxAllowlist ?? MailboxAllowlist::fromEnv();
        $this->pushSubscriptions = $pushSubscriptions ?? new PushSubscriptionService();
        $this->nameFormatter = $nameFormatter ?? new NameFormatterService();
        $this->mailQueue = $mailQueue ?? new MailQueueService();
    }

    public function index(Request $request, Response $response): Response
    {
        $userId = (int)$_SESSION['user_id'];
        $user = $this->userQuery->findIncludingArchived($userId) ?? throw new HttpNotFoundException($request);

        // Prepare voice group data for template
        $user->setAttribute('voice_group_ids', $user->voiceGroups->pluck('id')->toArray());
        $pivots = [];
        foreach ($user->voiceGroups as $vg) {
            $pivots[$vg->id] = $vg->pivot->sub_voice_id;
        }
        $user->setAttribute('voice_group_pivots', $pivots);

        ['success' => $success, 'error' => $error] = $this->takeFlash();

        $voiceGroups = VoiceGroup::orderBy('id')->get();
        $subVoices = SubVoice::orderBy('name')->get();

        // Projects the user participates in, newest first (undated last).
        $projects = $user->projects()
            ->orderByRaw('start_date IS NULL, start_date DESC')
            ->get();

        // Die einzige Stelle, die das Postfach liest - deshalb lädt sie es auch
        // selbst. Im Detail-Lookup wäre es eine Abfrage, die die sechs
        // Aufrufstellen der Mitgliederpflege mitbezahlen, ohne sie je anzuzeigen.
        $mailAccount = $user->load('mailAccount')->mailAccount;
        $formOld = $_SESSION['mailbox_form_old'] ?? null;
        unset($_SESSION['mailbox_form_old']);

        // Angezeigt werden nur die Anlässe, deren Modul läuft und die die
        // Verwaltung nicht abgeschaltet hat - ein Häkchen für etwas, das ohnehin
        // nie kommt, wäre ein Versprechen, das die Anwendung nicht hält.
        $notificationGroups = [];
        $notificationSettings = [];
        $pushAvailable = false;
        if ($this->notificationService !== null) {
            $notificationGroups = $this->notificationService->availableGrouped();
            $notificationSettings = $this->notificationService->settingsFor($userId);
            $pushAvailable = $this->notificationService->isPushAvailable();
        }

        // Die Spalten des Formulars: Push nur, wenn die Installation es kann.
        $notificationChannels = ['mail' => 'E-Mail', 'in_app' => 'Glocke'];
        if ($pushAvailable) {
            $notificationChannels['push'] = 'Push';
        }

        return $this->view->render($response, 'profile/index.twig', [
            'user' => $user,
            'notification_groups' => $notificationGroups,
            'notification_group_labels' => NotificationType::GROUPS,
            'notification_settings' => $notificationSettings,
            'notification_channels' => $notificationChannels,
            'push_available' => $pushAvailable,
            'push_device_count' => $pushAvailable ? $this->pushSubscriptions->countFor($userId) : 0,
            'success' => $success,
            'error' => $error,
            'voice_groups' => $voiceGroups,
            'sub_voices' => $subVoices,
            'projects' => $projects,
            'mail_account' => $formOld !== null ? $this->mailboxViewFromOldInput($formOld) : $mailAccount,
            'has_saved_account' => $mailAccount !== null,
            'webmail_available' => $mailAccount !== null && (bool)$mailAccount->imap_enabled,
            'mailbox_allowed_domains' => $this->mailboxAllowlist->domains(),
            'mailbox_allowed_hosts' => $this->mailboxAllowlist->hosts(),
        ]);
    }

    /**
     * Rebuilds the mailbox form values from a flashed, failed submission so the
     * user does not have to retype everything after "Verbindung testen".
     * Deliberately omits imap_password - never echo a submitted password back.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function mailboxViewFromOldInput(array $data): array
    {
        return [
            'imap_host' => trim(InputValidator::asString($data['imap_host'] ?? null)),
            'imap_port' => trim(InputValidator::asString($data['imap_port'] ?? null)),
            'imap_encryption' => trim(InputValidator::asString($data['imap_encryption'] ?? null)),
            'imap_username' => trim(InputValidator::asString($data['imap_username'] ?? null)),
            'imap_enabled' => $this->isCheckboxChecked($data, 'imap_enabled'),
            'mail_badge_enabled' => $this->isCheckboxChecked($data, 'mail_badge_enabled'),
            'smtp_host' => trim(InputValidator::asString($data['smtp_host'] ?? null)),
            'smtp_port' => trim(InputValidator::asString($data['smtp_port'] ?? null)),
            'smtp_encryption' => trim(InputValidator::asString($data['smtp_encryption'] ?? null)),
            'external_webmail_url' => trim(InputValidator::asString($data['external_webmail_url'] ?? null)),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonResponse(Response $response, array $payload, int $status): Response
    {
        $response->getBody()->write((string) json_encode($payload));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }

    public function updateProfile(Request $request, Response $response): Response
    {
        $userId = (int)$_SESSION['user_id'];
        $data = (array)$request->getParsedBody();

        $firstName = trim(InputValidator::asString($data['first_name'] ?? null));
        $lastName = trim(InputValidator::asString($data['last_name'] ?? null));
        $emailInput = trim(InputValidator::asString($data['email'] ?? null));

        if (!$firstName || !$lastName || !$emailInput) {
            $_SESSION['error'] = 'Bitte fülle alle Pflichtfelder aus.';
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }

        // Die Spalte fasst 255 Zeichen, die RFC begrenzt eine gültige Adresse auf
        // 254 Oktette. Ohne diese Grenze liefe ein zu langer Wert in die
        // Spaltenbreite und Eloquent wirft eine QueryException - eine 500 statt
        // eines Formularhinweises.
        // Kleingeschrieben gespeichert, über InputValidator::validateEmail(): Das
        // Zurücksetzen des Passworts schreibt die Adresse seit immer klein
        // (sendResetLink), das Anlegen bisher so, wie sie eingegeben wurde. Heute
        // fällt das nicht auf, weil die Kollation der Tabelle Groß- und
        // Kleinschreibung gleich behandelt - würde die Datenbank je auf eine
        // _bin-Kollation umgestellt, fände das Zurücksetzen das Konto nicht mehr.
        // Der Aufruf prüft zugleich die Form, deshalb entfällt das frühere
        // filter_var() an dieser Stelle; die Längengrenze bleibt, weil
        // validateEmail() sie nicht kennt.
        $email = InputValidator::validateEmail($emailInput);
        if ($email === null || strlen($email) > 254) {
            $_SESSION['error'] = 'Bitte gib eine gültige E-Mail-Adresse ein.';
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }

        // Check email uniqueness excluding self
        if (User::where('email', $email)->where('id', '!=', $userId)->exists()) {
            $_SESSION['error'] = 'Diese E-Mail-Adresse wird bereits verwendet.';
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }

        try {
            $user = User::find($userId);
            if ($user) {
                $formerEmail = (string) $user->email;
                $user->first_name = $firstName;
                $user->last_name = $lastName;
                $user->email = $email;
                $user->save();

                if ($formerEmail !== $email) {
                    $this->notifyFormerAddress($user, $formerEmail, $email);
                }

                $_SESSION['success'] = 'Dein Profil wurde erfolgreich aktualisiert.';
                // Über denselben Namensbauer wie beim Anmelden. Der blanke
                // Vorname stand hier, solange es nur ein Format gab; seit der
                // Einstellung "Nachname, Vorname" zeigte die Begrüßung auf dem
                // Dashboard nach jedem Speichern wieder das falsche Format - und
                // einen geänderten Nachnamen bis zur nächsten Anmeldung gar nicht.
                $_SESSION['user_name'] = $this->nameFormatter->formatPerson($user);
            }
        } catch (\Exception $e) {
            $this->logger->error(
                'Profile update failed.',
                [
                    'event' => 'profile.update.failed',
                    'user_id' => $userId,
                    'exception' => $e,
                ]
            );
            $_SESSION['error'] = 'Fehler beim Speichern.';
        }

        return $response->withHeader('Location', '/profile')->withStatus(302);
    }

    /**
     * Sagt der bisherigen Adresse, dass das Konto jetzt an einer anderen hängt.
     *
     * Ohne diese Mail war die Übernahme eines Kontos von außen nicht zu
     * bemerken: Wer kurz an ein offenes Gerät kommt, trägt hier eine eigene
     * Adresse ein und setzt sich anschließend über "Passwort vergessen" ein
     * Passwort - und das Mitglied merkte davon nichts, weil ab dem Speichern
     * jede Nachricht an die neue Adresse ging (Antwort 1B aus Review-Lauf 112).
     *
     * An die alte Adresse und nur an sie. Die neue kennt den Vorgang ohnehin,
     * und eine Bestätigung dorthin wäre im Ernstfall die Empfangsbestätigung des
     * Angreifers.
     *
     * Ein Fehlschlag beim Einreihen bleibt beim Protokoll: Die Adresse ist
     * gespeichert, und daran ändert eine nicht eingereihte Mail nichts mehr. Die
     * Änderung deswegen zurückzudrehen hieße, ein erfolgreiches Speichern wegen
     * einer Nebenwirkung zu verwerfen.
     */
    private function notifyFormerAddress(User $user, string $formerEmail, string $newEmail): void
    {
        try {
            $branding = MailBranding::resolve();

            $this->mailQueue->enqueueSecurityNoticeMail(
                recipientEmail: $formerEmail,
                subject: 'E-Mail-Adresse geändert - ' . $branding['app_name'],
                bodyHtml: $this->view->fetch('emails/security_email_changed.twig', array_merge($branding, [
                    'former_email' => $formerEmail,
                    'new_email' => $newEmail,
                    'changed_at' => date('d.m.Y, H:i') . ' Uhr',
                ])),
                securityEvent: 'email_changed',
                userId: (int) $user->id
            );

            $this->logger->info('Address change notice queued for the former address.', [
                'event' => 'profile.email_changed.notice_queued',
                'user_id' => (int) $user->id,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Address change notice could not be queued.', [
                'event' => 'profile.email_changed.notice_failed',
                'user_id' => (int) $user->id,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Ob und wie die eigenen Aufgaben im abonnierten Kalender ankommen.
     *
     * Eigene Route statt eines weiteren Felds im Profilformular: Das Formular
     * oben verlangt Vorname, Nachname und E-Mail und weist unvollständige
     * Eingaben ab - eine Kalendereinstellung dort mitzuführen hieße, sie bei
     * jeder abgewiesenen Namensänderung mit zu verlieren.
     */
    public function updateCalendarSettings(Request $request, Response $response): Response
    {
        $userId = (int)$_SESSION['user_id'];
        $data = (array)$request->getParsedBody();

        $feed = InputValidator::asString($data['calendar_task_feed'] ?? null);
        $format = InputValidator::asString($data['calendar_task_format'] ?? null);

        if (!in_array($feed, User::CALENDAR_TASK_FEEDS, true)) {
            $_SESSION['error'] = 'Ungültige Auswahl für die Aufgaben im Kalender.';
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }

        if (!in_array($format, User::CALENDAR_TASK_FORMATS, true)) {
            $_SESSION['error'] = 'Ungültige Auswahl für die Darstellung der Aufgaben.';
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }

        try {
            $user = User::find($userId);
            if ($user) {
                $user->calendar_task_feed = $feed;
                $user->calendar_task_format = $format;
                $user->save();

                $_SESSION['success'] = 'Deine Kalendereinstellungen wurden gespeichert.';
            }
        } catch (\Exception $e) {
            $this->logger->error(
                'Calendar settings update failed.',
                [
                    'event' => 'profile.calendar.update.failed',
                    'user_id' => $userId,
                    'exception' => $e,
                ]
            );
            $_SESSION['error'] = 'Fehler beim Speichern.';
        }

        return $response->withHeader('Location', '/profile')->withStatus(302);
    }

    /**
     * Übernimmt die Häkchen aus dem Reiter "Benachrichtigungen".
     *
     * Ausgewertet werden nur die Anlässe, die das Formular überhaupt anbieten
     * durfte - sonst schaltete ein zusammengebauter Aufruf etwas ab, das die
     * Person gar nicht zu sehen bekam. Ein fehlender Schlüssel heißt "Häkchen
     * raus": Nicht angehakte Kästchen sendet ein Browser nicht mit.
     */
    public function updateNotificationSettings(Request $request, Response $response): Response
    {
        $userId = (int)$_SESSION['user_id'];

        if ($this->notificationService === null) {
            $_SESSION['error'] = 'Benachrichtigungen sind in dieser Installation nicht verfügbar.';
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }

        $data = (array)$request->getParsedBody();
        $submitted = (array)($data['notifications'] ?? []);

        // Ein leeres Kästchen sendet der Browser gar nicht mit - ein fehlender
        // Kanal heißt also "abgewählt". Kommt statt der Kanäle ein einzelner
        // Wert, gilt der Anlass ebenso als abgewählt.
        // Nur die Kanäle, die das Formular gezeigt hat: Ohne eingerichtetes Push
        // fehlt dessen Spalte, und "fehlt" hieße sonst "abgewählt".
        $decisions = [];
        $channelsOffered = $this->notificationService->availableChannels();
        foreach ($this->notificationService->availableTypes() as $type) {
            $channels = is_array($submitted[$type] ?? null) ? $submitted[$type] : [];
            foreach ($channelsOffered as $channel) {
                $decisions[$type][$channel] = !empty($channels[$channel]);
            }
        }

        try {
            $this->notificationService->storeSettings($userId, $decisions);
            $_SESSION['success'] = 'Deine Benachrichtigungen wurden gespeichert.';
        } catch (\Exception $e) {
            $this->logger->error(
                'Notification settings update failed.',
                [
                    'event' => 'profile.notifications.update.failed',
                    'user_id' => $userId,
                    'exception' => $e,
                ]
            );
            $_SESSION['error'] = 'Fehler beim Speichern.';
        }

        return $response->withHeader('Location', '/profile')->withStatus(302);
    }

    public function updatePassword(Request $request, Response $response): Response
    {
        $userId = (int)$_SESSION['user_id'];
        $data = (array)$request->getParsedBody();

        // Über InputValidator::asString(), nicht roh aus dem Rumpf: `new_password[]=x`
        // kommt als Array an, und ein Array überlebte die drei Prüfungen darunter
        // (nicht leer, gleich der Bestätigung) bis in
        // PasswordPolicyService::validate(string) - dort endete es als TypeError und
        // damit als 500 samt Stapelverlauf statt als Formularhinweis.
        $oldPassword = InputValidator::asString($data['old_password'] ?? null);
        $newPassword = InputValidator::asString($data['new_password'] ?? null);
        $newPasswordConfirm = InputValidator::asString($data['new_password_confirm'] ?? null);

        if (!$oldPassword || !$newPassword || !$newPasswordConfirm) {
            $_SESSION['error'] = 'Bitte füllen Sie alle Felder aus.';
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }

        if ($newPassword !== $newPasswordConfirm) {
            $_SESSION['error'] = 'Das neue Passwort und die Bestätigung stimmen nicht überein.';
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }

        $passwordError = $this->passwordPolicyService->validate($newPassword);
        if ($passwordError !== null) {
            $_SESSION['error'] = $passwordError;
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }

        $user = User::find($userId);

        if (!$user || !password_verify($oldPassword, $user->password)) {
            $_SESSION['error'] = 'Das bisherige Passwort ist falsch.';
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }

        $user->password = PasswordHasher::hash($newPassword);
        $user->save();

        // Von außen ist nicht erkennbar, ob der Wechsel freiwillig oder ein Ernstfall
        // ist. Deshalb enden alle anderen Anmeldungen des Kontos: laufende Sitzungen
        // auf anderen Geräten, Angemeldet-bleiben-Token und die Zugangstoken
        // angeschlossener Anwendungen. Diese Sitzung bleibt angemeldet.
        $this->loginRevocation->revokeAllLogins($user, 'password_changed');

        // Die eigene Sitzung bleibt bestehen, bekommt aber eine neue Kennung: Wer sie
        // mitgelesen hat, kommt mit der alten nicht weiter. Der CSRF-Token geht
        // mit - er überlebt den Wechsel der Kennung sonst, und wer ihn vorher
        // kannte, kennt ihn danach weiter.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            Csrf::rotate();
        }

        $this->logger->info('Password changed.', [
            'event' => 'auth.password.changed',
            'user_id' => (int) $user->id,
        ]);

        $_SESSION['success'] = 'Dein Passwort wurde erfolgreich aktualisiert.';

        return $response->withHeader('Location', '/profile')->withStatus(302);
    }

    public function updateMailbox(Request $request, Response $response): Response
    {
        $wantsJson = RequestFormat::expectsJson($request);
        $userId = (int)$_SESSION['user_id'];
        $data = (array)$request->getParsedBody();

        $imapHost = trim(InputValidator::asString($data['imap_host'] ?? null));
        $imapPortRaw = trim(InputValidator::asString($data['imap_port'] ?? null));
        $imapEncryption = trim(InputValidator::asString($data['imap_encryption'] ?? null));
        $imapUsername = trim(InputValidator::asString($data['imap_username'] ?? null));
        $imapPassword = InputValidator::asString($data['imap_password'] ?? null);
        $smtpHost = trim(InputValidator::asString($data['smtp_host'] ?? null));
        $smtpPortRaw = trim(InputValidator::asString($data['smtp_port'] ?? null));
        $smtpEncryption = trim(InputValidator::asString($data['smtp_encryption'] ?? null));
        $hasExternalWebmailUrl = array_key_exists('external_webmail_url', $data);
        $externalWebmailUrl = $hasExternalWebmailUrl ? trim(InputValidator::asString($data['external_webmail_url'])) : '';

        $error = $this->validateMailboxConnectionFields($imapHost, $imapPortRaw, $imapEncryption);
        if ($error === null && ($imapUsername === '' || strlen($imapUsername) > 255)) {
            $error = 'Bitte gib einen gültigen Benutzernamen an (max. 255 Zeichen).';
        }

        if ($error === null && self::containsControlChars($imapUsername)) {
            $error = 'Der Benutzername darf keine Steuerzeichen enthalten.';
        }

        if ($error === null && $imapPassword !== '' && self::containsControlChars($imapPassword)) {
            $error = 'Das Passwort darf keine Steuerzeichen enthalten.';
        }

        if ($error === null && $externalWebmailUrl !== '') {
            $error = self::validateExternalWebmailUrl($externalWebmailUrl);
        }

        // Nach den Formprüfungen, damit ein leeres Feld seine eigene Meldung behält.
        if ($error === null) {
            $error = $this->rejectUnlistedMailbox(
                $this->mailboxAllowlist->rejectAccount($imapUsername, $imapHost, $smtpHost),
                'mailbox.save.not_allowed'
            );
        }

        $existingAccount = UserMailAccount::where('user_id', $userId)->first();

        if ($error === null && $imapPassword === '' && !$existingAccount) {
            $error = 'Bitte gib ein Passwort für den Mailbox-Zugang an.';
        }

        if ($error !== null) {
            if ($wantsJson) {
                return $this->jsonResponse($response, ['success' => false, 'message' => $error], 422);
            }
            $_SESSION['error'] = $error;
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }

        $imapEnabled = $this->isCheckboxChecked($data, 'imap_enabled');
        $mailBadgeEnabled = $this->isCheckboxChecked($data, 'mail_badge_enabled');

        $smtpPort = ($smtpPortRaw !== '' && ctype_digit($smtpPortRaw)) ? (int)$smtpPortRaw : null;
        // Dieselbe Liste wie beim Abruf: Auch der Versandweg trägt die
        // Zugangsdaten, und auch er wird von einem anderen Laufzeitsystem
        // (Tachyon) benutzt. Ein `none` fällt hier still weg, statt den ganzen
        // Zugang abzulehnen - das Feld ist freiwillig und war es immer.
        $validEncryptions = self::SELECTABLE_IMAP_ENCRYPTIONS;

        $attributes = [
            'imap_host' => $imapHost,
            'imap_port' => (int)$imapPortRaw,
            'imap_encryption' => $imapEncryption,
            'smtp_host' => $smtpHost !== '' ? $smtpHost : null,
            'smtp_port' => ($smtpHost !== '' && $smtpPort !== null && $smtpPort >= 1 && $smtpPort <= 65535)
                ? $smtpPort : null,
            'smtp_encryption' => ($smtpHost !== '' && in_array($smtpEncryption, $validEncryptions, true))
                ? $smtpEncryption : null,
            'imap_username' => $imapUsername,
            'imap_enabled' => $imapEnabled,
            'mail_badge_enabled' => $mailBadgeEnabled,
            // Neue Angaben, neuer Anlauf: Die gewachsene Wartezeit des
            // Badge-Abgleichs (MailBadgeRefreshMiddleware) beginnt wieder bei
            // fünf Minuten. Ohne das Zurücksetzen blieb ein Postfach, dessen
            // Passwort gerade korrigiert wurde, noch bis zu zwei Stunden auf dem
            // alten Zählerstand stehen - und genau wer es korrigiert, wartet auf
            // den Zähler in der Leiste.
            'mail_consecutive_failures' => 0,
        ];

        if ($hasExternalWebmailUrl) {
            $attributes['external_webmail_url'] = $externalWebmailUrl !== '' ? $externalWebmailUrl : null;
        }

        if ($imapPassword !== '') {
            $attributes['imap_password_enc'] = $this->crypto->encrypt($imapPassword);
        }

        try {
            UserMailAccount::updateOrCreate(['user_id' => $userId], $attributes);

            if ($imapPassword !== '') {
                $this->logger->info('Mail credentials changed.', [
                    'event' => 'mail.credentials.changed',
                ]);
            }

            $message = 'Mailbox-Einstellungen wurden gespeichert.';
            if ($wantsJson) {
                return $this->jsonResponse($response, ['success' => true, 'message' => $message], 200);
            }
            $_SESSION['success'] = $message;
        } catch (\Exception $e) {
            $this->logger->error(
                'Mail account update failed.',
                [
                    'event' => 'mail_account.update.failed',
                    'user_id' => $userId,
                ] + ExceptionLogContext::build($e)
            );
            $message = 'Fehler beim Speichern der Mailbox-Einstellungen.';
            if ($wantsJson) {
                return $this->jsonResponse($response, ['success' => false, 'message' => $message], 500);
            }
            $_SESSION['error'] = $message;
        }

        return $response->withHeader('Location', '/profile')->withStatus(302);
    }

    public function deleteMailbox(Request $request, Response $response): Response
    {
        $userId = (int)$_SESSION['user_id'];

        $account = UserMailAccount::where('user_id', $userId)->first();
        if ($account) {
            $account->delete();
            $_SESSION['success'] = 'Mailbox-Zugang wurde entfernt.';
        }

        return $response->withHeader('Location', '/profile')->withStatus(302);
    }

    public function testMailboxConnection(Request $request, Response $response): Response
    {
        $wantsJson = RequestFormat::expectsJson($request);
        $data = (array)$request->getParsedBody();
        if (!$wantsJson) {
            $_SESSION['mailbox_form_old'] = array_diff_key($data, ['imap_password' => true]);
        }

        $imapHost = trim(InputValidator::asString($data['imap_host'] ?? null));
        $imapPortRaw = trim(InputValidator::asString($data['imap_port'] ?? null));
        $imapEncryption = trim(InputValidator::asString($data['imap_encryption'] ?? null));

        $error = $this->validateMailboxConnectionFields($imapHost, $imapPortRaw, $imapEncryption);
        // Vor dem Verbindungsaufbau: Zu einem nicht freigegebenen Server geht der
        // Test gar nicht erst los.
        if ($error === null) {
            $error = $this->rejectUnlistedMailbox(
                $this->mailboxAllowlist->rejectHost($imapHost),
                'mailbox.test.not_allowed'
            );
        }
        if ($error !== null) {
            if ($wantsJson) {
                return $this->jsonResponse($response, ['success' => false, 'message' => $error], 422);
            }
            $_SESSION['error'] = $error;
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }

        $result = $this->imapProbe->probe($imapHost, (int) $imapPortRaw, $imapEncryption);

        if ($result === ImapConnectionProbe::BLOCKED) {
            $this->logger->warning(
                'Mailbox connection test blocked: host did not resolve to a public address.',
                [
                    'event' => 'mailbox.test.host_blocked',
                    'user_id' => (int)($_SESSION['user_id'] ?? 0),
                ]
            );
        }

        if ($result === ImapConnectionProbe::BLOCKED || $result === ImapConnectionProbe::UNREACHABLE) {
            // Deliberately generic: Der Fehlertext der Verbindung wird nicht genannt, und ein
            // gesperrter Host klingt wie ein unerreichbarer - sonst entstünde ein Orakel für
            // offen/geschlossen/gefiltert beim angefragten host:port.
            $message = 'Verbindung fehlgeschlagen: Host ist nicht erreichbar.';
            if ($wantsJson) {
                return $this->jsonResponse($response, ['success' => false, 'message' => $message], 200);
            }
            $_SESSION['error'] = $message;
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }

        if ($result === ImapConnectionProbe::OK) {
            $message = 'Verbindung erfolgreich.';
            if ($wantsJson) {
                return $this->jsonResponse($response, ['success' => true, 'message' => $message], 200);
            }
            $_SESSION['success'] = $message;
        } else {
            $message = 'Verbindung fehlgeschlagen: keine gültige IMAP-Antwort erhalten.';
            if ($wantsJson) {
                return $this->jsonResponse($response, ['success' => false, 'message' => $message], 200);
            }
            $_SESSION['error'] = $message;
        }

        return $response->withHeader('Location', '/profile')->withStatus(302);
    }

    /**
     * Übersetzt einen Ablehnungsgrund der Freigabeliste in die Meldung fürs
     * Formular und hält den Versuch fest - WARNING, weil ein fremder Server zu
     * einer Chor-Adresse genau der Angriff ist, gegen den die Liste steht.
     */
    private function rejectUnlistedMailbox(?string $reason, string $event): ?string
    {
        if ($reason === null) {
            return null;
        }

        $this->logger->warning('Mailbox rejected by allowlist.', [
            'event' => $event,
            'reason' => $reason,
            'user_id' => (int) ($_SESSION['user_id'] ?? 0),
        ]);

        return MailboxAllowlist::messageFor($reason);
    }

    private function validateMailboxConnectionFields(
        string $imapHost,
        string $imapPortRaw,
        string $imapEncryption
    ): ?string {
        if ($imapHost === '' || strlen($imapHost) > 255 || preg_match('/\s/', $imapHost)) {
            return 'Bitte gib einen gültigen Host ohne Leerzeichen an (max. 255 Zeichen).';
        }

        if ($imapPortRaw === '' || !ctype_digit($imapPortRaw)) {
            return 'Bitte gib einen gültigen Port an.';
        }

        $imapPort = (int)$imapPortRaw;
        if ($imapPort < 1 || $imapPort > 65535) {
            return 'Der Port muss zwischen 1 und 65535 liegen.';
        }

        if (!in_array($imapEncryption, self::SELECTABLE_IMAP_ENCRYPTIONS, true)) {
            return 'Bitte wähle eine Verschlüsselung (SSL oder TLS). '
                . 'Ohne Verschlüsselung ginge dein Passwort im Klartext über das Netz.';
        }

        return null;
    }

    /**
     * Externe Webmail-URL: nur http(s), gültige URL, max. 255 Zeichen.
     * Liefert null bei gültiger Eingabe, sonst die Fehlermeldung.
     */
    private static function validateExternalWebmailUrl(string $url): ?string
    {
        $isHttp = str_starts_with($url, 'https://') || str_starts_with($url, 'http://');
        if (!$isHttp || strlen($url) > 255 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return 'Bitte gib eine gültige Webmail-URL an (http:// oder https://, max. 255 Zeichen).';
        }

        return null;
    }

    /**
     * Reject ASCII control characters (incl. CR/LF/NUL). Credentials carrying
     * CR/LF would break out of an IMAP quoted-string and inject commands; they
     * are never valid in a username or password anyway.
     */
    private static function containsControlChars(string $value): bool
    {
        return preg_match('/[\x00-\x1F\x7F]/', $value) === 1;
    }

    private function isCheckboxChecked(array $data, string $key): bool
    {
        if (!array_key_exists($key, $data)) {
            return false;
        }

        $value = $data[$key];

        return $value === '1' || $value === 'on' || $value === true || $value === 1;
    }
}
