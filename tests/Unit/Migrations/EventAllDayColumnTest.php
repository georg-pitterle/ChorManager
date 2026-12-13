<?php

declare(strict_types=1);

namespace Tests\Unit\Migrations;

use App\Models\Event;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Ganztägige Termine ("Blocker") tragen ein eigenes Kennzeichen, damit die
 * Anzeige statt 00:00–23:59 "ganztägig" schreiben kann. Bestehende Termine
 * haben Uhrzeiten - der Standard ist deshalb "nicht ganztägig".
 */
final class EventAllDayColumnTest extends TestCase
{
    private const TITLE = 'Ganztägig-Spaltentest';

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
    }

    protected function tearDown(): void
    {
        Event::query()->where('title', self::TITLE)->delete();
        parent::tearDown();
    }

    public function testNewEventIsNotAllDayByDefault(): void
    {
        $event = Event::create([
            'title' => self::TITLE,
            'starts_at' => '2027-03-14 19:00:00',
            'ends_at' => '2027-03-14 21:00:00',
        ]);

        $this->assertFalse($event->fresh()->is_all_day);
    }

    public function testAllDayFlagIsStoredAsBoolean(): void
    {
        $event = Event::create([
            'title' => self::TITLE,
            'starts_at' => '2027-03-14 00:00:00',
            'ends_at' => '2027-03-14 23:59:59',
            'is_all_day' => true,
        ]);

        $this->assertTrue($event->fresh()->is_all_day);
    }

    /**
     * Templates lesen die Zeitangabe vom Termin selbst - so braucht keine der
     * vielen Twig-Umgebungen (Seite, Mail, Tests) einen eigenen Filter.
     */
    public function testEventExposesScheduleLabels(): void
    {
        $event = new Event([
            'starts_at' => '2027-03-11 00:00:00',
            'ends_at' => '2027-03-14 23:59:59',
            'is_all_day' => true,
        ]);

        $this->assertSame('ganztägig bis So 14.03.', $event->time_label);
        $this->assertSame('Do 11.03.2027, ganztägig bis So 14.03.', $event->when_label);
    }
}
