<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use App\Policies\EventPolicy;
use App\Util\PasswordHasher;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Die Terminvorlagen fragen die Policy, nicht die Sitzung.
 *
 * `EventPolicy::canEditEvent()` verknüpft das Recht mit der Sichtbarkeit und
 * trägt im Klassenkommentar den Grund: Wird die Sichtbarkeit je enger gefasst,
 * soll das Ändern ihr von selbst folgen. Die Vorlagen lasen dafür bis hierher
 * `session.can_manage_events` - eine zweite Abschrift derselben Regel, die
 * genau diesen Nachzug nicht mitbekommt. In `events/detail.twig` stand sie
 * zudem unter dem Kommentar "Deckungsgleich mit
 * EventController::canManageEventNote()", während diese Methode auf
 * `canEditEvent($event)` endet - also auf der Frage je Termin und nicht auf
 * dem Sitzungsschlüssel.
 *
 * Gehalten wird deshalb beides: dass die Controller die Antwort der Policy
 * übergeben, und dass keine Terminvorlage den Schlüssel noch selbst liest.
 */
final class EventPolicyReachesTheTemplatesFeatureTest extends TestCase
{
    use AudienceFixtures;
    use TestHttpHelpers;
    use TwigViewStubs;
    use BuildsControllers;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->person = User::create([
            'email' => 'terminvorlage_' . bin2hex(random_bytes(6)) . '@example.test', // naming:ascii
            'password' => PasswordHasher::hash('secret'),
            'first_name' => 'Paula',
            'last_name' => 'Planlein',
            'is_active' => 1,
        ]);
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

    public function testTheDetailPageGetsTheEditDecisionFromThePolicy(): void
    {
        $event = $this->event();

        $this->actAsManager();
        $forManager = $this->detailData($event);
        self::assertTrue($forManager['can_edit_event']);
        self::assertSame((new EventPolicy($_SESSION))->canEditEvent($event), $forManager['can_edit_event']);

        $this->actAsMember();
        $forMember = $this->detailData($event);
        self::assertFalse($forMember['can_edit_event']);
        self::assertSame((new EventPolicy($_SESSION))->canEditEvent($event), $forMember['can_edit_event']);
    }

    public function testTheListGetsTheManagementDecisionFromThePolicy(): void
    {
        $this->event();

        $this->actAsManager();
        self::assertTrue($this->indexData()['can_manage_events']);

        $this->actAsMember();
        self::assertFalse($this->indexData()['can_manage_events']);
    }

    /**
     * Der eingebundene Leerzustand steht zwei Ebenen tiefer
     * (index.twig -> plan.twig -> empty_state.twig) und bekommt die Antwort
     * über den Kontext des `include`. Deshalb wird hier wirklich gerendert und
     * nicht nur die Übergabe geprüft.
     */
    public function testTheRenderedListFollowsTheDecisionDownIntoTheEmptyState(): void
    {
        $this->actAsManager();
        $forManager = $this->renderIndex();
        self::assertStringContainsString('Termin erstellen', $forManager);
        self::assertStringContainsString('Neue Termine legst du', $forManager);

        $this->actAsMember();
        $forMember = $this->renderIndex();
        self::assertStringNotContainsString('Termin erstellen', $forMember);
        self::assertStringNotContainsString('Neue Termine legst du', $forMember);
    }

    /**
     * Der Wächter: Eine neue Stelle in den Terminvorlagen soll die Regel nicht
     * ein drittes Mal aus der Sitzung zusammensetzen.
     */
    public function testNoEventTemplateReadsTheSessionFlagItself(): void
    {
        $directory = dirname(__DIR__, 2) . '/templates/events';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));

        $offenders = [];
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'twig') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            foreach (explode("\n", $source) as $index => $line) {
                if (str_contains($line, 'session.can_manage_events')) {
                    $offenders[] = $file->getFilename() . ':' . ($index + 1);
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            'Eine Terminvorlage liest das Recht selbst aus der Sitzung, statt die Antwort der Policy zu nehmen.'
        );
    }

    /** @return array<string, mixed> */
    private function detailData(Event $event): array
    {
        $captured = [];
        $controller = $this->eventController(['view' => $this->capturingTwig($captured)]);
        $controller->detail(
            $this->makeRequest('GET', '/events/' . $event->id),
            $this->makeResponse(),
            ['id' => (string) $event->id]
        );

        self::assertArrayHasKey('can_edit_event', $captured);

        return $captured;
    }

    /** Die Terminseite als Terminplan, ohne Termine - dort steht der Leerzustand. */
    private function renderIndex(): string
    {
        $_SERVER['REQUEST_URI'] = '/events?view=plan';
        $controller = $this->eventController(['view' => $this->createAppTwig('/events')]);
        $response = $controller->index(
            $this->makeRequest('GET', '/events')->withQueryParams(['view' => 'plan']),
            $this->makeResponse()
        );

        return (string) $response->getBody();
    }

    /** @return array<string, mixed> */
    private function indexData(): array
    {
        $_SERVER['REQUEST_URI'] = '/events';
        $captured = [];
        $controller = $this->eventController(['view' => $this->capturingTwig($captured)]);
        $controller->index($this->makeRequest('GET', '/events'), $this->makeResponse());

        self::assertArrayHasKey('can_manage_events', $captured);

        return $captured;
    }

    /** @param array<string, mixed> $captured */
    private function capturingTwig(array &$captured): Twig
    {
        $twig = $this->createStub(Twig::class);
        $twig->method('render')->willReturnCallback(
            function ($response, string $template, array $data) use (&$captured): ResponseInterface {
                $captured = $data;
                return $response;
            }
        );

        return $twig;
    }

    private function event(): Event
    {
        $event = Event::create([
            'title' => 'Dienstagsprobe',
            'starts_at' => '2027-03-02 19:00:00',
            'ends_at' => '2027-03-02 21:00:00',
            'location' => 'Pfarrsaal',
        ]);

        return $this->openToEveryone($event);
    }

    private function actAsMember(): void
    {
        $_SESSION = ['user_id' => (int) $this->person->id];
    }

    private function actAsManager(): void
    {
        $_SESSION = [
            'user_id' => (int) $this->person->id,
            'can_manage_events' => true,
        ];
    }
}
