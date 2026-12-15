<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\RegistrationController;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\User;
use App\Models\VoiceGroup;
use App\Util\PasswordHasher;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

class RegistrationSaveFeatureTest extends TestCase
{
    use AudienceFixtures;
    use TestHttpHelpers;
    use TwigViewStubs;
    use BuildsControllers;

    private Event $event;
    private User $user;

    protected function setUp(): void
    {
        Bootstrap::setupTestDatabase();
        Bootstrap::getCapsule()?->connection()->beginTransaction();
        $_SESSION = [];

        // Eigene Person statt einer beliebigen aus dem Bestand: Ein Seed-Lauf oder ein
        // Browsertest, der die Datenbank neu aufsetzt, ließ diese Klasse sonst reihenweise
        // mit ModelNotFoundException stehen.
        $this->user = User::create([
            'email' => 'registration_save_' . bin2hex(random_bytes(6)) . '@example.test',
            'password' => PasswordHasher::hash('secret'),
            'first_name' => 'Rita',
            'last_name' => 'Anmeldung',
            'is_active' => 1,
        ]);

        $this->event = Event::create([
            'title' => 'Konzert Anmeldetest',
            'starts_at' => Carbon::now()->addDays(10)->setTime(19, 0),
            'ends_at' => Carbon::now()->addDays(10)->setTime(22, 0),
            'registration_enabled' => true,
        ]);
        $this->openToEveryone($this->event);

        $_SESSION['user_id'] = (int) $this->user->id;
    }

    protected function tearDown(): void
    {
        // Die Transaktion räumt alles wieder weg, was der Test angelegt hat - eigene
        // Löschbefehle sind damit überflüssig und würden nur eine zweite Wahrheit schaffen.
        $connection = Bootstrap::getCapsule()?->connection();
        if ($connection !== null && $connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $_SESSION = [];
    }

    private function controller(): RegistrationController
    {
        return $this->registrationController(['view' => $this->createAppTwig('/registrations')]);
    }

    public function testSelfRegistrationCreateAndUpdate(): void
    {
        $request = $this->makeRequest('POST', '/registrations/' . $this->event->id, [
            'status' => 'yes',
        ]);
        $response = $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $row = EventRegistration::where('event_id', $this->event->id)
            ->where('user_id', $this->user->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('yes', $row->status);
        $this->assertSame((int) $this->user->id, (int) $row->updated_by);

        $request = $this->makeRequest('POST', '/registrations/' . $this->event->id, [
            'status' => 'no',
            'note' => 'Bin im Urlaub',
        ]);
        $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $row->refresh();
        $this->assertSame('no', $row->status);
        $this->assertSame('Bin im Urlaub', $row->note);
        $this->assertSame(1, EventRegistration::where('event_id', $this->event->id)
            ->where('user_id', $this->user->id)->count());
    }

    public function testAjaxSaveReturnsJsonWithOwnStatusAndCountsWithoutRedirect(): void
    {
        $request = $this->makeRequest(
            'POST',
            '/registrations/' . $this->event->id,
            ['status' => 'yes'],
            [],
            ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']
        );
        $response = $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));
        $this->assertSame('', $response->getHeaderLine('Location'), 'AJAX save must not redirect');

        $payload = json_decode((string) $response->getBody(), true);
        $this->assertTrue($payload['success']);
        $this->assertSame('yes', $payload['own_status']);
        $this->assertArrayHasKey('yes', $payload['counts']);
        $this->assertArrayHasKey('no', $payload['counts']);
        $this->assertArrayHasKey('maybe', $payload['counts']);
        $this->assertArrayHasKey('open', $payload['counts']);
        $this->assertGreaterThanOrEqual(1, $payload['counts']['yes']);

        $row = EventRegistration::where('event_id', $this->event->id)
            ->where('user_id', $this->user->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('yes', $row->status);
    }

    /**
     * Eine JSON-Antwort darf keine Flash-Meldung in der Sitzung zurücklassen.
     *
     * Das Skript der Seite zeigt den Erfolg selbst an und lädt nichts neu; eine
     * liegengebliebene Meldung erschiene erst beim nächsten Seitenaufruf - also
     * irgendwo, wo niemand gerade eine Anmeldung gespeichert hat. Der Rückzug
     * (withdrawOwnRegistration) macht es schon richtig.
     */
    public function testAjaxSaveLeavesNoFlashMessageBehind(): void
    {
        $request = $this->makeRequest(
            'POST',
            '/registrations/' . $this->event->id,
            ['status' => 'yes'],
            [],
            ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']
        );
        $response = $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey(
            'success',
            $_SESSION,
            'eine AJAX-Antwort darf keine Erfolgsmeldung in der Sitzung hinterlassen'
        );
        $this->assertArrayNotHasKey('error', $_SESSION);
    }

    public function testAjaxSaveClosedDeadlineReturnsJsonError(): void
    {
        $this->event->update(['registration_deadline' => Carbon::now()->subHour()]);

        $request = $this->makeRequest(
            'POST',
            '/registrations/' . $this->event->id,
            ['status' => 'yes'],
            [],
            ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']
        );
        $response = $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));
        $payload = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('error', $payload);
        $this->assertSame(0, EventRegistration::where('event_id', $this->event->id)->count());
    }

    public function testSelfRegistrationRejectedWhenUserOutsideEventScope(): void
    {
        // Scope the event to a voice group the acting user is not a member of.
        $group = VoiceGroup::create(['name' => 'Selbstanmeldung-Fremd']);
        (new \App\Services\EventAudienceService())->setAudience($this->event, [['voice_group' => [(int) $group->id]]]);

        $request = $this->makeRequest('POST', '/registrations/' . $this->event->id, [
            'status' => 'yes',
        ]);
        $response = $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(
            0,
            EventRegistration::where('event_id', $this->event->id)->count(),
            'a user outside the event scope must not be able to self-register'
        );

        $group->delete();
    }

    public function testSelfWithdrawalDeletesTheOwnRegistration(): void
    {
        EventRegistration::create([
            'event_id' => $this->event->id,
            'user_id' => $this->user->id,
            'status' => 'no',
            'note' => 'Krank',
            'updated_by' => $this->user->id,
        ]);

        $request = $this->makeRequest('POST', '/registrations/' . $this->event->id, [
            'status' => 'open',
        ]);
        $response = $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(0, EventRegistration::where('event_id', $this->event->id)
            ->where('user_id', $this->user->id)->count());
        $this->assertSame('Antwort zurückgenommen.', $_SESSION['success'] ?? null);
    }

    public function testAjaxWithdrawalReturnsNoOwnStatusAndCountsTheMemberAsOpenAgain(): void
    {
        EventRegistration::create([
            'event_id' => $this->event->id,
            'user_id' => $this->user->id,
            'status' => 'yes',
            'updated_by' => $this->user->id,
        ]);
        $before = EventRegistration::where('event_id', $this->event->id)->where('status', 'yes')->count();

        $request = $this->makeRequest(
            'POST',
            '/registrations/' . $this->event->id,
            ['status' => 'open'],
            [],
            ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']
        );
        $response = $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        $this->assertTrue($payload['success']);
        $this->assertNull($payload['own_status']);
        $this->assertSame($before - 1, $payload['counts']['yes']);
        $this->assertSame(0, EventRegistration::where('event_id', $this->event->id)
            ->where('user_id', $this->user->id)->count());
    }

    public function testWithdrawalAfterTheDeadlineIsRejectedAndKeepsTheAnswer(): void
    {
        $this->createOwnRegistration('yes');
        $this->event->update(['registration_deadline' => Carbon::now()->subHour()]);

        $request = $this->makeRequest('POST', '/registrations/' . $this->event->id, [
            'status' => 'open',
        ]);
        $response = $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(1, EventRegistration::where('event_id', $this->event->id)
            ->where('user_id', $this->user->id)->count());
    }

    public function testWithdrawalOutsideTheAudienceIsRejectedAndKeepsTheAnswer(): void
    {
        $this->createOwnRegistration('yes');
        $group = VoiceGroup::create(['name' => 'Rückzug-Fremd']);
        (new \App\Services\EventAudienceService())->setAudience($this->event, [['voice_group' => [(int) $group->id]]]);

        $request = $this->makeRequest('POST', '/registrations/' . $this->event->id, [
            'status' => 'open',
        ]);
        $response = $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(1, EventRegistration::where('event_id', $this->event->id)
            ->where('user_id', $this->user->id)->count());
    }

    private function createOwnRegistration(string $status): void
    {
        EventRegistration::create([
            'event_id' => $this->event->id,
            'user_id' => $this->user->id,
            'status' => $status,
            'updated_by' => $this->user->id,
        ]);
    }

    public function testInvalidStatusRejected(): void
    {
        $request = $this->makeRequest('POST', '/registrations/' . $this->event->id, [
            'status' => 'present',
        ]);
        $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $this->assertSame(0, EventRegistration::where('event_id', $this->event->id)->count());
    }

    public function testClosedDeadlineRejectedWith403(): void
    {
        $this->event->update(['registration_deadline' => Carbon::now()->subHour()]);

        $request = $this->makeRequest('POST', '/registrations/' . $this->event->id, [
            'status' => 'yes',
        ]);
        $response = $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, EventRegistration::where('event_id', $this->event->id)->count());
    }

    public function testPastEventRejectedWith403(): void
    {
        $this->event->update([
            'starts_at' => Carbon::now()->subDay(),
            'ends_at' => Carbon::now()->subDay()->addHours(2),
        ]);

        $request = $this->makeRequest('POST', '/registrations/' . $this->event->id, [
            'status' => 'yes',
        ]);
        $response = $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testDisabledRegistrationRejected(): void
    {
        $this->event->update(['registration_enabled' => false]);

        $request = $this->makeRequest('POST', '/registrations/' . $this->event->id, [
            'status' => 'yes',
        ]);
        $response = $this->controller()->save($request, $this->makeResponse(), [
            'event_id' => (string) $this->event->id,
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(0, EventRegistration::where('event_id', $this->event->id)->count());
    }

    /**
     * Die Oberfläche schickt die eigene Anmeldung per fetch (public/js/registrations.js)
     * und zeigt `error` an. Dieser Weg ist damit der Regelfall, nicht die Ausnahme - und
     * genau er wies bisher ohne Protokollzeile ab, während der Formularweg daneben eine
     * schrieb. Die Abweisung fällt erst im Controller, die RoleMiddleware sieht sie also
     * nicht: ohne diese Zeile taucht sie in der Log-Analyse überhaupt nicht auf.
     *
     * Der Text ist derselbe wie auf dem Formularweg. "Du bist für diesen Termin nicht
     * angemeldet." stand hier zuvor und sagte etwas anderes als gemeint - wer sich gerade
     * anzumelden versucht, liest daraus seinen Anmeldestand statt des Grundes.
     */
    public function testAjaxSaveOutsideTheAudienceIsLoggedAndNamesTheAudience(): void
    {
        $foreign = Event::create([
            'title' => 'Auftritt einer anderen Stimmgruppe',
            'starts_at' => Carbon::now()->addDays(12)->setTime(19, 0),
            'ends_at' => Carbon::now()->addDays(12)->setTime(22, 0),
            'registration_enabled' => true,
        ]);
        $other = User::create([
            'email' => 'registration_audience_' . bin2hex(random_bytes(6)) . '@example.test',
            'password' => PasswordHasher::hash('secret'),
            'first_name' => 'Resi',
            'last_name' => 'Zielgruppe',
            'is_active' => 1,
        ]);
        $this->giveAudience('event_id', (int) $foreign->id, ['user' => [(int) $other->id]]);

        [$logger, $handler] = $this->logger();
        $controller = $this->registrationController([
            'view' => $this->createAppTwig('/registrations'),
            'logger' => $logger,
        ]);

        $request = $this->makeRequest(
            'POST',
            '/registrations/' . $foreign->id,
            ['status' => 'yes'],
            [],
            ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']
        );
        $response = $controller->save($request, $this->makeResponse(), [
            'event_id' => (string) $foreign->id,
        ]);

        $this->assertSame(403, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        $this->assertSame('Du gehörst nicht zur Zielgruppe dieses Termins.', $payload['error']);

        $record = $this->recordFor($handler, 'authz.denied');
        $this->assertNotNull($record, 'Die Abweisung per fetch muss als authz.denied im Protokoll stehen.');
        $this->assertSame('registration.save.event_forbidden', $record->context['reason']);
        $this->assertSame((int) $foreign->id, $record->context['event_id']);

        $this->assertSame(0, EventRegistration::where('event_id', $foreign->id)->count());
    }
}
