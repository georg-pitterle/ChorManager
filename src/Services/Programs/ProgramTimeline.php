<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Models\Program;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Beginnzeiten und Gesamtdauer eines Programms, ohne Datenbank.
 *
 * Die Beginnzeit eines Punkts ist der Terminbeginn plus die Dauern davor, auf
 * die Minute gerundet. Ein Punkt ohne Dauer zählt mit null Minuten; jede
 * Uhrzeit danach ist deshalb nur geschätzt und wird so gekennzeichnet.
 */
final class ProgramTimeline
{
    /**
     * @param list<?string> $startTimes
     * @param list<bool> $estimatedStarts
     */
    private function __construct(
        private readonly array $startTimes,
        private readonly array $estimatedStarts,
        private readonly ?int $firstItemWithoutDuration,
        private readonly int $totalSeconds,
        private readonly int $itemsWithoutDuration,
        private readonly bool $showsStartTimes
    ) {
    }

    /** Die Zeitleiste eines gespeicherten Programms, mit Termin als Beginn. */
    public static function forProgram(Program $program): self
    {
        $items = [];
        foreach ($program->items as $item) {
            $items[] = ['duration' => $item->effectiveDurationSeconds()];
        }
        $event = $program->event;

        return self::build($items, $event?->starts_at, (bool) ($event?->is_all_day ?? false));
    }

    /**
     * @param list<array{duration: ?int}> $items
     */
    public static function build(array $items, ?DateTimeInterface $start, bool $allDay): self
    {
        $showsStartTimes = $start !== null && !$allDay;
        $base = $start === null ? null : DateTimeImmutable::createFromInterface($start);

        $startTimes = [];
        $estimated = [];
        $firstWithout = null;
        $total = 0;
        $withoutDuration = 0;

        foreach ($items as $index => $item) {
            $startTimes[] = $showsStartTimes && $base !== null ? self::clock($base, $total) : null;
            $estimated[] = $showsStartTimes && $firstWithout !== null;

            $duration = $item['duration'];
            if ($duration === null) {
                $withoutDuration++;
                $firstWithout ??= $index;
                continue;
            }

            $total += $duration;
        }

        return new self($startTimes, $estimated, $firstWithout, $total, $withoutDuration, $showsStartTimes);
    }

    /** @return list<?string> */
    public function startTimes(): array
    {
        return $this->startTimes;
    }

    /**
     * Je Punkt: Steht vor ihm ein Punkt ohne Dauer, ist seine Uhrzeit nur geschätzt.
     *
     * @return list<bool>
     */
    public function estimatedStarts(): array
    {
        return $this->estimatedStarts;
    }

    /** Index des ersten Punkts ohne Dauer, null wenn alle eine haben. */
    public function firstItemWithoutDuration(): ?int
    {
        return $this->firstItemWithoutDuration;
    }

    public function totalSeconds(): int
    {
        return $this->totalSeconds;
    }

    public function itemsWithoutDuration(): int
    {
        return $this->itemsWithoutDuration;
    }

    public function showsStartTimes(): bool
    {
        return $this->showsStartTimes;
    }

    private static function clock(DateTimeImmutable $base, int $elapsedSeconds): string
    {
        $minutes = intdiv($elapsedSeconds + 30, 60);

        return $base->add(new DateInterval('PT' . $minutes . 'M'))->format('H:i');
    }
}
