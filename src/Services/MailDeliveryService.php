<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\MailQueueEntryNotClaimableException;
use App\Models\MailQueue;
use App\Models\NewsletterRecipient;
use App\Models\User;
use Carbon\Carbon;
use Exception;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

class MailDeliveryService
{
    private Mailer $mailer;
    private NewsletterAttachmentService $attachments;
    private LoggerInterface $logger;

    public function __construct(
        Mailer $mailer,
        ?NewsletterAttachmentService $attachments = null,
        ?LoggerInterface $logger = null
    ) {
        $this->mailer = $mailer;
        $this->logger = $logger ?? new NullLogger();

        // Der Dienst ist zustandslos und liest nur. Der Vorgabewert hält die
        // Aufrufer frei, die den Versand ohne Newsletter-Bezug bauen - etwa
        // den Queue-Worker in bin/ und die Tests der Zustellwege.
        $this->attachments = $attachments ?? new NewsletterAttachmentService();
    }

    /**
     * Process all due mail queue entries.
     *
     * Gezählt wird, was dieser Durchlauf tatsächlich getan hat. Ein Eintrag, den ein
     * zweiter Durchlauf vorweggenommen hat, steht in keiner der vier Zahlen: Er ist
     * nicht gescheitert, aber auch nicht von hier aus verschickt worden.
     *
     * @param int $batchSize
     * @return array ['sent' => int, 'skipped' => int, 'failed' => int, 'dead' => int]
     */
    public function processDueEntries(int $batchSize = 50): array
    {
        // Ohne ausdrückliche Sortierung entscheidet die Datenbank, welchen
        // Ausschnitt der Warteschlange der Durchlauf erwischt - einzelne Mails
        // könnten dabei beliebig lange liegen bleiben.
        $entries = MailQueue::dueSoon()
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($batchSize)
            ->get();

        $stats = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'dead' => 0];

        foreach ($entries as $entry) {
            try {
                $this->sendEntry($entry);
            } catch (MailQueueEntryNotClaimableException) {
                // Ein zweiter Durchlauf war schneller, oder die Zeile ist inzwischen
                // weg. Beides ist kein Fehlschlag und zählt deshalb nirgends mit: Die
                // Mail ist unterwegs oder es gibt sie nicht mehr. Gezählt wurde es
                // vorher als `failed`, und ein gesunder Versand mit zwei Arbeitern sah
                // damit nach Problemen aus.
                continue;
            } catch (Throwable $e) {
                // Throwable statt Exception: Ein TypeError aus dem Mailer ist ein
                // Error und riss bisher den ganzen Durchlauf mit - alle Mails
                // hinter der fehlerhaften blieben in dieser Runde liegen.
                $stats['failed']++;
                continue;
            }

            $entry->refresh();

            if ($entry->status === MailQueue::STATUS_SENT) {
                if ($entry->delivery_status === MailQueue::DELIVERY_STATUS_SKIPPED) {
                    $stats['skipped']++;
                    continue;
                }

                $stats['sent']++;
                continue;
            }

            if ($entry->status === MailQueue::STATUS_SKIPPED) {
                $stats['skipped']++;
                continue;
            }

            if ($entry->status === MailQueue::STATUS_DEAD) {
                $stats['dead']++;
                continue;
            }

            if ($entry->status === MailQueue::STATUS_FAILED) {
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /**
     * Repair entries that are stuck in sending state.
     */
    public function repairStaleSendingEntries(int $minutes = 15): int
    {
        $now = Carbon::now();
        $threshold = $now->copy()->subMinutes($minutes);

        $staleEntries = MailQueue::query()
            ->where('status', MailQueue::STATUS_SENDING)
            ->where('updated_at', '<=', $threshold)
            ->get();

        $repaired = 0;

        foreach ($staleEntries as $entry) {
            $newAttempts = (int) $entry->attempts + 1;
            $maxAttempts = (int) $entry->max_attempts;
            $isDead = $newAttempts >= $maxAttempts;

            $affected = MailQueue::query()
                ->where('id', $entry->id)
                ->where('status', MailQueue::STATUS_SENDING)
                ->where('updated_at', '<=', $threshold)
                ->update([
                    'status' => $isDead ? MailQueue::STATUS_DEAD : MailQueue::STATUS_FAILED,
                    'is_retryable' => !$isDead,
                    'next_attempt_at' => $isDead ? null : $now,
                    'last_attempt_at' => $now,
                    'attempts' => $newAttempts,
                    'error_code' => 'stale_sending_timeout',
                    'error_message' => sprintf('Watchdog recovered stale sending entry after %d minutes.', $minutes),
                ]);

            if ($affected !== 1) {
                continue;
            }

            if ($isDead && $entry->mail_type === MailQueue::MAIL_TYPE_NEWSLETTER) {
                $this->syncNewsletterRecipient($entry, NewsletterRecipient::STATUS_FAILED);
            }

            $repaired++;
        }

        return $repaired;
    }

    /**
     * Send a single queue entry.
     *
     * @param MailQueue $entry
     * @throws Exception
     */
    public function sendEntry(MailQueue $entry): void
    {
        // Prevent double-send: set to STATUS_SENDING atomically
        $claimTimestamp = Carbon::now();
        $updated = MailQueue::where('id', $entry->id)
            ->where('status', $entry->status)
            ->update([
                'status' => MailQueue::STATUS_SENDING,
                'updated_at' => $claimTimestamp,
            ]);

        if (!$updated) {
            throw new MailQueueEntryNotClaimableException('Entry already being processed or status changed');
        }

        // Reload after status change. Verschwindet die Zeile in genau diesem
        // Augenblick, darf der Zugriff darauf nicht als Error enden - der
        // Durchlauf soll den Eintrag überspringen, nicht abbrechen.
        $entry = MailQueue::find($entry->id);
        if (!$entry instanceof MailQueue) {
            throw new MailQueueEntryNotClaimableException('Mail queue entry vanished while it was being claimed');
        }

        try {
            // Attempt to send via Mailer
            // Die Dateien liegen nicht in der Queue, sondern am Newsletter: Eine
            // Kopie je Empfängerzeile wären bei 80 Empfängern und einem 3-MB-PDF
            // eine Viertelgigabyte in mail_queue. Deshalb erst hier nachladen.
            $result = $this->mailer->sendHtmlMailDetailed(
                (string) $entry->recipient_email,
                (string) $entry->subject,
                (string) $entry->body_html,
                $this->attachmentsFor($entry),
                $this->logContextFor($entry)
            );

            $success = (bool) ($result['success'] ?? false);
            $isSkipped = (bool) ($result['skipped'] ?? false);

            if ($success && $isSkipped) {
                $entry->update([
                    'status' => MailQueue::STATUS_SKIPPED,
                    'delivery_status' => MailQueue::DELIVERY_STATUS_SKIPPED,
                    'provider_name' => (string) ($result['provider_name'] ?? 'disabled'),
                    'provider_message_id' => null,
                    'accepted_at' => null,
                    'last_attempt_at' => Carbon::now(),
                    'attempts' => $entry->attempts + 1,
                    'error_code' => null,
                    'error_message' => null,
                ]);

                if ($entry->mail_type === MailQueue::MAIL_TYPE_NEWSLETTER) {
                    $this->syncNewsletterRecipient($entry, NewsletterRecipient::STATUS_SENT);
                }

                return;
            }

            if ($success) {
                $now = Carbon::now();

                $entry->update([
                    'status' => MailQueue::STATUS_SENT,
                    'delivery_status' => MailQueue::DELIVERY_STATUS_ACCEPTED,
                    'provider_name' => (string) (
                        $result['provider_name']
                        ?? ($this->mailer->isUsingSmtp() ? 'smtp' : 'sendmail')
                    ),
                    'provider_message_id' => $result['provider_message_id'] ?? null,
                    'sent_at' => $now,
                    'accepted_at' => $now,
                    'last_attempt_at' => $now,
                    'attempts' => $entry->attempts + 1,
                    'error_code' => null,
                    'error_message' => null,
                    // Der Einmal-Link einer Zurücksetzung oder Einladung steht
                    // ausgeschrieben im Mailtext. Zugestellt ist er beim
                    // Empfänger; in der Warteschlange wäre er ab jetzt nur noch
                    // ein zweiter Weg zum Konto, lesbar für jeden, der die
                    // Warteschlange verwalten darf. Empfänger, Betreff, Status
                    // und Fehlertext bleiben für die Fehlersuche stehen.
                    'body_html' => $entry->bodyHoldsSecret() ? null : $entry->body_html,
                ]);

                // Sync to NewsletterRecipient if applicable
                if ($entry->mail_type === MailQueue::MAIL_TYPE_NEWSLETTER) {
                    $this->syncNewsletterRecipient($entry, NewsletterRecipient::STATUS_SENT);
                }

                if ($entry->mail_type === MailQueue::MAIL_TYPE_INVITATION) {
                    $this->recordInvitationSent($entry, $now);
                }
            } else {
                // Soft failure: might be retryable
                $this->handleFailure($entry, 'send_failed', $this->mailer->getLastError() ?? 'Unknown error');
            }
        } catch (Throwable $e) {
            // Auch hier Throwable: Sonst bliebe der Eintrag auf "sending" stehen
            // und wartete eine Viertelstunde auf repairStaleSendingEntries(),
            // statt sofort seinen Fehlschlag und den nächsten Versuch zu bekommen.
            $this->handleFailure($entry, 'exception', $e->getMessage());
        }
    }

    /**
     * Hält am Mitglied fest, dass der Mailserver seine Einladung angenommen hat.
     *
     * Erst hier und nicht beim Einreihen: Eine eingereihte Mail kann scheitern
     * oder bei abgeschaltetem Versand nie hinausgehen. Zugeordnet wird über die
     * Mitglieder-ID im Payload, nicht über die Empfängeradresse - die kann sich
     * seit dem Einreihen geändert haben.
     */
    private function recordInvitationSent(MailQueue $entry, Carbon $sentAt): void
    {
        $userId = (int) (($entry->payload_json ?? [])['user_id'] ?? 0);
        if ($userId <= 0) {
            return;
        }

        // Die Mail ist zu diesem Zeitpunkt schon draußen. Ein Fehler hier darf
        // nicht in die Fehlerbehandlung von sendEntry() durchschlagen: Die
        // zugestellte Mail stünde dann als gescheitert da und ginge beim
        // nächsten Versuch ein zweites Mal hinaus.
        try {
            User::query()->whereKey($userId)->update(['invitation_sent_at' => $sentAt]);
        } catch (Throwable $e) {
            $this->logger->warning('Invitation send time could not be recorded.', [
                'event' => 'invitation.sent_at.record_failed',
                'user_id' => $userId,
                'mail_queue_id' => (int) $entry->id,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Kennungen für die Logzeilen des Mailers: welcher Eintrag, der wievielte Versuch.
     *
     * Die Empfängeradresse ist im Protokoll maskiert. Ohne diese Angaben ließ sich bei
     * mehreren Fehlschlägen nicht sagen, ob dieselbe Mail wiederholt scheiterte oder
     * mehrere verschiedene, und ob danach noch ein Versuch folgt.
     *
     * @return array<string, int|string>
     */
    private function logContextFor(MailQueue $entry): array
    {
        $context = [
            'mail_queue_id' => (int) $entry->id,
            'mail_type' => (string) $entry->mail_type,
            'attempt' => (int) $entry->attempts + 1,
            'max_attempts' => (int) $entry->max_attempts,
        ];

        $newsletterId = ($entry->payload_json ?? [])['newsletter_id'] ?? null;
        if ($newsletterId !== null) {
            $context['newsletter_id'] = (int) $newsletterId;
        }

        return $context;
    }

    /**
     * Die angehängten Dateien einer eingereihten Newsletter-Mail, sonst nichts.
     *
     * @return array<int, array{content: string, name: string, mime: string}>
     */
    private function attachmentsFor(MailQueue $entry): array
    {
        if ($entry->mail_type !== MailQueue::MAIL_TYPE_NEWSLETTER) {
            return [];
        }

        $payload = $entry->payload_json ?? [];
        if (!isset($payload['newsletter_id'])) {
            return [];
        }

        try {
            return $this->attachments->attachedFiles((int) $payload['newsletter_id']);
        } catch (AttachmentContentMissingException $exception) {
            // Lieber nicht senden als mit leerem Anhang: Der Versand scheitert
            // und wird wiederholt. Der Grund steht mit eigenem Event im
            // Protokoll, damit ein Alert ihn vom allgemeinen Versandfehler
            // unterscheiden kann - mit ID, ohne Dateinamen.
            $this->logger->warning('Attachment content missing on disk.', [
                'event' => 'attachment.content.missing',
                'attachment_id' => $exception->attachmentId,
                'mail_queue_id' => (int) $entry->id,
            ]);
            throw $exception;
        }
    }

    /**
     * Handle mail send failure with retry logic.
     *
     * @param MailQueue $entry
     * @param string $errorCode
     * @param string $errorMessage
     */
    private function handleFailure(MailQueue $entry, string $errorCode, string $errorMessage): void
    {
        $entry->update([
            'last_attempt_at' => Carbon::now(),
            'attempts' => $entry->attempts + 1,
            'error_code' => $errorCode,
            'error_message' => substr($errorMessage, 0, 500),
        ]);

        $isRetryable = $this->classifyError($errorCode, $errorMessage);

        if ($isRetryable && $entry->attempts < $entry->max_attempts) {
            // Schedule next retry with exponential backoff
            $backoffSeconds = 60 * pow(2, $entry->attempts - 1); // 60, 120, 240...
            $nextAttemptAt = Carbon::now()->addSeconds($backoffSeconds);

            $entry->update([
                'status' => MailQueue::STATUS_FAILED,
                'is_retryable' => true,
                'next_attempt_at' => $nextAttemptAt,
            ]);
        } else {
            // Dead letter: no more retries
            $entry->update([
                'status' => MailQueue::STATUS_DEAD,
                'is_retryable' => false,
                // Dieselbe Begründung wie beim Erfolg, nur der andere Weg aus
                // der Warteschlange heraus: Ein Eintrag auf `dead` wird nicht
                // mehr zugestellt und braucht seinen Text nicht mehr. Der
                // Einmal-Link darin wäre ab jetzt nur noch ein zweiter Weg zum
                // Konto, lesbar für jeden, der die Warteschlange verwalten darf.
                // Mit dem Text entfällt auch das Wiederholen von Hand -
                // MailQueue::canRetry() verneint für diese Mailarten.
                'body_html' => $entry->bodyHoldsSecret() ? null : $entry->body_html,
            ]);

            // Sync to NewsletterRecipient if applicable
            if ($entry->mail_type === MailQueue::MAIL_TYPE_NEWSLETTER) {
                $this->syncNewsletterRecipient($entry, NewsletterRecipient::STATUS_FAILED);
            }
        }
    }

    /**
     * Classify error as retryable or permanent.
     *
     * Der Fehlercode der Warteschlange ist immer `send_failed` oder `exception`;
     * die Antwort des Servers steckt allein im Meldungstext, so wie PHPMailer sie
     * durchreicht. Ein Muster wie `smtp_5xx` traf darauf nie zu - dauerhaft tote
     * Adressen wurden deshalb bis zum letzten Versuch weiter angeschrieben.
     *
     * Erkannt werden deshalb die tatsächlichen Formen einer SMTP-Antwort: der
     * dreistellige Antwortcode am Anfang der Zeile (RFC 5321) und der erweiterte
     * Statuscode der Klasse 5 (RFC 3463). Eine beliebige Zahl im Fließtext zählt
     * ausdrücklich nicht, sonst bliebe zustellbare Post liegen.
     *
     * @param string $errorCode
     * @param string $errorMessage
     * @return bool
     */
    private function classifyError(string $errorCode, string $errorMessage): bool
    {
        $haystack = $errorCode . ' ' . $errorMessage;

        // Vorübergehende Fehler zuerst: Steht im selben Text ein 4xx-Code, ist die
        // Zustellung nur aufgeschoben.
        if (self::matchesSmtpStatus($haystack, '4')) {
            return true;
        }

        $permanentPatterns = [
            'invalid_email',
            'invalid_config',
        ];

        foreach ($permanentPatterns as $pattern) {
            if (preg_match('/' . $pattern . '/i', $haystack)) {
                return false;
            }
        }

        if (self::matchesSmtpStatus($haystack, '5')) {
            return false;
        }

        // Default: assume retryable for transient issues
        return true;
    }

    /**
     * Trägt der Text einen SMTP-Antwortcode oder erweiterten Statuscode der
     * angegebenen Klasse?
     */
    private static function matchesSmtpStatus(string $text, string $class): bool
    {
        // Erweiterter Statuscode, z. B. "5.1.1" - auch eingeklammert oder am Satzende.
        if (preg_match('/(?<![0-9.])' . $class . '\.\d{1,3}\.\d{1,3}(?![0-9.])/', $text)) {
            return true;
        }

        // Klassischer Antwortcode: dreistellig, am Zeilenanfang oder direkt hinter
        // dem Doppelpunkt, mit dem PHPMailer die Serverantwort anhängt. Eine Zahl
        // mitten im Fließtext ("timed out after 500 ms") zählt dadurch nicht mit.
        return (bool) preg_match(
            '/(?:^|[\r\n]|:[ \t]*|>[ \t]*)' . $class . '[0-9]{2}(?![0-9.])(?=$|[\s\-:,;)\]])/',
            $text
        );
    }

    /**
     * Sync mail queue result to NewsletterRecipient.
     *
     * @param MailQueue $entry
     * @param string $status NewsletterRecipient::STATUS_SENT oder ::STATUS_FAILED
     */
    private function syncNewsletterRecipient(MailQueue $entry, string $status): void
    {
        if ($entry->mail_type !== MailQueue::MAIL_TYPE_NEWSLETTER) {
            return;
        }

        $payload = $entry->payload_json ?? [];
        if (!isset($payload['recipient_id'])) {
            return;
        }

        // Find and update corresponding NewsletterRecipient
        NewsletterRecipient::where('id', $payload['recipient_id'])
            ->update(['status' => $status]);
    }
}
