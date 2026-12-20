<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Models\Program;
use App\Models\ProgramItem;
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
     * @param list<array{afterIndex: ?int, seconds: int, estimated: bool}> $parts
     */
    private function __construct(
        private readonly array $startTimes,
        private readonly array $estimatedStarts,
        private readonly ?int $firstItemWithoutDuration,
        private readonly int $totalSeconds,
        private readonly int $itemsWithoutDuration,
        private readonly bool $showsStartTimes,
        private readonly array $parts,
        private readonly ?string $endClock,
        private readonly ?int $overrunMinutes
    ) {
    }

    /** Die Zeitleiste eines gespeicherten Programms, mit Termin als Beginn und Ende. */
    public static function forProgram(Program $program): self
    {
        $items = [];
        foreach ($program->items as $item) {
            $items[] = ['type' => (string) $item->type, 'duration' => $item->effectiveDurationSeconds()];
        }
        $event = $program->event;

        return self::build($items, $event?->starts_at, (bool) ($event?->is_all_day ?? false), $event?->ends_at);
    }

    /**
     * @param list<array{type?: string, duration: ?int}> $items
     */
    public static function build(
        array $items,
        ?DateTimeInterface $start,
        bool $allDay,
        ?DateTimeInterface $end = null
    ): self {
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

        $endClock = $showsStartTimes && $base !== null ? self::clock($base, $total) : null;
        $overrun = null;
        if ($endClock !== null && $base !== null && $end !== null) {
            $over = $base->getTimestamp() + $total - $end->getTimestamp();
            $overrun = $over > 0 ? intdiv($over + 59, 60) : null;
        }

        return new self(
            $startTimes,
            $estimated,
            $firstWithout,
            $total,
            $withoutDuration,
            $showsStartTimes,
            self::partsOf($items),
            $endClock,
            $overrun
        );
    }

    /**
     * Jede Pause schließt den Teil davor ab; die Pause selbst zählt in keinen Teil,
     * nur in die Gesamtzeit. Ein Teil ohne Punkte (Pause am Anfang, zwei Pausen
     * hintereinander) entfällt. Ohne Pause gibt es keine Teile.
     *
     * @param list<array{type?: string, duration: ?int}> $items
     * @return list<array{afterIndex: ?int, seconds: int, estimated: bool}>
     */
    private static function partsOf(array $items): array
    {
        $parts = [];
        $seconds = 0;
        $estimated = false;
        $count = 0;
        $hasBreak = false;

        foreach ($items as $index => $item) {
            if (($item['type'] ?? '') === ProgramItem::TYPE_BREAK) {
                $hasBreak = true;
                if ($count > 0) {
                    $parts[] = ['afterIndex' => $index, 'seconds' => $seconds, 'estimated' => $estimated];
                }
                $seconds = 0;
                $estimated = false;
                $count = 0;
                continue;
            }

            $count++;
            if ($item['duration'] === null) {
                $estimated = true;
            } else {
                $seconds += $item['duration'];
            }
        }

        if ($hasBreak && $count > 0) {
            $parts[] = ['afterIndex' => null, 'seconds' => $seconds, 'estimated' => $estimated];
        }

        return $parts;
    }

    /** @return list<array{afterIndex: ?int, seconds: int, estimated: bool}> */
    public function parts(): array
    {
        return $this->parts;
    }

    /** Uhrzeit des Programmendes; null ohne Uhrzeiten (kein Beginn, ganztägig). */
    public function endClock(): ?string
    {
        return $this->endClock;
    }

    /** Angefangene Minuten nach dem Terminende, null wenn das Programm hineinpasst. */
    public function overrunMinutes(): ?int
    {
        return $this->overrunMinutes;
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
