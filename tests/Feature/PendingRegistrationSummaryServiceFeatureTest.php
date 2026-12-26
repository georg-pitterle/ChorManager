<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\User;
use App\Models\VoiceGroup;
use App\Services\PendingRegistrationSummaryService;
use App\Util\PasswordHasher;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Die Kennzahl "offene Anmeldungen" auf dem Dashboard.
 *
 * Die Klasse baute sich bis zur Antwort auf Lauf 116 ihre eigene Capsule - eine
 * zweite PDO-Verbindung auf dieselbe Testdatenbank, neben der von
 * Tests\Unit\Bootstrap. Ihre Fremdschlüssel-Prüfung beim Einfügen in
 * `user_voice_groups` wartete damit auf Sperren, die die andere Verbindung in
 * ihrer offenen Transaktion hielt, und lief nach 50 Sekunden in "Lock wait
 * timeout exceeded". Rot wurde sie nur im parallelen Lauf und nur manchmal: Es
 * hängt daran, welche Testklassen paratest in denselben Prozess legt, und das
 * verschiebt sich mit jeder neuen Testdatei.
 *
 * Sie nimmt deshalb dieselbe Verbindung wie jede andere Feature-Testklasse. Die
 * eigene Capsule brachte nichts, was Bootstrap nicht auch liefert - im
 * Gegenteil: Ihr fehlten dessen Verbindungsoptionen, die MySQL-Sitzung stand
 * damit auf der Systemzeitzone statt auf der App-Zeitzone.
 */
class PendingRegistrationSummaryServiceFeatureTest extends TestCase
{
    use AudienceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Bootstrap::getCapsule()?->connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = Bootstrap::getCapsule()?->connection();
        if ($connection !== null && $connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        parent::tearDown();
    }

    private function createUserInVoiceGroup(): array
    {
        $group = VoiceGroup::create(['name' => 'Pending-Reg-Scope']);
        $user = User::create([
            'first_name' => 'Pending',
            'last_name' => 'Anmelder',
            'email' => 'pending-reg@example.test',
            'password' => PasswordHasher::hash('test123'),
            'is_active' => true,
        ]);
        Bootstrap::getCapsule()?->table('user_voice_groups')->insert([
            'user_id' => $user->id,
            'voice_group_id' => $group->id,
        ]);

        return [$user, $group];
    }

    private function createOpenRegistrationEvent(VoiceGroup $group): Event
    {
        $event = Event::create([
            'title' => 'Offene Anmeldung ' . uniqid(),
            'starts_at' => Carbon::now()->addDays(10)->setTime(19, 0),
            'ends_at' => Carbon::now()->addDays(10)->setTime(21, 0),
            'registration_enabled' => true,
            'registration_deadline' => Carbon::now()->addDays(9),
        ]);
        $this->giveAudience('event_id', (int) $event->id, ['voice_group' => [(int) $group->id]]);

        return $event;
    }

    public function testSummaryCountsPendingYesNoAsDeltaOverBaseline(): void
    {
        [$user, $group] = $this->createUserInVoiceGroup();
        $service = new PendingRegistrationSummaryService();

        $baseline = $service->forUser((int) $user->id)
            ?? ['total' => 0, 'pending' => 0, 'yes' => 0, 'no' => 0, 'maybe' => 0];

        $this->createOpenRegistrationEvent($group); // pending (no response)
        $yesEvent = $this->createOpenRegistrationEvent($group);
        $noEvent = $this->createOpenRegistrationEvent($group);
        $maybeEvent = $this->createOpenRegistrationEvent($group);

        EventRegistration::create([
            'event_id' => $yesEvent->id,
            'user_id' => $user->id,
            'status' => EventRegistration::STATUS_YES,
            'updated_by' => $user->id,
        ]);
        EventRegistration::create([
            'event_id' => $noEvent->id,
            'user_id' => $user->id,
            'status' => EventRegistration::STATUS_NO,
            'updated_by' => $user->id,
        ]);
        EventRegistration::create([
            'event_id' => $maybeEvent->id,
            'user_id' => $user->id,
            'status' => EventRegistration::STATUS_MAYBE,
            'updated_by' => $user->id,
        ]);

        $summary = $service->forUser((int) $user->id);
        $this->assertNotNull($summary);

        $this->assertSame($baseline['total'] + 4, $summary['total']);
        $this->assertSame($baseline['pending'] + 1, $summary['pending']);
        $this->assertSame($baseline['yes'] + 1, $summary['yes']);
        $this->assertSame($baseline['no'] + 1, $summary['no']);
        $this->assertSame($baseline['maybe'] + 1, $summary['maybe']);
    }

    public function testClosedRegistrationEventIsIgnored(): void
    {
        [$user, $group] = $this->createUserInVoiceGroup();
        $service = new PendingRegistrationSummaryService();

        $baseline = $service->forUser((int) $user->id)
            ?? ['total' => 0, 'pending' => 0, 'yes' => 0, 'no' => 0, 'maybe' => 0];

        // Registration disabled -> not counted.
        $disabled = Event::create([
            'title' => 'Ohne Anmeldung',
            'starts_at' => Carbon::now()->addDays(10)->setTime(19, 0),
            'ends_at' => Carbon::now()->addDays(10)->setTime(21, 0),
            'registration_enabled' => false,
        ]);
        $this->giveAudience('event_id', (int) $disabled->id, ['voice_group' => [(int) $group->id]]);

        // Deadline already passed -> not "open" -> not counted.
        $pastDeadline = Event::create([
            'title' => 'Frist abgelaufen',
            'starts_at' => Carbon::now()->addDays(10)->setTime(19, 0),
            'ends_at' => Carbon::now()->addDays(10)->setTime(21, 0),
            'registration_enabled' => true,
            'registration_deadline' => Carbon::now()->subDay(),
        ]);
        $this->giveAudience('event_id', (int) $pastDeadline->id, ['voice_group' => [(int) $group->id]]);

        $summary = $service->forUser((int) $user->id)
            ?? ['total' => 0, 'pending' => 0, 'yes' => 0, 'no' => 0, 'maybe' => 0];

        $this->assertSame($baseline['total'], $summary['total']);
    }

    public function testUserOutsideScopeDoesNotCountEvent(): void
    {
        [$user, $group] = $this->createUserInVoiceGroup();
        $otherGroup = VoiceGroup::create(['name' => 'Pending-Reg-Other']);
        $service = new PendingRegistrationSummaryService();

        $baseline = $service->forUser((int) $user->id)
            ?? ['total' => 0, 'pending' => 0, 'yes' => 0, 'no' => 0, 'maybe' => 0];

        // Open registration event scoped to a voice group the user is NOT in.
        $this->createOpenRegistrationEvent($otherGroup);

        $summary = $service->forUser((int) $user->id)
            ?? ['total' => 0, 'pending' => 0, 'yes' => 0, 'no' => 0, 'maybe' => 0];

        $this->assertSame($baseline['total'], $summary['total']);
    }
}
