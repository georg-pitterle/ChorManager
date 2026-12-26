<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\SponsoringContactController;
use App\Models\Sponsor;
use App\Policies\SponsoringPolicy;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;
use Slim\Views\Twig;

class SponsoringDashboardFlowFeatureTest extends TestCase
{
    use TestHttpHelpers;
    use BuildsControllers;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        // Diese Ablaeufe pruefen Validierung und Weiterleitung, nicht die
        // Rechte - deshalb laufen sie mit dem Vollrecht.
        $_SESSION['can_manage_sponsoring'] = true;
    }

    public function testMarkDoneRedirectsToDashboardWhenDashboardOriginIsProvided(): void
    {
        $controller = new SponsoringContactController(Twig::create(dirname(__DIR__, 2) . '/templates'), new SponsoringPolicy($_SESSION));
        $request = $this->makeRequest('POST', '/sponsoring/contacts/999999/done', ['redirect_to' => 'dashboard']);
        $response = $this->makeResponse();

        $result = $controller->markDone($request, $response, ['id' => '999999']);

        $this->assertRedirect($result, '/sponsoring');
    }

    public function testMarkDoneKeepsSponsorDetailRedirectWhenNotFromDashboard(): void
    {
        $controller = new SponsoringContactController(Twig::create(dirname(__DIR__, 2) . '/templates'), new SponsoringPolicy($_SESSION));
        $request = $this->makeRequest('POST', '/sponsoring/contacts/999999/done', ['sponsor_id' => '42']);
        $response = $this->makeResponse();

        $result = $controller->markDone($request, $response, ['id' => '999999']);

        $this->assertRedirect($result, '/sponsoring/sponsors/42');
    }

    public function testMarkDoneDefaultsToDashboardWhenNoSponsorContextExists(): void
    {
        $controller = new SponsoringContactController(Twig::create(dirname(__DIR__, 2) . '/templates'), new SponsoringPolicy($_SESSION));
        $request = $this->makeRequest('POST', '/sponsoring/contacts/999999/done');
        $response = $this->makeResponse();

        $result = $controller->markDone($request, $response, ['id' => '999999']);

        $this->assertRedirect($result, '/sponsoring');
    }

    public function testContactUpdateValidationFailureRedirectsBackToSponsorDetail(): void
    {
        $controller = new SponsoringContactController(Twig::create(dirname(__DIR__, 2) . '/templates'), new SponsoringPolicy($_SESSION));
        $request = $this->makeRequest('POST', '/sponsoring/contacts/999999', ['sponsor_id' => '42']);
        $response = $this->makeResponse();

        $result = $controller->update($request, $response, ['id' => '999999']);

        $this->assertRedirect($result, '/sponsoring/sponsors/42');
        $this->assertArrayHasKey('error', $_SESSION);
    }

    public function testContactUpdateRejectsUnknownContactType(): void
    {
        $controller = new SponsoringContactController(Twig::create(dirname(__DIR__, 2) . '/templates'), new SponsoringPolicy($_SESSION));
        $request = $this->makeRequest('POST', '/sponsoring/contacts/999999', [
            'sponsor_id' => '42',
            'contact_date' => '2026-04-03',
            'type' => 'fax',
            'summary' => 'Test',
        ]);
        $response = $this->makeResponse();

        $result = $controller->update($request, $response, ['id' => '999999']);

        $this->assertRedirect($result, '/sponsoring/sponsors/42');
        $this->assertSame('Ungültige Kontaktart.', $_SESSION['error']);
    }

    public function testContactCreateRejectsUnknownContactTypeBeforePersistence(): void
    {
        $controller = new SponsoringContactController(Twig::create(dirname(__DIR__, 2) . '/templates'), new SponsoringPolicy($_SESSION));
        $request = $this->makeRequest('POST', '/sponsoring/contacts', [
            'sponsor_id' => '42',
            'contact_date' => '2026-04-03',
            'type' => 'fax',
            'summary' => 'Test',
        ]);
        $response = $this->makeResponse();

        $result = $controller->create($request, $response);

        $this->assertRedirect($result, '/sponsoring/sponsors/42');
        $this->assertSame('Ungültige Kontaktart.', $_SESSION['error']);
    }

    public function testContactCreateRejectsInvalidContactDateBeforePersistence(): void
    {
        $controller = new SponsoringContactController(Twig::create(dirname(__DIR__, 2) . '/templates'), new SponsoringPolicy($_SESSION));
        $request = $this->makeRequest('POST', '/sponsoring/contacts', [
            'sponsor_id' => '42',
            'contact_date' => '2026-02-31',
            'type' => 'call',
            'summary' => 'Test',
        ]);
        $response = $this->makeResponse();

        $result = $controller->create($request, $response);

        $this->assertRedirect($result, '/sponsoring/sponsors/42');
        $this->assertSame('Ungültiges Kontaktdatum.', $_SESSION['error']);
    }

    public function testContactCreateRejectsTooLongSummaryBeforePersistence(): void
    {
        $controller = new SponsoringContactController(Twig::create(dirname(__DIR__, 2) . '/templates'), new SponsoringPolicy($_SESSION));
        $request = $this->makeRequest('POST', '/sponsoring/contacts', [
            'sponsor_id' => '42',
            'contact_date' => '2026-04-03',
            'type' => 'call',
            'summary' => str_repeat('x', 2001),
        ]);
        $response = $this->makeResponse();

        $result = $controller->create($request, $response);

        $this->assertRedirect($result, '/sponsoring/sponsors/42');
        $this->assertSame('Die Zusammenfassung ist zu lang (max. 2000 Zeichen).', $_SESSION['error']);
    }

    public function testSponsorCreateRejectsInvalidEmailBeforePersistence(): void
    {
        $controller = $this->sponsorController(['view' => Twig::create(dirname(__DIR__, 2) . '/templates')]);
        $request = $this->makeRequest('POST', '/sponsoring/sponsors', [
            'name' => 'Test Sponsor',
            'email' => 'invalid-mail',
        ]);
        $response = $this->makeResponse();

        $result = $controller->create($request, $response);

        $this->assertRedirect($result, '/sponsoring/sponsors');
        $this->assertSame('Bitte eine gültige E-Mail-Adresse angeben.', $_SESSION['error']);
    }

    public function testSponsorCreateRejectsInvalidWebsiteBeforePersistence(): void
    {
        $controller = $this->sponsorController(['view' => Twig::create(dirname(__DIR__, 2) . '/templates')]);
        $request = $this->makeRequest('POST', '/sponsoring/sponsors', [
            'name' => 'Test Sponsor',
            'website' => 'notaurl',
        ]);
        $response = $this->makeResponse();

        $result = $controller->create($request, $response);

        $this->assertRedirect($result, '/sponsoring/sponsors');
        $this->assertSame('Bitte eine gültige Website-URL angeben.', $_SESSION['error']);
    }

    public function testSponsorUpdateRejectsTooLongNameBeforePersistence(): void
    {
        Bootstrap::setupTestDatabase();

        // Der Sponsor muss es geben: update() laedt ihn zuerst, weil die
        // Rechtepruefung den Datensatz braucht.
        $sponsor = Sponsor::create(['name' => 'Namenspruefung ' . bin2hex(random_bytes(4))]);

        $controller = $this->sponsorController(['view' => Twig::create(dirname(__DIR__, 2) . '/templates')]);
        $request = $this->makeRequest('POST', '/sponsoring/sponsors/' . $sponsor->id, [
            'name' => str_repeat('x', 256),
        ]);
        $response = $this->makeResponse();

        try {
            $result = $controller->update($request, $response, ['id' => (string) $sponsor->id]);

            $this->assertRedirect($result, '/sponsoring/sponsors/' . $sponsor->id);
            $this->assertSame('Der Name ist zu lang (max. 255 Zeichen).', $_SESSION['error']);
            $this->assertNotSame(str_repeat('x', 256), $sponsor->fresh()->name);
        } finally {
            $sponsor->delete();
        }
    }
}
