<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use App\Services\CalendarFeedService;
use App\Services\NameFormatterService;
use App\Util\PasswordHasher;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Ganztägige Termine kommen im Kalender-Abo als Tage an (oben in der
 * Tagesleiste), nicht als Block von 00:00 bis 23:59. Mehrtägige Termine mit
 * Uhrzeit behalten ihre Zeitzone.
 */
final class CalendarFeedAllDayFeatureTest extends TestCase
{
    use AudienceFixtures;

    private const BASE_URL = 'https://chor.example';

    private CalendarFeedService $service;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->service = new CalendarFeedService(new NameFormatterService());
        $this->user = User::create([
            'email' => 'abo.' . bin2hex(random_bytes(6)) . '@example.test',
            'password' => PasswordHasher::hash('irrelevant'),
            'first_name' => 'Gabi',
            'last_name' => 'Ganztag',
            'is_active' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAllDayEventUsesDateValues(): void
    {
        $event = $this->openToEveryone(Event::create([
            'title' => 'Konzertreise',
            'starts_at' => '2027-03-14 00:00:00',
            'ends_at' => '2027-03-16 23:59:59',
            'is_all_day' => true,
        ]));

        $block = $this->veventOf($event);

        $this->assertStringContainsString("DTSTART;VALUE=DATE:20270314\r\n", $block);
        $this->assertStringContainsString("DTEND;VALUE=DATE:20270317\r\n", $block);
        $this->assertStringNotContainsString('DTSTART;TZID=', $block);
    }

    public function testTimedMultiDayEventKeepsTimezone(): void
    {
        $event = $this->openToEveryone(Event::create([
            'title' => 'Probenwochenende',
            'starts_at' => '2027-03-12 18:00:00',
            'ends_at' => '2027-03-14 14:00:00',
        ]));

        $block = $this->veventOf($event);

        $this->assertMatchesRegularExpression('/DTSTART;TZID=[^:]+:20270312T180000/', $block);
        $this->assertMatchesRegularExpression('/DTEND;TZID=[^:]+:20270314T140000/', $block);
    }

    private function veventOf(Event $event): string
    {
        $ics = $this->service->buildEventCalendar($this->user, self::BASE_URL);
        $start = strpos($ics, 'UID:event-' . $event->id . '@');
        $this->assertNotFalse($start, 'Der Termin fehlt im Abo.');

        return substr($ics, $start, (int) strpos($ics, 'END:VEVENT', $start) - $start);
    }
}
