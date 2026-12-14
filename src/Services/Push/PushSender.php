<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Models\PushQueueEntry;

/**
 * Stellt Push-Nachrichten bei den Push-Diensten zu.
 *
 * Eine eigene Schnittstelle, damit Versandlogik und Tests ohne Netz und ohne
 * Bibliothek auskommen; die echte Zustellung macht `WebPushSender`.
 */
interface PushSender
{
    /**
     * @param list<PushQueueEntry> $entries mit geladener `subscription`
     * @return array<int, PushSendResult> nach Eintrags-ID
     */
    public function send(array $entries): array;
}
