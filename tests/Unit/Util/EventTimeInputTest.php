<?php

declare(strict_types=1);

namespace Tests\Unit\Util;

use App\Util\EventTimeInput;
use App\Util\InvalidEventTimeException;
use PHPUnit\Framework\TestCase;

/**
 * Datum und Uhrzeit eines Termins, wie Anlegen und Bearbeiten sie lesen:
 * eintägig mit Uhrzeit, mehrtägig (Probenwochenende) und ganztägig (Blocker,
 * dessen Uhrzeit noch nicht feststeht).
 */
final class EventTimeInputTest extends TestCase
{
    public function testSingleDayWithTimes(): void
    {
        $window = EventTimeInput::parse('2027-03-14', '', '18:00', '21:00', false);

        $this->assertSame('2027-03-14 18:00:00', $window->startsAt());
        $this->assertSame('2027-03-14 21:00:00', $window->endsAt());
        $this->assertFalse($window->isMultiDay());
        $this->assertFalse($window->allDay);
    }

    public function testMultiDayEndTimeMayBeEarlierThanStartTime(): void
    {
        $window = EventTimeInput::parse('2027-03-12', '2027-03-14', '18:00', '14:00', false);

        $this->assertSame('2027-03-12 18:00:00', $window->startsAt());
        $this->assertSame('2027-03-14 14:00:00', $window->endsAt());
        $this->assertTrue($window->isMultiDay());
    }

    public function testAllDayIgnoresTimesAndSpansWholeDays(): void
    {
        $window = EventTimeInput::parse('2027-03-14', '2027-03-16', '', '', true);

        $this->assertSame('2027-03-14 00:00:00', $window->startsAt());
        $this->assertSame('2027-03-16 23:59:59', $window->endsAt());
        $this->assertTrue($window->allDay);
        $this->assertTrue($window->isMultiDay());
    }

    public function testAllDaySingleDay(): void
    {
        $window = EventTimeInput::parse('2027-03-14', '', '09:00', '08:00', true);

        $this->assertSame('2027-03-14 00:00:00', $window->startsAt());
        $this->assertSame('2027-03-14 23:59:59', $window->endsAt());
        $this->assertFalse($window->isMultiDay());
    }

    public function testMissingTimesRejectedUnlessAllDay(): void
    {
        $this->assertRejected('Datum, Startzeit und Endzeit sind Pflichtfelder.', '2027-03-14', '', '', '', false);
    }

    public function testAllDayStillNeedsStartDate(): void
    {
        $this->assertRejected('Datum ist ein Pflichtfeld.', '', '', '', '', true);
    }

    public function testEndDateBeforeStartDateRejected(): void
    {
        $this->assertRejected(
            'Das Enddatum darf nicht vor dem Startdatum liegen.',
            '2027-03-14',
            '2027-03-13',
            '18:00',
            '21:00',
            false
        );
    }

    public function testSpanLongerThan31DaysRejected(): void
    {
        $this->assertRejected('Ein Termin darf höchstens 31 Tage dauern.', '2027-03-01', '2027-04-01', '', '', true);

        $window = EventTimeInput::parse('2027-03-01', '2027-03-31', '', '', true);
        $this->assertSame('2027-03-31 23:59:59', $window->endsAt());
    }

    public function testSameDayEndNotAfterStartRejected(): void
    {
        $this->assertRejected('Endzeit muss nach der Startzeit liegen.', '2027-03-14', '', '21:00', '19:00', false);
    }

    public function testUnreadableDateRejected(): void
    {
        $this->assertRejected('Ungültiges Datum oder Zeitformat.', '14.03.2027', '', '18:00', '21:00', false);
        $this->assertRejected('Ungültiges Datum oder Zeitformat.', '2027-02-30', '', '18:00', '21:00', false);
        $this->assertRejected('Ungültiges Datum oder Zeitformat.', '2027-03-14', '', '25:00', '26:00', false);
    }

    private function assertRejected(
        string $message,
        string $startDate,
        string $endDate,
        string $startTime,
        string $endTime,
        bool $allDay
    ): void {
        try {
            EventTimeInput::parse($startDate, $endDate, $startTime, $endTime, $allDay);
        } catch (InvalidEventTimeException $exception) {
            $this->assertSame($message, $exception->getMessage());
            return;
        }

        $this->fail('Erwartet war die Ablehnung: ' . $message);
    }
}
