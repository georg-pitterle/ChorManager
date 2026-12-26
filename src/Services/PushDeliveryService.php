<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PushQueueEntry;
use App\Models\PushSubscription;
use App\Services\Push\PushSender;
use App\Services\Push\PushSendResult;
use Carbon\Carbon;
use Psr\Log\LoggerInterface;

/**
 * Arbeitet die Push-Warteschlange ab - im Takt des Mail-Workers.
 *
 * Nach dem Vorbild der Mail-Warteschlange: Jede Zeile wird per bedingtem
 * Update beansprucht, damit zwei Durchläufe nicht dasselbe senden; Fehler
 * werden mit wachsendem Abstand wiederholt, nach `max_attempts` aufgegeben.
 */
class PushDeliveryService
{
    /** Hängt eine Zeile so lange in "sending", gilt der Durchlauf als abgebrochen. */
    private const STALE_SENDING_MINUTES = 15;

    public function __construct(
        private readonly PushSender $sender,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @return array{sent: int, failed: int, dead: int, gone: int}
     */
    public function processDueEntries(int $batchSize = 100): array
    {
        $stats = ['sent' => 0, 'failed' => 0, 'dead' => 0, 'gone' => 0];
        $now = Carbon::now();

        $this->repairStaleSending($now);

        $candidates = PushQueueEntry::query()
            ->whereIn('status', [PushQueueEntry::STATUS_PENDING, PushQueueEntry::STATUS_FAILED])
            ->where(static function ($query) use ($now): void {
                $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now);
            })
            ->orderBy('id')
            ->limit($batchSize)
            ->get();

        $claimed = [];
        foreach ($candidates as $entry) {
            $won = PushQueueEntry::query()
                ->whereKey($entry->id)
                ->where('status', $entry->status)
                ->update(['status' => PushQueueEntry::STATUS_SENDING, 'updated_at' => $now]);

            if ($won === 1) {
                $claimed[] = $entry;
            }
        }

        if ($claimed === []) {
            return $stats;
        }

        $claimedIds = array_map(static fn (PushQueueEntry $entry): int => (int) $entry->id, $claimed);
        $entries = PushQueueEntry::query()->with('subscription')->whereIn('id', $claimedIds)->orderBy('id')
            ->get()->values()->all();

        try {
            $results = $this->sender->send($entries);
        } catch (\Throwable $e) {
            // Scheitert der Versand als Ganzes (Bibliothek, Netz), zählt das
            // für jede Zeile als ein Fehlversuch.
            $this->logger->error('Push delivery failed.', ['event' => 'push.delivery_failed', 'exception' => $e]);
            $results = [];
            foreach ($entries as $entry) {
                $results[(int) $entry->id] = new PushSendResult(false, false, mb_substr($e->getMessage(), 0, 500));
            }
        }

        foreach ($entries as $entry) {
            $result = $results[(int) $entry->id] ?? new PushSendResult(false, false, 'no result');
            $stats[$this->apply($entry, $result)]++;
        }

        $this->logger->info('Push queue processed.', ['event' => 'push.queue_processed'] + $stats);

        return $stats;
    }

    /**
     * Löscht abgeschlossene Zeilen (zugestellt oder aufgegeben), die älter als
     * `$days` Tage sind.
     */
    public function pruneFinished(int $days): int
    {
        return PushQueueEntry::query()
            ->whereIn('status', [PushQueueEntry::STATUS_SENT, PushQueueEntry::STATUS_DEAD])
            ->where('updated_at', '<', Carbon::now()->subDays($days))
            ->delete();
    }

    /**
     * @return 'sent'|'failed'|'dead'|'gone'
     */
    private function apply(PushQueueEntry $entry, PushSendResult $result): string
    {
        $now = Carbon::now();

        if ($result->success) {
            $entry->update(['status' => PushQueueEntry::STATUS_SENT, 'sent_at' => $now, 'last_error' => null]);
            PushSubscription::query()->whereKey($entry->push_subscription_id)->update(['last_success_at' => $now]);

            return 'sent';
        }

        if ($result->subscriptionGone) {
            // Das Gerät gibt es beim Push-Dienst nicht mehr; seine Zeilen fallen
            // per Fremdschlüssel mit.
            PushSubscription::query()->whereKey($entry->push_subscription_id)->delete();
            $this->logger->info('Push subscription removed after gone response.', [
                'event' => 'push.subscription_gone',
                'push_subscription_id' => (int) $entry->push_subscription_id,
            ]);

            return 'gone';
        }

        $attempts = (int) $entry->attempts + 1;
        $isDead = $attempts >= (int) $entry->max_attempts;

        $entry->update([
            'status' => $isDead ? PushQueueEntry::STATUS_DEAD : PushQueueEntry::STATUS_FAILED,
            'attempts' => $attempts,
            // Wie bei der Mail: 60, 120, 240 Sekunden.
            'next_attempt_at' => $isDead ? null : $now->copy()->addSeconds(60 * (2 ** ($attempts - 1))),
            'last_error' => $result->error !== null ? mb_substr($result->error, 0, 500) : null,
        ]);

        return $isDead ? 'dead' : 'failed';
    }

    /**
     * Holt Zeilen zurück, die seit einer Viertelstunde auf "sending" stehen -
     * der Versand ist dann mitten im Lauf abgebrochen (Worker gestorben, Netz
     * weg), und ohne diesen Schritt bliebe die Nachricht für immer liegen.
     *
     * Der hängende Versuch zählt mit, wie beim Wächter der Mail-Warteschlange
     * (`MailDeliveryService::repairStaleSendingEntries()`). Ohne das Zählen
     * liefe eine Zeile, deren Versand jedes Mal abbricht, alle 15 Minuten
     * endlos weiter: `max_attempts` wäre nie erreicht, der Endzustand nie
     * erreichbar - und weil `pruneFinished()` nur zugestellte und aufgegebene
     * Zeilen abräumt, bliebe sie auch dauerhaft in der Tabelle stehen.
     */
    private function repairStaleSending(Carbon $now): void
    {
        $threshold = $now->copy()->subMinutes(self::STALE_SENDING_MINUTES);

        $stale = PushQueueEntry::query()
            ->where('status', PushQueueEntry::STATUS_SENDING)
            ->where('updated_at', '<=', $threshold)
            ->get();

        $recovered = 0;

        foreach ($stale as $entry) {
            $attempts = (int) $entry->attempts + 1;
            $isDead = $attempts >= (int) $entry->max_attempts;

            // Dieselben Bedingungen noch einmal im UPDATE: Hat ein paralleler
            // Durchlauf die Zeile inzwischen weitergebracht, bleibt sie seine.
            $affected = PushQueueEntry::query()
                ->whereKey($entry->id)
                ->where('status', PushQueueEntry::STATUS_SENDING)
                ->where('updated_at', '<=', $threshold)
                ->update([
                    'status' => $isDead ? PushQueueEntry::STATUS_DEAD : PushQueueEntry::STATUS_FAILED,
                    'attempts' => $attempts,
                    'next_attempt_at' => $isDead ? null : $now,
                    'last_error' => sprintf(
                        'Watchdog recovered stale sending entry after %d minutes.',
                        self::STALE_SENDING_MINUTES
                    ),
                    'updated_at' => $now,
                ]);

            $recovered += $affected === 1 ? 1 : 0;
        }

        if ($recovered > 0) {
            $this->logger->warning('Push queue recovered stale sending entries.', [
                'event' => 'push.stale_recovered',
                'recovered_count' => $recovered,
            ]);
        }
    }
}
