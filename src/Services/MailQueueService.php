<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MailQueue;
use Carbon\Carbon;
use Exception;

class MailQueueService
{
    /**
     * Enqueue a newsletter mail.
     *
     * @param string $recipientEmail
     * @param string $subject
     * @param string $bodyHtml
     * @param int $newsletterId
     * @param int $recipientId
     * @return MailQueue
     * @throws Exception
     */
    public function enqueueNewsletterMail(
        string $recipientEmail,
        string $subject,
        string $bodyHtml,
        int $newsletterId,
        int $recipientId
    ): MailQueue {
        return $this->enqueueGenericMail(
            mailType: MailQueue::MAIL_TYPE_NEWSLETTER,
            recipientEmail: $recipientEmail,
            subject: $subject,
            bodyHtml: $bodyHtml,
            payload: [
                'newsletter_id' => $newsletterId,
                'recipient_id' => $recipientId,
            ]
        );
    }

    /**
     * Reiht eine Einladung ein.
     *
     * Der Einladungs-Token steckt im Link des Mailtextes und wird nicht
     * zusätzlich gespeichert - Begründung bei `enqueuePasswordResetMail()`.
     *
     * @throws Exception
     */
    public function enqueueInvitationMail(
        string $recipientEmail,
        string $subject,
        string $bodyHtml,
        int $userId
    ): MailQueue {
        return $this->enqueueGenericMail(
            mailType: MailQueue::MAIL_TYPE_INVITATION,
            recipientEmail: $recipientEmail,
            subject: $subject,
            bodyHtml: $bodyHtml,
            payload: [
                'user_id' => $userId,
            ]
        );
    }

    /**
     * Reiht eine Passwort-Zurücksetzung ein.
     *
     * Den Token nimmt die Warteschlange nicht an. Er stand zuvor in der
     * Nutzlast, und dort las ihn niemand: Geprüft wird gegen `password_resets`,
     * aus der Nutzlast holt sich nur `user_id` jemand ab. Ein Einmal-Link zum
     * Konto, den kein Ablauf wieder entfernt, ist damit reine Hinterlassenschaft
     * - und eine, die der Mailtext ohnehin enthält, dessen Spalte
     * MailDeliveryService nach dem Zustellen genau deswegen leert. Ohne
     * Parameter kann ihn auch kein künftiger Aufrufer wieder hereingeben.
     *
     * @throws Exception
     */
    public function enqueuePasswordResetMail(
        string $recipientEmail,
        string $subject,
        string $bodyHtml,
        int $userId
    ): MailQueue {
        return $this->enqueueGenericMail(
            mailType: MailQueue::MAIL_TYPE_PASSWORD_RESET,
            recipientEmail: $recipientEmail,
            subject: $subject,
            bodyHtml: $bodyHtml,
            payload: [
                'user_id' => $userId,
            ]
        );
    }

    /**
     * Testmail eines Newsletters an die auslösende Person. Ohne Empfängerzeile, weil
     * die Testmail nicht Teil des Versands ist und keine Zustellstatistik erzeugen darf.
     *
     * @throws Exception
     */
    public function enqueueNewsletterTestMail(
        string $recipientEmail,
        string $subject,
        string $bodyHtml,
        int $newsletterId
    ): MailQueue {
        return $this->enqueueGenericMail(
            mailType: MailQueue::MAIL_TYPE_NEWSLETTER,
            recipientEmail: $recipientEmail,
            subject: $subject,
            bodyHtml: $bodyHtml,
            payload: [
                'newsletter_id' => $newsletterId,
                'test_mail' => true,
            ]
        );
    }

    /**
     * Sicherheitsmeldung an ein Konto: ein Vorgang, über den die betroffene
     * Person Bescheid wissen muss, auch wenn sie ihn nicht ausgelöst hat.
     *
     * Eigene Mailart und nicht `notification`: Die Anlässe der Glocke sind je
     * Mitglied abschaltbar und an ihr Modul gebunden (NotificationService), und
     * beides darf für eine Sicherheitsmeldung nicht gelten. Welcher Anlass es
     * war, steht in der Nutzlast unter `security_event` - dieselbe Aufteilung
     * wie bei `notification`, damit ein weiterer Anlass die Spalte nicht erneut
     * umbaut.
     *
     * Die Empfängeradresse kommt als Parameter und nicht aus dem Mitglied: Der
     * erste Anlass meldet genau den Wechsel der Adresse, und die Meldung geht an
     * die bisherige - die am Mitglied dann schon nicht mehr steht.
     *
     * @throws Exception
     */
    public function enqueueSecurityNoticeMail(
        string $recipientEmail,
        string $subject,
        string $bodyHtml,
        string $securityEvent,
        int $userId
    ): MailQueue {
        return $this->enqueueGenericMail(
            mailType: MailQueue::MAIL_TYPE_SECURITY_NOTICE,
            recipientEmail: $recipientEmail,
            subject: $subject,
            bodyHtml: $bodyHtml,
            payload: [
                'security_event' => $securityEvent,
                'user_id' => $userId,
            ]
        );
    }

    /**
     * Enqueue a notification mail.
     *
     * Alle Anlässe teilen sich den Mail-Typ `notification`; welcher es war,
     * steht in der Nutzlast. Neun ENUM-Werte hätten bedeutet, dass jeder
     * weitere Anlass die Spalte umbaut (siehe Migration 20260830142000).
     *
     * @param array{entity_type: string, entity_id: int}|null $entity
     * @throws Exception
     */
    public function enqueueNotificationMail(
        string $recipientEmail,
        string $subject,
        string $bodyHtml,
        string $notificationType,
        int $userId,
        ?array $entity = null
    ): MailQueue {
        return $this->enqueueGenericMail(
            mailType: MailQueue::MAIL_TYPE_NOTIFICATION,
            recipientEmail: $recipientEmail,
            subject: $subject,
            bodyHtml: $bodyHtml,
            payload: array_merge([
                'notification_type' => $notificationType,
                'user_id' => $userId,
            ], $entity ?? [])
        );
    }

    /**
     * Generic enqueue logic.
     *
     * @param string $mailType
     * @param string $recipientEmail
     * @param string $subject
     * @param string $bodyHtml
     * @param array $payload
     * @return MailQueue
     * @throws Exception
     */
    private function enqueueGenericMail(
        string $mailType,
        string $recipientEmail,
        string $subject,
        string $bodyHtml,
        array $payload
    ): MailQueue {
        if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            throw new Exception("Invalid email address: {$recipientEmail}");
        }

        $entry = MailQueue::create([
            'mail_type' => $mailType,
            'recipient_email' => $recipientEmail,
            'subject' => $subject,
            'body_html' => $bodyHtml,
            'payload_json' => $payload,
            'status' => MailQueue::STATUS_QUEUED,
            'attempts' => 0,
            'max_attempts' => 3,
            'is_retryable' => false,
            'next_attempt_at' => Carbon::now(),
        ]);

        return $entry;
    }
}
