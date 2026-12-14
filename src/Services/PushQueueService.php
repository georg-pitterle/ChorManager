<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PushQueueEntry;
use App\Models\PushSubscription;
use App\Services\Notifications\InAppMessage;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * Reiht Push-Nachrichten ein, eine Zeile je Gerät.
 *
 * Der Inhalt ist der des Glocken-Eintrags: Titel, eine Zeile Text und der
 * Link, den ein Klick auf die Nachricht öffnet. Der `tag` fasst Nachrichten
 * zum selben Anlass und Objekt zusammen - auf dem Gerät ersetzt eine neuere
 * die ältere, statt sich daneben zu stapeln.
 */
class PushQueueService
{
    /**
     * @param list<int> $userIds
     * @return int Zahl der eingereihten Zeilen
     */
    public function enqueueForUsers(string $type, InAppMessage $message, array $userIds): int
    {
        if ($userIds === []) {
            return 0;
        }

        $subscriptionIds = PushSubscription::query()
            ->whereIn('user_id', $userIds)
            ->pluck('id')
            ->all();

        if ($subscriptionIds === []) {
            return 0;
        }

        $payload = json_encode([
            'title' => $message->title,
            'body' => $message->body,
            'url' => $message->link,
            'tag' => $type . ':' . ($message->entityType ?? '') . ':' . ($message->entityId ?? ''),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $now = Carbon::now();
        $rows = array_map(static fn ($subscriptionId): array => [
            'push_subscription_id' => (int) $subscriptionId,
            'notification_type' => $type,
            'payload' => $payload,
            'status' => PushQueueEntry::STATUS_PENDING,
            'attempts' => 0,
            'max_attempts' => 3,
            'next_attempt_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], $subscriptionIds);

        // Ein Insert für alle Geräte: Bei einem Chortermin sind das schnell
        // hundert Zeilen.
        Capsule::table('push_queue')->insert($rows);

        return count($rows);
    }
}
