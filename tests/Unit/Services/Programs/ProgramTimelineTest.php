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
    /**
     * Teile zwischen den Pausen und das Ende gegen das Terminende. Derselbe
     * Fallkatalog prüft program-planner.js (tests/js/program-planner.test.mjs):
     * Der Browser rechnet nach jeder Änderung selbst und muss zum Server passen.
     *
     * @param array<string, mixed> $case
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sharedCases')]
    public function testTheSharedCasesMatch(array $case): void
    {
        $day = '2027-03-14 ';
        $timeline = ProgramTimeline::build(
            $case['items'],
            $case['start'] === null ? null : new DateTimeImmutable($day . $case['start'] . ':00'),
            $case['allDay'],
            $case['end'] === null ? null : new DateTimeImmutable($day . $case['end'] . ':00')
        );

        $this->assertSame($case['parts'], $timeline->parts(), $case['name']);
        $this->assertSame($case['endClock'], $timeline->endClock(), $case['name']);
        $this->assertSame($case['overrunMinutes'], $timeline->overrunMinutes(), $case['name']);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function sharedCases(): iterable
    {
        $json = (string) file_get_contents(dirname(__DIR__, 4) . '/tests/Fixtures/program-timeline-cases.json');
        foreach (json_decode($json, true, 512, JSON_THROW_ON_ERROR) as $case) {
            yield $case['name'] => [$case];
        }
    }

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
