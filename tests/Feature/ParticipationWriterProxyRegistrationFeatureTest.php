<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\User;
use App\Services\ParticipationWriter;
use App\Util\PasswordHasher;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Vertretungsanmeldungen werden mit einem Befehl geschrieben, nicht mit zwei
 * Abfragen je Zeile.
 *
 * Daran hängen zwei Dinge. Das eine ist die Abfragezahl: Eine Stimmvertretung
 * trägt für ihre ganze Stimmgruppe ein, und jede Zeile kostete ein SELECT und
 * ein INSERT/UPDATE. Das andere ist der Grund, aus dem
 * `saveAttendances()` daneben schon `upsert()` benutzt: Zwischen dem SELECT und
 * dem Schreiben passt die Selbstauskunft des Mitglieds, und der Eindeutigkeits-
 * Index `(event_id, user_id)` lässt die zweite Einfügung scheitern. Weil alles
 * in einer Transaktion steht, verliert die Vertretung dann nicht eine Zeile,
 * sondern das ganze Formular - und liest nur "Fehler beim Speichern".
 */
final class ParticipationWriterProxyRegistrationFeatureTest extends TestCase
{
    private ParticipationWriter $writer;
    private Event $event;

    /** @var list<User> */
    private array $members = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->writer = new ParticipationWriter();
        $this->event = Event::create([
            'title' => 'Probe Vertretungsanmeldung',
            'starts_at' => Carbon::now()->addDays(3)->format('Y-m-d') . ' 19:00:00',
            'ends_at' => Carbon::now()->addDays(3)->format('Y-m-d') . ' 21:00:00',
            'registration_enabled' => true,
        ]);

        for ($i = 0; $i < 4; $i++) {
            $this->members[] = User::create([
                'first_name' => 'Vertretung',
                'last_name' => 'Mitglied ' . $i,
                'email' => 'proxyreg-' . bin2hex(random_bytes(6)) . '@example.test',
                'password' => PasswordHasher::hash('irrelevant'),
                'is_active' => 1,
            ]);
        }
    }

    protected function tearDown(): void
    {
        Capsule::connection()->rollBack();
        $this->members = [];

        parent::tearDown();
    }

    public function testMoreEntriesDoNotCostMoreQueries(): void
    {
        $withOne = $this->countQueries(1);
        $withFour = $this->countQueries(4);

        $this->assertSame(
            $withOne,
            $withFour,
            'Drei weitere Vertretungsanmeldungen dürfen keine einzige Abfrage kosten'
        );
    }

    public function testExistingRowsAreOverwrittenAndKeepTheirActor(): void
    {
        $member = $this->members[0];
        EventRegistration::create([
            'event_id' => $this->event->id,
            'user_id' => $member->id,
            'status' => EventRegistration::STATUS_NO,
            'note' => 'Selbstauskunft',
        ]);

        $this->writer->saveProxyRegistrations(
            (int) $this->event->id,
            [['user_id' => (int) $member->id, 'status' => EventRegistration::STATUS_YES, 'note' => null]],
            [],
            (int) $this->members[1]->id
        );

        $rows = EventRegistration::where('event_id', $this->event->id)->get();

        $this->assertCount(1, $rows, 'Es bleibt eine Zeile je Person und Termin.');
        $this->assertSame(EventRegistration::STATUS_YES, (string) $rows[0]->status);
        $this->assertNull($rows[0]->note, 'Die Notiz der überschriebenen Zeile fällt mit ihr weg.');
        $this->assertSame((int) $this->members[1]->id, (int) $rows[0]->updated_by);
    }

    /**
     * Schreibt $count Vertretungsanmeldungen, zählt die Abfragen und räumt
     * danach ab.
     */
    private function countQueries(int $count): int
    {
        $entries = [];
        for ($i = 0; $i < $count; $i++) {
            $entries[] = [
                'user_id' => (int) $this->members[$i]->id,
                'status' => EventRegistration::STATUS_YES,
                'note' => null,
            ];
        }

        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $this->writer->saveProxyRegistrations(
                (int) $this->event->id,
                $entries,
                [],
                (int) $this->members[0]->id
            );
        } finally {
            $queries = count($connection->getQueryLog());
            $connection->disableQueryLog();
            $connection->flushQueryLog();
            EventRegistration::where('event_id', $this->event->id)->delete();
        }

        return $queries;
    }
}
