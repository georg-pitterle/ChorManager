<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AppSetting;
use App\Models\User;
use App\Models\UserNotificationSetting;
use App\Services\Notifications\InAppMessage;
use App\Services\Notifications\InAppNotificationStore;
use App\Util\MailBranding;
use App\Util\NotificationChannel;
use App\Util\NotificationType;
use App\Util\PushConfig;
use Illuminate\Support\Collection;
use Psr\Log\LoggerInterface;
use Slim\Views\Twig;

/**
 * Der einzige Weg, auf dem eine Benachrichtigung nach draußen geht.
 *
 * Drei Instanzen dürfen widersprechen, und alle drei werden hier geprüft statt
 * an jedem Auslöser erneut: das Modul (ist die Funktion überhaupt in Betrieb),
 * die Verwaltung (`AppSetting`, installationsweit) und die Person selbst
 * (`user_notification_settings`). Stünde diese Kette in den Controllern, fehlte
 * sie über kurz oder lang an einer Stelle - und genau dort schriebe der
 * ChorManager jemandem, der das abbestellt hat.
 *
 * Jeder Anlass geht über drei Kanäle: die Mail, die Glocke in der Kopfzeile und
 * Push auf das angemeldete Gerät. Modul und Verwaltung gelten für alle drei
 * gemeinsam, die Person entscheidet je Kanal. Eine gültige E-Mail-Adresse
 * braucht nur die Mail - wer keine hat, bekommt trotzdem den Eintrag in der
 * Glocke und die Nachricht aufs Gerät. Push gibt es nur, wenn die Installation
 * VAPID-Schlüssel hat (`PushConfig`); sonst fällt der Kanal still aus.
 */
class NotificationService
{
    private readonly InAppNotificationStore $inAppStore;

    private readonly PushConfig $pushConfig;

    private readonly PushQueueService $pushQueue;

    /** Mail-Empfänger, bei denen das Einreihen im letzten `notify()` scheiterte. */
    private int $lastFailureCount = 0;

    private int $lastReachCount = 0;

    /**
     * @param array<string, bool> $modules Flags aus `settings.modules`
     */
    public function __construct(
        private readonly MailQueueService $mailQueueService,
        private readonly Twig $view,
        private readonly LoggerInterface $logger,
        private readonly array $modules = [],
        ?InAppNotificationStore $inAppStore = null,
        ?PushConfig $pushConfig = null,
        ?PushQueueService $pushQueue = null
    ) {
        $this->inAppStore = $inAppStore ?? new InAppNotificationStore();
        // Ohne übergebene Konfiguration kein Push: Tests und Aufrufer, die den
        // Kanal nicht kennen, sollen nicht von der Umgebung abhängen.
        $this->pushConfig = $pushConfig ?? new PushConfig('', '', '');
        $this->pushQueue = $pushQueue ?? new PushQueueService();
    }

    /**
     * Wie viele Mail-Empfänger im letzten `notify()` an einem Fehler scheiterten.
     *
     * `notify()` gibt nur die eingereihten Mails zurück; 0 kann "niemand wollte"
     * oder "alles scheiterte" heißen. Wer einen Lauf bei Totalausfall
     * wiederholen will (Anmelde-Erinnerung), braucht den Unterschied.
     */
    public function lastFailureCount(): int
    {
        return $this->lastFailureCount;
    }

    /**
     * Wie viele Zustellungen das letzte `notify()` über alle Kanäle angelegt
     * hat: Mails, Glocken-Einträge und Push-Zeilen zusammen.
     *
     * Wer einen Lauf bei Totalausfall wiederholt, darf das nur, wenn auch
     * Glocke und Push niemanden erreicht haben - sonst bekämen diese
     * Empfänger die Nachricht bei jedem Versuch neu.
     */
    public function lastReachCount(): int
    {
        return $this->lastReachCount;
    }

    /**
     * Ob die Installation Push versenden kann (VAPID-Schlüssel vorhanden).
     */
    public function isPushAvailable(): bool
    {
        return $this->pushConfig->isConfigured();
    }

    /**
     * Die Kanäle, die diese Installation anbietet - für das Profilformular,
     * das nur auswerten darf, was es auch gezeigt hat.
     *
     * @return list<string>
     */
    public function availableChannels(): array
    {
        return array_values(array_filter(
            NotificationChannel::all(),
            fn (string $channel): bool => $channel !== NotificationChannel::PUSH || $this->isPushAvailable()
        ));
    }

    /**
     * Benachrichtigt alle Empfänger, die es wollen - per Mail, in der Glocke und
     * per Push, jeder Kanal für sich geprüft. Gibt zurück, wie viele **Mails**
     * eingereiht wurden; was die übrigen Kanäle erreicht haben, steht in
     * `lastReachCount()`.
     *
     * Der Glockentext ist Pflicht, damit kein Auslöser die übrigen Kanäle
     * vergessen kann - Push versendet denselben Text.
     *
     * `$actorUserId` ist die Person, die den Anlass ausgelöst hat. Sie bekommt
     * nichts: Wer sich selbst eine Aufgabe zuweist oder den eigenen Kommentar
     * schreibt, weiß es bereits.
     *
     * @param iterable<User> $recipients
     * @param array<string, mixed> $context Zusätzliche Variablen für die Mail-Vorlage
     */
    public function notify(
        string $type,
        iterable $recipients,
        string $subject,
        string $template,
        InAppMessage $inApp,
        array $context = [],
        ?int $actorUserId = null
    ): int {
        $this->lastFailureCount = 0;
        $this->lastReachCount = 0;

        if (!$this->isAvailable($type)) {
            return 0;
        }

        $candidates = $this->candidates($recipients, $actorUserId);
        if ($candidates === []) {
            return 0;
        }

        $inAppCount = $this->ringBell($type, $inApp, $candidates, $actorUserId);
        $enqueued = $this->enqueueMails($type, $candidates, $subject, $template, $context);
        $pushCount = $this->enqueuePush($type, $inApp, $candidates);
        $this->lastReachCount = $enqueued + $inAppCount + $pushCount;

        $this->logger->info('Notifications enqueued.', [
            'event' => 'notification.enqueued',
            'notification_type' => $type,
            'recipient_count' => $enqueued,
            'in_app_count' => $inAppCount,
            'push_count' => $pushCount,
        ]);

        return $enqueued;
    }

    /**
     * @param array<int, User> $candidates
     * @param array<string, mixed> $context
     */
    private function enqueueMails(
        string $type,
        array $candidates,
        string $subject,
        string $template,
        array $context
    ): int {
        $eligible = $this->withoutOptedOut(
            $type,
            NotificationChannel::MAIL,
            array_filter($candidates, fn (User $user): bool => $this->hasUsableEmail($user))
        );

        if ($eligible === []) {
            return 0;
        }

        $branding = MailBranding::resolve();
        $enqueued = 0;

        foreach ($eligible as $user) {
            try {
                $bodyHtml = $this->view->fetch($template, array_merge($branding, $context, [
                    'user' => $user,
                    'notification_label' => NotificationType::label($type),
                ]));

                $this->mailQueueService->enqueueNotificationMail(
                    (string) $user->email,
                    $subject,
                    $bodyHtml,
                    $type,
                    (int) $user->id,
                    $this->entityReference($context)
                );

                $enqueued++;
            } catch (\Throwable $e) {
                $this->lastFailureCount++;
                // Ein Empfänger, an dem es scheitert, darf die übrigen nicht
                // mitreißen - sonst entscheidet die Reihenfolge der Liste
                // darüber, wer benachrichtigt wird.
                $this->logger->error('Enqueueing notification failed.', [
                    'event' => 'notification.enqueue_failed',
                    'notification_type' => $type,
                    'user_id' => (int) $user->id,
                    'exception' => $e,
                ]);
            }
        }

        return $enqueued;
    }

    /**
     * @param array<int, User> $candidates
     */
    private function ringBell(string $type, InAppMessage $inApp, array $candidates, ?int $actorUserId): int
    {
        $eligible = $this->withoutOptedOut($type, NotificationChannel::IN_APP, $candidates);
        if ($eligible === []) {
            return 0;
        }

        try {
            return $this->inAppStore->createMany(
                $type,
                $inApp,
                array_map(static fn (User $user): int => (int) $user->id, $eligible),
                $actorUserId
            );
        } catch (\Throwable $e) {
            // Die Glocke ist der leisere Kanal: Scheitert sie, sollen die Mails
            // trotzdem hinausgehen.
            $this->logger->error('Writing in-app notifications failed.', [
                'event' => 'notification.in_app_failed',
                'notification_type' => $type,
                'exception' => $e,
            ]);

            return 0;
        }
    }

    /**
     * Reiht Push je Gerät ein, für alle, die den Anlass per Push wollen.
     *
     * Wie die Glocke darf Push die Mails nicht mitreißen: Ein Fehler wird
     * geloggt, der Rest läuft weiter.
     *
     * @param array<int, User> $candidates
     */
    private function enqueuePush(string $type, InAppMessage $inApp, array $candidates): int
    {
        if (!$this->isPushAvailable()) {
            return 0;
        }

        $eligible = $this->withoutOptedOut($type, NotificationChannel::PUSH, $candidates);
        if ($eligible === []) {
            return 0;
        }

        try {
            return $this->pushQueue->enqueueForUsers(
                $type,
                $inApp,
                array_map(static fn (User $user): int => (int) $user->id, $eligible)
            );
        } catch (\Throwable $e) {
            $this->logger->error('Enqueueing push notifications failed.', [
                'event' => 'notification.push_failed',
                'notification_type' => $type,
                'exception' => $e,
            ]);

            return 0;
        }
    }

    /**
     * Ob der Anlass überhaupt auftreten darf: Modul in Betrieb und von der
     * Verwaltung nicht abgeschaltet.
     */
    public function isAvailable(string $type): bool
    {
        if (!NotificationType::exists($type)) {
            return false;
        }

        $module = NotificationType::module($type);
        if ($module !== null && !($this->modules[$module] ?? false)) {
            return false;
        }

        return $this->isEnabledGlobally($type);
    }

    private function isEnabledGlobally(string $type): bool
    {
        $value = AppSetting::text(NotificationType::settingKey($type));

        // Kein Eintrag heißt "wie vorgesehen" - die Verwaltung muss nicht erst
        // jeden Anlass bestätigen, damit er funktioniert.
        if ($value === null) {
            return NotificationType::defaultEnabled($type);
        }

        return $value === '1';
    }

    /**
     * Wer überhaupt in Frage kommt - für alle Kanäle gleich: nicht die
     * auslösende Person, nur aktive Konten, jede Person einmal.
     *
     * @param iterable<User> $recipients
     * @return array<int, User> nach `user_id`
     */
    private function candidates(iterable $recipients, ?int $actorUserId): array
    {
        $candidates = [];
        foreach ($recipients as $user) {
            if (!$user instanceof User) {
                continue;
            }

            $userId = (int) $user->id;

            if ($userId <= 0 || ($actorUserId !== null && $userId === $actorUserId)) {
                continue;
            }

            if (!$user->is_active) {
                continue;
            }

            // Dieselbe Person kann über zwei Wege in der Liste stehen - etwa als
            // Zugewiesene *und* als Erstellerin einer Aufgabe.
            $candidates[$userId] = $user;
        }

        return $candidates;
    }

    private function hasUsableEmail(User $user): bool
    {
        $email = trim((string) $user->email);

        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Wer diesen Anlass auf diesem Kanal haben will: die eigene Entscheidung,
     * ersatzweise die Vorgabe des Anlasses.
     *
     * Dieselbe Regel wie in `wantsNotification()` und `settingsFor()`, nur für
     * alle Empfänger auf einmal. Vorher stand hier die kürzere Fassung "wer
     * keine abbestellende Zeile hat, bekommt es" - richtig nur, solange jeder
     * Anlass `'default' => true` trägt, denn `storeSettings()` löscht die Zeile,
     * sobald sie sich mit der Vorgabe deckt. Ein Anlass mit
     * `'default' => false` ginge damit an alle, die ihn nie eingeschaltet haben,
     * während das Profilformular und `wantsNotification()` das Gegenteil sagen -
     * und widersprechen dürfen die drei Instanzen laut Klassenkommentar gerade
     * nicht. Die Vorgabe hier mitzulesen kostet keine zweite Abfrage.
     *
     * @param array<int, User> $users nach `user_id`
     * @return list<User>
     */
    private function withoutOptedOut(string $type, string $channel, array $users): array
    {
        if ($users === []) {
            return [];
        }

        $stored = $this->storedDecisions($type, $channel, array_keys($users));
        $default = NotificationType::defaultEnabled($type, $channel);

        return array_values(array_filter(
            $users,
            static fn (User $user): bool => $stored[(int) $user->id] ?? $default
        ));
    }

    /**
     * Die hinterlegten Entscheidungen zu diesem Anlass und Kanal. Eine Abfrage
     * für alle Empfänger statt einer je Person - bei einem Chortermin sind das
     * schnell hundert. Wer keine Zeile hat, fehlt hier und bekommt oben die
     * Vorgabe.
     *
     * @param list<int> $userIds
     * @return array<int, bool>
     */
    private function storedDecisions(string $type, string $channel, array $userIds): array
    {
        $rows = UserNotificationSetting::query()
            ->where('notification_type', $type)
            ->where('channel', $channel)
            ->whereIn('user_id', $userIds)
            ->get(['user_id', 'enabled']);

        $decisions = [];
        foreach ($rows as $row) {
            $decisions[(int) $row->user_id] = (bool) $row->enabled;
        }

        return $decisions;
    }

    /**
     * Bezug auf das auslösende Objekt für die Nutzlast der Warteschlange -
     * damit sich eine Mail später einem Termin oder einer Aufgabe zuordnen
     * lässt, ohne den Betreff zu deuten.
     *
     * @param array<string, mixed> $context
     * @return array{entity_type: string, entity_id: int}|null
     */
    private function entityReference(array $context): ?array
    {
        $entityKeys = [
            'task' => 'task',
            'event' => 'event',
            'project' => 'project',
            'contact' => 'sponsoring_contact',
        ];

        foreach ($entityKeys as $key => $entityType) {
            $entity = $context[$key] ?? null;
            if (is_object($entity) && isset($entity->id)) {
                return ['entity_type' => $entityType, 'entity_id' => (int) $entity->id];
            }
        }

        return null;
    }

    /**
     * Die anzeigbaren Anlässe nach Gruppen.
     *
     * Welches Modul läuft, weiß dieser Dienst ohnehin - die Aufrufer sollen die
     * Modul-Flags nicht ein zweites Mal beschaffen und dabei zu einem anderen
     * Ergebnis kommen als der Versand.
     *
     * @return array<string, list<array{type: string, label: string, description: string}>>
     */
    public function availableGrouped(): array
    {
        $groups = [];

        foreach (NotificationType::grouped($this->modules) as $group => $types) {
            $available = array_values(array_filter(
                $types,
                fn (array $type): bool => $this->isAvailable($type['type'])
            ));

            if ($available !== []) {
                $groups[$group] = $available;
            }
        }

        return $groups;
    }

    /**
     * Die Anlässe, die das jeweilige Modul zulässt - ohne Rücksicht darauf, ob
     * die Verwaltung sie abgeschaltet hat.
     *
     * Genau das braucht die Verwaltungsseite: Sie muss auch die abgeschalteten
     * zeigen, sonst ließe sich ein einmal abgeschalteter nie wieder einschalten.
     *
     * @return array<string, list<array{type: string, label: string, description: string}>>
     */
    public function moduleAvailableGrouped(): array
    {
        return NotificationType::grouped($this->modules);
    }

    /**
     * Die Schlüssel aller anzeigbaren Anlässe - für Formulare, die eine
     * Eingabe gegen das Erlaubte prüfen.
     *
     * @return list<string>
     */
    public function availableTypes(): array
    {
        $types = [];
        foreach ($this->availableGrouped() as $group) {
            foreach ($group as $entry) {
                $types[] = $entry['type'];
            }
        }

        return $types;
    }

    /**
     * Ob eine bestimmte Person diesen Anlass auf diesem Kanal bekommen möchte.
     * Für das Profilformular und für Einzelfallprüfungen.
     */
    public function wantsNotification(int $userId, string $type, string $channel = NotificationChannel::MAIL): bool
    {
        $setting = UserNotificationSetting::query()
            ->where('user_id', $userId)
            ->where('notification_type', $type)
            ->where('channel', $channel)
            ->value('enabled');

        if ($setting === null) {
            return NotificationType::defaultEnabled($type, $channel);
        }

        return (bool) $setting;
    }

    /**
     * Die Entscheidungen einer Person über alle Anlässe und Kanäle, für das
     * Profilformular.
     *
     * @return array<string, array{mail: bool, in_app: bool, push: bool}>
     */
    public function settingsFor(int $userId): array
    {
        $stored = [];
        foreach (UserNotificationSetting::query()->where('user_id', $userId)->get() as $row) {
            $stored[(string) $row->notification_type][(string) $row->channel] = (bool) $row->enabled;
        }

        $settings = [];
        foreach (NotificationType::all() as $type) {
            $enabled = static fn (string $channel): bool => $stored[$type][$channel]
                ?? NotificationType::defaultEnabled($type, $channel);
            $settings[$type] = [
                NotificationChannel::MAIL => $enabled(NotificationChannel::MAIL),
                NotificationChannel::IN_APP => $enabled(NotificationChannel::IN_APP),
                NotificationChannel::PUSH => $enabled(NotificationChannel::PUSH),
            ];
        }

        return $settings;
    }

    /**
     * Übernimmt die Entscheidungen aus dem Profilformular, je Anlass und Kanal.
     *
     * Gespeichert wird nur, was von der Vorgabe abweicht; deckt sich die
     * Entscheidung mit ihr, verschwindet die Zeile wieder. So bleibt die
     * Tabelle klein und eine später geänderte Vorgabe greift für alle, die
     * nichts anderes wollten. Ein Kanal, der in `$decisions` fehlt, bleibt
     * unverändert.
     *
     * @param array<string, array<string, bool>> $decisions
     */
    public function storeSettings(int $userId, array $decisions): void
    {
        foreach ($decisions as $type => $channels) {
            if (!NotificationType::exists($type)) {
                continue;
            }

            foreach (NotificationChannel::all() as $channel) {
                if (!array_key_exists($channel, $channels)) {
                    continue;
                }

                $enabled = (bool) $channels[$channel];
                $key = ['user_id' => $userId, 'notification_type' => $type, 'channel' => $channel];

                if ($enabled === NotificationType::defaultEnabled($type, $channel)) {
                    UserNotificationSetting::query()->where($key)->delete();
                    continue;
                }

                UserNotificationSetting::updateOrCreate($key, ['enabled' => $enabled]);
            }
        }
    }

    /**
     * Mail-Empfänger als Sammlung, gefiltert wie beim Versand - für Auslöser,
     * die vorher wissen wollen, ob überhaupt jemand übrig bleibt.
     *
     * @param iterable<User> $recipients
     * @return Collection<int, User>
     */
    public function eligibleRecipients(string $type, iterable $recipients, ?int $actorUserId = null): Collection
    {
        if (!$this->isAvailable($type)) {
            return new Collection();
        }

        $withEmail = array_filter(
            $this->candidates($recipients, $actorUserId),
            fn (User $user): bool => $this->hasUsableEmail($user)
        );

        return new Collection($this->withoutOptedOut($type, NotificationChannel::MAIL, $withEmail));
    }
}
