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
 * die Minute gerundet. Ab dem ersten Punkt ohne Dauer ist jede weitere Uhrzeit
 * geraten und wird deshalb nicht angezeigt (null).
 */
final class ProgramTimeline
{
    /**
     * @param list<?string> $startTimes
     */
    private function __construct(
        private readonly array $startTimes,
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
        $elapsed = 0;
        $known = $showsStartTimes;
        $total = 0;
        $withoutDuration = 0;

        foreach ($items as $item) {
            $startTimes[] = $known && $base !== null ? self::clock($base, $elapsed) : null;

            $duration = $item['duration'];
            if ($duration === null) {
                $withoutDuration++;
                $known = false;
                continue;
            }

            $elapsed += $duration;
            $total += $duration;
        }

        return new self($startTimes, $total, $withoutDuration, $showsStartTimes);
    }

    /** @return list<?string> */
    public function startTimes(): array
    {
        return $this->startTimes;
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
