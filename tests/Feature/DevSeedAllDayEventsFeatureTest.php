<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventType;
use App\Services\DevSeedService;
use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Unit\Bootstrap;

/**
 * Der Seed zeigt die drei Formen, für die ganz- und mehrtägige Termine gebaut
 * wurden: einen Blocker ohne Uhrzeit, ein Probenwochenende mit Uhrzeiten und
 * eine ganztägige Konzertreise - alle in der Zukunft, damit sie in Liste und
 * Plan auftauchen.
 */
final class DevSeedAllDayEventsFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (Capsule::connection()->transactionLevel() > 0) {
            Capsule::connection()->rollBack();
        }
        parent::tearDown();
    }

    public function testSeedCreatesBlockerRehearsalWeekendAndConcertTrip(): void
    {
        $types = [];
        foreach (['Probe', 'Auftritt'] as $name) {
            $types[$name] = EventType::firstOrCreate(['name' => $name], ['color' => 'primary']);
        }
        $before = (int) Event::max('id');

        $reflection = new ReflectionClass(DevSeedService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('report')->setValue($service, ['counts' => ['events' => 0], 'warnings' => []]);
        $reflection->getMethod('seedAllDayAndMultiDayEvents')
            ->invoke($service, $types, new DateTimeImmutable('2027-03-03'));

        $events = Event::where('id', '>', $before)->orderBy('starts_at')->get()->keyBy('title');
        $this->assertCount(3, $events);

        $blocker = $events['Konzert in der Pfarrkirche (Uhrzeit folgt)'];
        $this->assertTrue($blocker->is_all_day);
        $this->assertSame($blocker->starts_at->format('Y-m-d'), $blocker->ends_at->format('Y-m-d'));

        $weekend = $events['Probenwochenende'];
        $this->assertFalse($weekend->is_all_day);
        $this->assertSame('Fri 18:00', $weekend->starts_at->format('D H:i'));
        $this->assertSame('Sun 14:00', $weekend->ends_at->format('D H:i'));

        $trip = $events['Konzertreise'];
        $this->assertTrue($trip->is_all_day);
        $this->assertSame('Thu', $trip->starts_at->format('D'));
        $this->assertSame('Sun', $trip->ends_at->format('D'));

        foreach ($events as $event) {
            $this->assertGreaterThan(new DateTimeImmutable('2027-03-03'), $event->starts_at);
        }
    }
}
