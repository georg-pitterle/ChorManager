<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\SponsoringContactController;
use App\Controllers\SponsoringDashboardController;
use App\Models\Project;
use App\Models\Sponsor;
use App\Models\Sponsorship;
use App\Policies\SponsoringPolicy;
use App\Services\NameFormatterService;
use App\Util\SponsorshipStatus;
use Illuminate\Database\Capsule\Manager as Capsule;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Sponsoring: jede verweigerte Berechtigung steht als `authz.denied` im Protokoll.
 *
 * Antwort 1A aus Review-Lauf 91. Die vier Sponsoring-Controller wiesen über je
 * eine eigene `deny()`-Methode ab, die weder protokollierte noch eine Seite
 * baute - zusammen 31 Aufrufstellen. Wer wiederholt an fremde Sponsorendaten
 * wollte, hinterließ dabei nichts; im Protokoll war der Versuch nicht von einem
 * Klick zu unterscheiden, den niemand gemacht hat.
 *
 * Neben den Beispielen unten steht ein Wächter über dem Quelltext
 * (testEveryDenyCallNamesItsReason): Er deckt alle 31 Stellen ab, ohne sie
 * einzeln nachzustellen - eine neue Abweisung ohne Grund macht ihn rot.
 */
final class SponsoringAccessDenialLoggingFeatureTest extends TestCase
{
    use TestHttpHelpers;
    use BuildsControllers;

    /** Die vier Controller, die ihre Abweisung über `deny()` geben. */
    private const DENYING_CONTROLLERS = [
        'SponsorController',
        'SponsorshipController',
        'SponsoringContactController',
        'SponsoringDashboardController',
    ];

    private Sponsor $sponsor;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        // Keine Sponsoring-Rechte: can_manage_sponsoring, can_create_own_sponsorships
        // und can_manage_finances fehlen alle drei.
        $_SESSION = ['user_id' => 4711];

        $this->sponsor = Sponsor::create(['name' => 'Fremder Sponsor ' . bin2hex(random_bytes(4))]);
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $_SESSION = [];
        parent::tearDown();
    }

    public function testSponsorCreateWithoutTheRightIsLogged(): void
    {
        [$logger, $handler] = $this->logger();

        $this->sponsorController([
            'view' => $this->createStub(Twig::class),
            'logger' => $logger,
        ])->create(
            $this->makeRequest('POST', '/sponsoring/sponsors', ['name' => 'Neuer Sponsor']),
            $this->makeResponse()
        );

        $this->assertReason($handler, 'sponsor.create.forbidden');
    }

    public function testSponsorUpdateWithoutTheRightNamesTheSponsor(): void
    {
        [$logger, $handler] = $this->logger();

        $this->sponsorController([
            'view' => $this->createStub(Twig::class),
            'logger' => $logger,
        ])->update(
            $this->makeRequest('POST', '/sponsoring/sponsors/' . $this->sponsor->id, ['name' => 'Umbenannt']),
            $this->makeResponse(),
            ['id' => (string) $this->sponsor->id]
        );

        $record = $this->assertReason($handler, 'sponsor.update.forbidden');
        $this->assertSame((int) $this->sponsor->id, $record->context['sponsor_id'] ?? null);
    }

    public function testSponsorshipCreateWithoutTheRightIsLogged(): void
    {
        [$logger, $handler] = $this->logger();

        $this->sponsorshipController([
            'view' => $this->createStub(Twig::class),
            'logger' => $logger,
        ])->create(
            $this->makeRequest('POST', '/sponsoring/sponsorships', []),
            $this->makeResponse()
        );

        $this->assertReason($handler, 'sponsorship.create.forbidden');
    }

    /**
     * Die zweite Sorte Abweisung: Das Formular trägt eine `sponsor_id`, die
     * nicht zu der Anfrage gehört. Das ist keine fehlende Berechtigung, sondern
     * ein manipuliertes Feld - und gehört genau deshalb ins Protokoll, mit
     * eigenem Grund.
     */
    public function testSponsorshipUpdateWithAMismatchedSponsorIsLogged(): void
    {
        $sponsorship = Sponsorship::create([
            'sponsor_id' => $this->sponsor->id,
            'project_id' => Project::create(['name' => 'Sponsorprojekt ' . bin2hex(random_bytes(4))])->id,
            'amount' => 100,
            'status' => SponsorshipStatus::REQUESTED,
        ]);

        [$logger, $handler] = $this->logger();

        $this->sponsorshipController([
            'view' => $this->createStub(Twig::class),
            'logger' => $logger,
        ])->update(
            $this->makeRequest('POST', '/sponsoring/sponsorships/' . $sponsorship->id, [
                'sponsor_id' => (string) ((int) $this->sponsor->id + 1000),
            ]),
            $this->makeResponse(),
            ['id' => (string) $sponsorship->id]
        );

        $record = $this->assertReason($handler, 'sponsorship.update.sponsor_mismatch');
        $this->assertSame((int) $sponsorship->id, $record->context['sponsorship_id'] ?? null);
    }

    public function testSponsoringContactListWithoutTheRightIsLogged(): void
    {
        [$logger, $handler] = $this->logger();

        $this->contactController($logger)->index(
            $this->makeRequest('GET', '/sponsoring/contacts'),
            $this->makeResponse()
        );

        $this->assertReason($handler, 'sponsoring_contact.index.forbidden');
    }

    public function testSponsoringPaymentsWithoutTheRightIsLogged(): void
    {
        [$logger, $handler] = $this->logger();

        $this->dashboardController($logger)->payments(
            $this->makeRequest('GET', '/sponsoring/payments'),
            $this->makeResponse()
        );

        $this->assertReason($handler, 'sponsoring.payments.forbidden');
    }

    /**
     * Gegenprobe: Mit dem Recht wird nichts abgewiesen und nichts
     * protokolliert. Ohne sie bliebe eine Protokollzeile vor der Prüfung statt
     * nach ihr von allen Tests darüber unbemerkt.
     */
    public function testTheAllowedPathWritesNoDenial(): void
    {
        $_SESSION['can_manage_sponsoring'] = true;

        [$logger, $handler] = $this->logger();

        $this->dashboardController($logger)->payments(
            $this->makeRequest('GET', '/sponsoring/payments'),
            $this->makeResponse()
        );

        $this->assertFalse($this->hasEvent($handler, 'authz.denied'));
    }

    /**
     * Der Wächter über alle 31 Aufrufstellen: `deny()` bekommt immer einen
     * Grund mitgegeben. Ohne das Argument stünde im Protokoll zwar eine Zeile,
     * aber ohne die Angabe, welcher Weg abgewiesen wurde - und genau die macht
     * sie im Betrieb brauchbar.
     */
    public function testEveryDenyCallNamesItsReason(): void
    {
        foreach (self::DENYING_CONTROLLERS as $controller) {
            $source = (string) file_get_contents(
                dirname(__DIR__, 2) . '/src/Controllers/' . $controller . '.php'
            );

            preg_match_all('/\$this->deny\(\$response([^)]*)\)/', $source, $matches);

            $this->assertNotSame([], $matches[1], $controller . ' weist über deny() ab');

            foreach ($matches[1] as $arguments) {
                $this->assertStringStartsWith(
                    ',',
                    trim($arguments),
                    $controller . ': jede deny()-Stelle nennt ihren Grund'
                );
            }
        }
    }

    /**
     * Antwort 2A: Der blanke Text ist weg. Er stand als Körper einer
     * 403-Antwort und war damit eine weiße Seite ohne Navigation.
     */
    public function testNoControllerAnswersWithBarePlainText(): void
    {
        foreach (self::DENYING_CONTROLLERS as $controller) {
            $source = (string) file_get_contents(
                dirname(__DIR__, 2) . '/src/Controllers/' . $controller . '.php'
            );

            $this->assertStringNotContainsString(
                "getBody()->write('Zugriff verweigert.')",
                $source,
                $controller . ': die Abweisung rendert errors/403.twig'
            );
        }
    }

    private function assertReason(TestHandler $handler, string $reason): \Monolog\LogRecord
    {
        $record = $this->recordFor($handler, 'authz.denied');

        $this->assertNotNull($record, 'Die Abweisung steht als authz.denied im Protokoll.');
        $this->assertSame($reason, $record->context['reason'] ?? null);

        return $record;
    }

    private function contactController(Logger $logger): SponsoringContactController
    {
        return new SponsoringContactController(
            $this->createStub(Twig::class),
            new SponsoringPolicy($_SESSION),
            new NameFormatterService(),
            $logger
        );
    }

    private function dashboardController(Logger $logger): SponsoringDashboardController
    {
        return new SponsoringDashboardController(
            $this->createStub(Twig::class),
            new NameFormatterService(),
            new SponsoringPolicy($_SESSION),
            $logger
        );
    }
}
