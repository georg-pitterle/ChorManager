<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Programs;

use App\Services\Programs\ProgramTimeline;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Beginnzeiten und Gesamtdauer eines Programms.
 *
 * Nach dem ersten Punkt ohne Dauer wird weitergerechnet, als dauerte er null
 * Minuten; diese Uhrzeiten gelten als geschätzt. Die Summe nennt, wie viele
 * Punkte ohne Dauer sind.
 */
final class ProgramTimelineTest extends TestCase
{
    public function testStartTimesAddUpFromTheEventStart(): void
    {
        $timeline = ProgramTimeline::build(
            [['duration' => 210], ['duration' => 120], ['duration' => null], ['duration' => 1200]],
            new DateTimeImmutable('2027-03-14 19:30:00'),
            false
        );

        $this->assertTrue($timeline->showsStartTimes());
        $this->assertSame(['19:30', '19:34', '19:36', '19:36'], $timeline->startTimes());
        $this->assertSame([false, false, false, true], $timeline->estimatedStarts());
        $this->assertSame(1530, $timeline->totalSeconds());
        $this->assertSame(1, $timeline->itemsWithoutDuration());
        $this->assertSame(2, $timeline->firstItemWithoutDuration());
    }

    public function testAnAllDayEventShowsNoStartTimes(): void
    {
        $timeline = ProgramTimeline::build(
            [['duration' => 210], ['duration' => 120]],
            new DateTimeImmutable('2027-03-14 00:00:00'),
            true
        );

        $this->assertFalse($timeline->showsStartTimes());
        $this->assertSame([null, null], $timeline->startTimes());
        $this->assertSame([false, false], $timeline->estimatedStarts());
        $this->assertSame(330, $timeline->totalSeconds());
    }

    public function testWithoutAStartThereAreNoStartTimes(): void
    {
        $timeline = ProgramTimeline::build([['duration' => 60]], null, false);

        $this->assertFalse($timeline->showsStartTimes());
        $this->assertSame([null], $timeline->startTimes());
    }

    public function testAnEmptyProgramTakesNoTime(): void
    {
        $timeline = ProgramTimeline::build([], new DateTimeImmutable('2027-03-14 19:30:00'), false);

        $this->assertSame([], $timeline->startTimes());
        $this->assertSame(0, $timeline->totalSeconds());
        $this->assertSame(0, $timeline->itemsWithoutDuration());
        $this->assertNull($timeline->firstItemWithoutDuration());
    }

    public function testTheFirstItemWithoutDurationStillGetsItsStart(): void
    {
        $timeline = ProgramTimeline::build(
            [['duration' => null], ['duration' => 60]],
            new DateTimeImmutable('2027-03-14 19:30:00'),
            false
        );

        $this->assertSame(['19:30', '19:30'], $timeline->startTimes());
        $this->assertSame([false, true], $timeline->estimatedStarts());
        $this->assertSame(0, $timeline->firstItemWithoutDuration());
        $this->assertSame(60, $timeline->totalSeconds());
        $this->assertSame(1, $timeline->itemsWithoutDuration());
    }
}
