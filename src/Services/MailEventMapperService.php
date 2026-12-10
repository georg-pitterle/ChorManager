<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MailDeliveryEvent;
use App\Models\MailQueue;
use InvalidArgumentException;

final class MailEventMapperService
{
    public function mapEvent(array $event): void
    {
        $idempotencyKey = trim((string) ($event['idempotency_key'] ?? ''));
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('Missing idempotency_key.');
        }

        $eventData = $event;
        $eventData['idempotency_key'] = $idempotencyKey;

        $deliveryEvent = MailDeliveryEvent::query()->firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            $eventData
        );

        // Reconcile queue state from the persisted event row so duplicate deliveries
        // can still repair missed queue updates without creating duplicate event rows.
        $mailQueueId = (int) ($deliveryEvent->mail_queue_id ?? 0);
        if ($mailQueueId <= 0) {
            return;
        }

        $queue = MailQueue::query()->find($mailQueueId);
        if (!$queue instanceof MailQueue) {
            return;
        }

        $normalizedType = (string) ($deliveryEvent->event_type_normalized ?? '');
        $occurredAt = $deliveryEvent->occurred_at;

        $baseUpdate = [
            'last_event_type' => $normalizedType,
            'last_event_at' => $occurredAt,
        ];

        // Verglichen wird gegen `MailQueue::DELIVERY_STATUS_*`, nicht gegen
        // eigene Zeichenketten: Der normalisierte Ereignistyp und der
        // Zustellstand teilen ihr Vokabular, und bis zur Nacharbeit zu Lauf 100
        // stand es hier links ausgeschrieben und rechts benannt. Ein Vertipper
        // links hätte den Zweig nie genommen - die Mail bliebe ohne Fehler und
        // ohne Hinweis auf `accepted` stehen.
        if ($normalizedType === MailQueue::DELIVERY_STATUS_DELIVERED) {
            $queue->update($baseUpdate + [
                'delivery_status' => MailQueue::DELIVERY_STATUS_DELIVERED,
                'delivered_at' => $occurredAt,
            ]);

            return;
        }

        if ($normalizedType === MailQueue::DELIVERY_STATUS_BOUNCED) {
            $queue->update($baseUpdate + [
                'delivery_status' => MailQueue::DELIVERY_STATUS_BOUNCED,
                'bounced_at' => $occurredAt,
            ]);

            return;
        }

        if ($normalizedType === MailQueue::DELIVERY_STATUS_COMPLAINED) {
            $queue->update($baseUpdate + [
                'delivery_status' => MailQueue::DELIVERY_STATUS_COMPLAINED,
                'complained_at' => $occurredAt,
            ]);
        }
    }
}
