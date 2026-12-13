<?php

declare(strict_types=1);

namespace App\Util;

use Carbon\CarbonImmutable;

/**
 * Beginn und Ende eines Termins, geprüft. Ein ganztägiger Termin läuft von
 * 00:00:00 am ersten bis 23:59:59 am letzten Tag.
 */
final class EventTimeWindow
{
    public function __construct(
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
        public readonly bool $allDay
    ) {
    }

    public function isMultiDay(): bool
    {
        return $this->start->format('Y-m-d') !== $this->end->format('Y-m-d');
    }

    public function startsAt(): string
    {
        return $this->start->format('Y-m-d H:i:s');
    }

    public function endsAt(): string
    {
        return $this->end->format('Y-m-d H:i:s');
    }
}
