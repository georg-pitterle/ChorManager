<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\EventController;
use App\Models\Event;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Der Anmeldezeitraum ganztägiger Termine.
 *
 * Ein ganztägiger Termin liegt von 00:00:00 des ersten bis 23:59:59 des letzten
 * Tages. Weil `Event::isRegistrationOpen()` die Anmeldung mit dem Terminbeginn
 * schließt, endet sie damit, sobald der Termintag anbricht - und ein
 * Anmeldeschluss am Termintag selbst lässt sich nicht eintragen, weil auch
 * 10:00 Uhr nach 00:00 Uhr liegt.
 *
 * Im Review-Lauf 105 war das als Frage gestellt; die Entscheidung dazu lautet
 * (Antwort 1C): So bleibt es. Zu einem Probenwochenende sagt man am Vortag zu.
 * Verworfen wurde, für ganztägige Termine das Ende des ersten Tages zu nehmen -
 * das machte aus "bis zum Beginn" zwei Regeln, je eine für Termine mit und ohne
 * Uhrzeit.
 *
 * Diese Klasse hält die Entscheidung fest, damit die nächste Durchsicht sie
 * nicht erneut aufwirft und niemand sie versehentlich umdreht.
 */
final class EventAllDayRegistrationWindowFeatureTest extends TestCase
{
    use AudienceFixtures;
    use TestHttpHelpers;
    use BuildsControllers;

    private const DEADLINE_AFTER_START_ERROR = 'Der Anmeldeschluss darf nicht nach dem Terminbeginn liegen.';

    protected function setUp(): void
    {
        Bootstrap::setupTestDatabase();
        $_SESSION = [];
        $_SESSION['can_manage_events'] = true;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Event::where('title', 'like', 'Ganztags-Anmeldung%')->delete();
        $_SESSION = [];
    }

    private function controller(): EventController
    {
        return $this->eventController(['view' => Twig::create(dirname(__DIR__) . '/../templates')]);
    }

    /**
     * Am Termintag selbst ist die Anmeldung zu - der Beginn liegt auf 00:00 Uhr
     * und damit in der Vergangenheit, sobald der Tag läuft.
     *
     * Die Frist steht hier ausdrücklich auf dem Abend desselben Tages, und das
     * ist der Kern des Tests: Ohne sie fiele der Termin schon an der ersten
     * Bedingung durch, weil `registrationDeadlineAt()` ohne eigene Frist den
     * Beginn nimmt - der Test wäre grün, ohne über den Beginn etwas auszusagen,
     * und bliebe es auch dann, wenn jemand für ganztägige Termine das Tagesende
     * einsetzte. Mit einer Frist in der Zukunft hängt die Antwort allein am
     * Beginn, also genau an der Entscheidung 1C.
     *
     * Dass eine solche Frist über das Formular gar nicht einzutragen ist, prüft
     * testEinAnmeldeschlussAmTermintagWirdAbgewiesen() - hier wird sie direkt
     * gesetzt, um die Regel dahinter einzeln zu treffen.
     */
    public function testAmTermintagIstDieAnmeldungTrotzSpaetererFristGeschlossen(): void // naming:ascii - Methodenname bleibt ASCII.
    {
        // Fest auf den Vormittag: Die Frist steht auf 23:00, nach 23 Uhr wäre sie schon
        // vorbei, und der Test schlug jeden Abend in der letzten Stunde fehl.
        Carbon::setTestNow(Carbon::today()->setTime(10, 0));
        $today = Carbon::today();

        $event = Event::create([
            'title' => 'Ganztags-Anmeldung heute',
            'starts_at' => $today->copy(),
            'ends_at' => $today->copy()->setTime(23, 59, 59),
            'is_all_day' => true,
            'registration_enabled' => true,
            'registration_deadline' => $today->copy()->setTime(23, 0),
            'attendance_required' => false,
        ]);

        $this->assertTrue(
            $event->registrationDeadlineAt()->isFuture(),
            'Vorbedingung: die eingetragene Frist liegt noch in der Zukunft'
        );
        $this->assertFalse($event->isRegistrationOpen());
    }

    /**
     * Am Vortag ist sie offen. Ohne diesen Fall hielte der Test oben auch dann,
     * wenn die Anmeldung für ganztägige Termine nie aufginge.
     */
    public function testAmVortagIstDieAnmeldungOffen(): void
    {
        $tomorrow = Carbon::today()->addDay();

        $event = Event::create([
            'title' => 'Ganztags-Anmeldung morgen',
            'starts_at' => $tomorrow->copy(),
            'ends_at' => $tomorrow->copy()->setTime(23, 59, 59),
            'is_all_day' => true,
            'registration_enabled' => true,
            'attendance_required' => false,
        ]);

        $this->assertTrue($event->isRegistrationOpen());
    }

    /**
     * Und das Formular nimmt keinen Anmeldeschluss am Termintag an - sonst
     * stünde dort eine Frist, die `isRegistrationOpen()` ohnehin nicht gelten
     * lässt. Genau diese Lücke zwischen Anzeige und Regel hat Lauf 86 geschlossen.
     */
    public function testEinAnmeldeschlussAmTermintagWirdAbgewiesen(): void
    {
        $day = Carbon::today()->addDays(5);

        $response = $this->controller()->create($this->makeRequest('POST', '/events', [
            'title' => 'Ganztags-Anmeldung Schluss am Tag',
            'starts_at' => $day->format('Y-m-d'),
            'is_all_day' => '1',
            'audience' => [['all' => '1']],
            'registration_enabled' => '1',
            'registration_deadline' => $day->copy()->setTime(10, 0)->format('Y-m-d\TH:i'),
        ]), $this->makeResponse());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(self::DEADLINE_AFTER_START_ERROR, $_SESSION['error'] ?? null);
        $this->assertNull(Event::where('title', 'Ganztags-Anmeldung Schluss am Tag')->first());
    }

    /**
     * Ein Schluss am Vortag geht durch, und der ganztägige Termin entsteht mit
     * 00:00:00 als Beginn - der Wert, auf dem die ganze Regel beruht.
     */
    public function testEinAnmeldeschlussVorDemTermintagWirdAngenommen(): void
    {
        $day = Carbon::today()->addDays(5);
        $deadline = $day->copy()->subDay()->setTime(18, 0);

        $response = $this->controller()->create($this->makeRequest('POST', '/events', [
            'title' => 'Ganztags-Anmeldung Schluss am Vortag',
            'starts_at' => $day->format('Y-m-d'),
            'is_all_day' => '1',
            'audience' => [['all' => '1']],
            'registration_enabled' => '1',
            'registration_deadline' => $deadline->format('Y-m-d\TH:i'),
        ]), $this->makeResponse());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertNull($_SESSION['error'] ?? null);

        $created = Event::where('title', 'Ganztags-Anmeldung Schluss am Vortag')->first();
        $this->assertNotNull($created);
        $this->assertSame(
            $day->format('Y-m-d') . ' 00:00:00',
            Carbon::parse($created->starts_at)->format('Y-m-d H:i:s')
        );
        $this->assertSame(
            $deadline->format('Y-m-d H:i'),
            Carbon::parse($created->registration_deadline)->format('Y-m-d H:i')
        );
    }
}
