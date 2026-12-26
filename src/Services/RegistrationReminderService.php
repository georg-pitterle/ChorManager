<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Event;
use App\Models\User;
use App\Services\Notifications\InAppMessage;
use App\Util\NotificationType;
use Carbon\Carbon;
use Psr\Log\LoggerInterface;

class RegistrationReminderService implements DueReminderService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly LoggerInterface $logger,
        private readonly EventAudienceService $audience = new EventAudienceService()
    ) {
    }

    /**
     * Erinnert vor dem Anmeldeschluss alle aus der Zielgruppe, die sich noch
     * nicht eingetragen haben - per Mail, Glocke und Push, je nachdem, was sie
     * im Profil eingeschaltet haben (Anlass `event_registration_due`).
     *
     * Gibt die Zahl der eingereihten Mails zurück.
     */
    public function processDue(string $baseUrl): int
    {
        $daysBefore = (int) AppSetting::text(AppSetting::KEY_REGISTRATION_REMINDER_DAYS_BEFORE, '0');

        // Beide Schalter müssen an sein: das Fenster aus den App-Einstellungen
        // und der Anlass selbst. Vor dem Beanspruchen geprüft, damit ein
        // abgeschalteter Anlass keinen Termin als erinnert markiert.
        if ($daysBefore <= 0 || !$this->notifications->isAvailable(NotificationType::EVENT_REGISTRATION_DUE)) {
            return 0;
        }

        $now = Carbon::now();
        $windowEnd = $now->copy()->addDays($daysBefore);

        $events = Event::where('registration_enabled', true)
            ->whereNull('registration_reminder_sent_at')
            ->where('starts_at', '>', $now)
            ->get()
            ->filter(function (Event $event) use ($now, $windowEnd) {
                $deadline = $event->registrationDeadlineAt();
                return $deadline->greaterThan($now) && $deadline->lessThanOrEqualTo($windowEnd);
            });

        $enqueued = 0;

        foreach ($events as $event) {
            $claimedAt = Carbon::now();

            // Bedingtes Update als Lock: läuft ein zweiter Worker parallel, gewinnt genau einer
            // das Event. Ohne diesen Claim bekäme jeder Empfänger die Erinnerung mehrfach.
            $claimed = Event::query()
                ->whereKey((int) $event->id)
                ->whereNull('registration_reminder_sent_at')
                ->update(['registration_reminder_sent_at' => $claimedAt]);

            if ($claimed === 0) {
                continue;
            }

            $event->registration_reminder_sent_at = $claimedAt;
            $event->syncOriginal();

            $recipients = $this->unregisteredEligibleUsers($event);
            $link = rtrim($baseUrl, '/') . '/registrations/' . $event->id;
            $deadline = $event->registrationDeadlineAt()->format('d.m.Y H:i');
            $subject = 'Erinnerung: Anmeldung zu "' . $event->title . '"';

            $sent = $this->notifications->notify(
                NotificationType::EVENT_REGISTRATION_DUE,
                $recipients,
                $subject,
                'emails/notification_event_registration_due.twig',
                new InAppMessage(
                    'Anmeldung: ' . $event->title,
                    'Anmeldeschluss ' . $deadline . ' Uhr',
                    '/registrations/' . $event->id,
                    'event',
                    (int) $event->id
                ),
                [
                    'event' => $event,
                    'deadline' => $deadline,
                    'link' => $link,
                    'profile_url' => rtrim($baseUrl, '/') . '/profile',
                ]
            );
            $failed = $this->notifications->lastFailureCount();
            $enqueued += $sent;

            // Hat kein Kanal jemanden erreicht und lag es an Fehlern, wird der Claim wieder
            // freigegeben, damit ein späterer Lauf es erneut versucht. Hat auch nur eine
            // Mail, ein Glocken-Eintrag oder eine Push-Zeile jemanden erreicht, bleibt die
            // Markierung stehen: sonst bekämen diese Empfänger die Erinnerung im nächsten
            // Lauf ein zweites Mal - Glocke und Push stündlich bis zum Anmeldeschluss.
            if ($this->notifications->lastReachCount() === 0 && $failed > 0) {
                Event::query()
                    ->whereKey((int) $event->id)
                    ->where('registration_reminder_sent_at', $claimedAt)
                    ->update(['registration_reminder_sent_at' => null]);

                $event->registration_reminder_sent_at = null;
                $event->syncOriginal();

                $this->logger->warning('Registration reminder round released for retry.', [
                    'event' => 'registration_reminder.retry_scheduled',
                    'event_id' => (int) $event->id,
                    'recipient_count' => count($recipients),
                    'failed_count' => $failed,
                ]);

                continue;
            }

            $this->logger->info('Registration reminder round completed.', [
                'event' => 'registration_reminder.sent',
                'event_id' => (int) $event->id,
                'recipient_count' => count($recipients),
                'failed_count' => $failed,
            ]);
        }

        return $enqueued;
    }

    /**
     * @return array<int, User>
     */
    private function unregisteredEligibleUsers(Event $event): array
    {
        // Ohne Filter auf die Mail-Adresse: Glocke und Push erreichen auch
        // Mitglieder ohne Adresse; ob eine Mail geht, prüft NotificationService.
        $query = $this->audience->eligibleUsersQuery($event)
            ->whereDoesntHave('eventRegistrations', function ($q) use ($event) {
                $q->where('event_id', (int) $event->id);
            });

        return $query->get()->all();
    }
}
