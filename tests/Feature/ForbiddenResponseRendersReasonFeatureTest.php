<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\SponsoringContactController;
use App\Controllers\SponsoringDashboardController;
use App\Models\Event;
use App\Models\Project;
use App\Models\User;
use App\Models\VoiceGroup;
use App\Policies\SponsoringPolicy;
use App\Services\NameFormatterService;
use App\Util\PasswordHasher;
use Psr\Log\NullLogger;
use Carbon\Carbon;
use Psr\Http\Message\ResponseInterface;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Eine 403-Antwort muss eine lesbare Seite sein.
 *
 * Vorher setzten diese Pfade einen Location-Header neben den Status 403 oder
 * gaben gar keinen Körper zurück. Browser folgen einer Weiterleitung nur bei
 * 3xx - der Nutzer landete also auf einer weissen Seite, und die in die Sitzung
 * gelegte Begründung bekam nie eine Seite, auf der sie erscheinen konnte.
 */
class ForbiddenResponseRendersReasonFeatureTest extends TestCase
{
    use AudienceFixtures;
    use TestHttpHelpers;
    use TwigViewStubs;
    use BuildsControllers;

    private Project $project;
    private User $outsider;

    /** @var list<int> Stimmgruppen aus createScopedEvent(), die tearDown() wegräumt. */
    private array $createdVoiceGroupIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        Bootstrap::setupTestDatabase();

        $this->project = Project::create([
            'name' => 'Verbotene Sicht ' . bin2hex(random_bytes(4)),
            'description' => 'Projekt, zu dem die handelnde Person nicht gehört',
        ]);
        $this->outsider = User::create([
            'first_name' => 'Aussen',
            'last_name' => 'Stehend',
            'email' => 'forbidden.' . bin2hex(random_bytes(5)) . '@example.test',
            'password' => PasswordHasher::hash('irrelevant'),
            'is_active' => 1,
        ]);

        $_SESSION = ['user_id' => (int) $this->outsider->id];
    }

    protected function tearDown(): void
    {
        Event::where('title', 'like', 'Verbotener Termin%')->delete();
        // Die Hilfsgruppen aus createScopedEvent() blieben bisher stehen. Gelöscht wird
        // nur, was diese Klasse selbst angelegt hat - ein Muster wie 'Fremdgruppe %'
        // würde auch fremde Zeilen treffen und den Bestand hinter dem Rücken anderer
        // Tests verändern. Sie fallen nach den Terminen: deren event_audience_sources
        // zeigen ohne Fremdschlüssel auf sie und wären sonst verwaist.
        if ($this->createdVoiceGroupIds !== []) {
            VoiceGroup::whereIn('id', $this->createdVoiceGroupIds)->delete();
            $this->createdVoiceGroupIds = [];
        }
        $this->project->delete();
        $this->outsider->delete();
        $_SESSION = [];

        parent::tearDown();
    }

    public function testEventIndexRejectsAForeignProjectWithAReadablePage(): void
    {
        $controller = $this->eventController(['view' => $this->createAppTwig('/events')]);

        $response = $controller->index(
            $this->makeRequest('GET', '/events', [], ['project_id' => (string) $this->project->id]),
            $this->makeResponse()
        );

        $this->assertForbiddenPage($response);
    }

    public function testEventDetailRejectsAnEventOutsideTheAudienceWithAReadablePage(): void
    {
        $event = $this->createScopedEvent();

        $controller = $this->eventController(['view' => $this->createAppTwig('/events')]);

        $response = $controller->detail(
            $this->makeRequest('GET', '/events/' . $event->id),
            $this->makeResponse(),
            ['id' => (string) $event->id]
        );

        $this->assertForbiddenPage($response);
    }

    public function testRegistrationDetailRejectsAnEventOutsideTheAudienceWithAReadablePage(): void
    {
        $event = $this->createScopedEvent(['registration_enabled' => true]);

        $controller = $this->registrationController(['view' => $this->createAppTwig('/registrations')]);

        $response = $controller->detail(
            $this->makeRequest('GET', '/registrations/' . $event->id),
            $this->makeResponse(),
            ['event_id' => (string) $event->id]
        );

        $this->assertForbiddenPage($response);
    }

    public function testEvaluationRejectsAForeignProjectWithAReadablePage(): void
    {
        $controller = $this->evaluationController(['view' => $this->createAppTwig('/evaluations')]);

        $response = $controller->index(
            $this->makeRequest('GET', '/evaluations', [], ['project_id' => (string) $this->project->id]),
            $this->makeResponse()
        );

        $this->assertForbiddenPage($response);
    }

    /**
     * Sponsoring: Sponsor, Anfrage, Kontakt und Zahlungsübersicht gaben die
     * Abweisung bis Lauf 91 als blanken Text "Zugriff verweigert." zurück - 403
     * mit Körper, aber ohne Seitengerüst, ohne Navigation und ohne Weg zurück.
     * Antwort 2A aus dem Lauf: dieselbe Seite wie überall sonst.
     */
    public function testSponsorCreateRejectsWithoutTheRightWithAReadablePage(): void
    {
        $controller = $this->sponsorController(['view' => $this->createAppTwig('/sponsoring/sponsors')]);

        $response = $controller->create(
            $this->makeRequest('POST', '/sponsoring/sponsors', ['name' => 'Fremder Sponsor']),
            $this->makeResponse()
        );

        $this->assertForbiddenPageWithLayout($response);
    }

    public function testSponsorshipCreateRejectsWithoutTheRightWithAReadablePage(): void
    {
        $controller = $this->sponsorshipController(['view' => $this->createAppTwig('/sponsoring')]);

        $response = $controller->create(
            $this->makeRequest('POST', '/sponsoring/sponsorships', []),
            $this->makeResponse()
        );

        $this->assertForbiddenPageWithLayout($response);
    }

    public function testSponsoringContactListRejectsWithoutTheRightWithAReadablePage(): void
    {
        $controller = new SponsoringContactController(
            $this->createAppTwig('/sponsoring/contacts'),
            new SponsoringPolicy($_SESSION),
            new NameFormatterService(),
            new NullLogger()
        );

        $response = $controller->index(
            $this->makeRequest('GET', '/sponsoring/contacts'),
            $this->makeResponse()
        );

        $this->assertForbiddenPageWithLayout($response);
    }

    public function testSponsoringPaymentsRejectsWithoutTheRightWithAReadablePage(): void
    {
        $controller = new SponsoringDashboardController(
            $this->createAppTwig('/sponsoring/payments'),
            new NameFormatterService(),
            new SponsoringPolicy($_SESSION),
            new NullLogger()
        );

        $response = $controller->payments(
            $this->makeRequest('GET', '/sponsoring/payments'),
            $this->makeResponse()
        );

        $this->assertForbiddenPageWithLayout($response);
    }

    /**
     * Schärfer als assertForbiddenPage(): Der Körper ist die gerenderte Seite,
     * nicht nur irgendein Text mit der Begründung darin.
     *
     * Nötig, weil der blanke Text der Sponsoring-Controller wörtlich
     * "Zugriff verweigert." lautete und die Prüfung darüber damit bestand - die
     * Seite drumherum fehlte trotzdem. Geprüft wird deshalb der Weg zurück, der
     * nur aus errors/403.twig kommt.
     */
    private function assertForbiddenPageWithLayout(ResponseInterface $response): void
    {
        $this->assertForbiddenPage($response);

        $body = (string) $response->getBody();
        $this->assertStringContainsString(
            'Zum Dashboard',
            $body,
            'Ohne errors/403.twig fehlt der abgewiesenen Person der Weg zurück'
        );
    }

    /**
     * Der Kern der Sache: Status 403, kein Location-Header und ein Körper, in dem
     * eine Begründung steht.
     */
    private function assertForbiddenPage(ResponseInterface $response): void
    {
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(
            '',
            $response->getHeaderLine('Location'),
            'Ein 403 mit Location-Header führt im Browser zu einer leeren Seite'
        );

        $body = (string) $response->getBody();
        $this->assertNotSame('', $body, 'Ein 403 ohne Körper ist eine weisse Seite');
        $this->assertStringContainsString('Zugriff verweigert', $body);
    }

    /**
     * Termin mit einer Zielgruppe, zu der die handelnde Person nicht gehört.
     *
     * @param array<string, mixed> $attributes
     */
    private function createScopedEvent(array $attributes = []): Event
    {
        $event = Event::create(array_merge([
            'title' => 'Verbotener Termin ' . bin2hex(random_bytes(4)),
            'starts_at' => Carbon::now()->addDays(3)->format('Y-m-d') . ' 19:00:00',
            'ends_at' => Carbon::now()->addDays(3)->format('Y-m-d') . ' 21:00:00',
        ], $attributes));

        $group = VoiceGroup::create(['name' => 'Fremdgruppe ' . bin2hex(random_bytes(4))]);
        $this->createdVoiceGroupIds[] = (int) $group->id;
        $this->giveAudience('event_id', (int) $event->id, ['voice_group' => [(int) $group->id]]);

        return $event;
    }
}
