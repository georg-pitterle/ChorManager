<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Push\PushSender;
use App\Services\Push\PushSendResult;

/**
 * Ein Sender ohne Netz: meldet Erfolg, außer für die vorgegebenen Einträge.
 */
final class FakePushSender implements PushSender
{
    /** @var list<int> */
    public array $sentIds = [];

    /**
     * @param array<int, PushSendResult> $results nach Eintrags-ID
     */
    public function __construct(private readonly array $results)
    {
    }

    public function send(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $this->sentIds[] = (int) $entry->id;
            $out[(int) $entry->id] = $this->results[(int) $entry->id] ?? new PushSendResult(true, false);
        }

        return $out;
    }
}
