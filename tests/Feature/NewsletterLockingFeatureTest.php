<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\NewsletterController;
use App\Models\Newsletter;
use App\Navigation\NavigationBuilder;
use App\Navigation\NavigationContext;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Policies\NewsletterPolicy;
use App\Services\EntityAttachmentService;
use App\Services\HtmlSanitizer;
use App\Services\NewsletterAttachmentService;
use App\Services\Mailer;
use App\Services\MailQueueService;
use App\Services\NameFormatterService;
use App\Services\NewsletterLockingService;
use App\Services\NewsletterMailRenderer;
use App\Services\NewsletterPlaceholderService;
use App\Services\NewsletterRecipientService;
use App\Services\NewsletterService;
use App\Util\PasswordHasher;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Die Bearbeitungssperre eines Newsletters muss auch dann halten, wenn zwei
 * Requests gleichzeitig eintreffen und beide einen Stand vor der Sperre gelesen
 * haben.
 */
final class NewsletterLockingFeatureTest extends TestCase
{
    use TestHttpHelpers;
    use TwigViewStubs;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        $_SESSION = [];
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

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(6));

        return User::create([
            'email' => "lock_{$suffix}@example.test",
            'password' => PasswordHasher::hash('secret'),
            'first_name' => 'Sperr',
            'last_name' => 'Test',
            'is_active' => 1,
        ]);
    }

    private function createDraft(User $creator): Newsletter
    {
        $project = Project::create(['name' => 'Sperr-Projekt ' . bin2hex(random_bytes(4))]);

        return Newsletter::create([
            'project_id' => $project->id,
            'title' => 'Gesperrter Entwurf',
            'content_html' => '<p>Inhalt</p>',
            'status' => Newsletter::STATUS_DRAFT,
            'created_by' => $creator->id,
        ]);
    }

    /** Wer den Editor schließt, gibt die eigene Sperre frei - nie die einer anderen Person. */
    public function testLeavingTheEditorReleasesOnlyTheOwnLock(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $draft = $this->createDraft($owner);
        $service = new NewsletterLockingService();
        $this->assertTrue($service->acquireLock($draft, (int) $owner->id));
        $release = function (int $userId) use ($service, $draft): int {
            $_SESSION = ['user_id' => $userId, 'can_manage_newsletters' => true];
            $request = $this->makeRequest('POST', '/newsletters/' . $draft->id . '/release-lock')
                ->withAttribute('id', (string) $draft->id);

            return $this->newsletterController($service)->releaseLock($request, $this->makeResponse())->getStatusCode();
        };

        $this->assertSame(200, $release((int) $other->id));
        $this->assertSame((int) $owner->id, (int) $draft->fresh()?->locked_by);

        $this->assertSame(200, $release((int) $owner->id));
        $this->assertNull($draft->fresh()?->locked_by);
    }

    public function testASecondWriterCannotOverwriteAnActiveLock(): void
    {
        $userA = $this->createUser();
        $userB = $this->createUser();
        $draft = $this->createDraft($userA);

        // Beide Requests haben den Newsletter geladen, bevor irgendjemand
        // gesperrt hat - beide Instanzen sehen "nicht gesperrt".
        $forUserA = Newsletter::findOrFail($draft->id);
        $forUserB = Newsletter::findOrFail($draft->id);

        $service = new NewsletterLockingService();

        $this->assertTrue($service->acquireLock($forUserA, (int) $userA->id));
        $this->assertFalse(
            $service->acquireLock($forUserB, (int) $userB->id),
            'Eine fremde, gültige Sperre darf nicht übernommen werden.'
        );

        $stored = Newsletter::findOrFail($draft->id);
        $this->assertSame((int) $userA->id, (int) $stored->locked_by);
    }

    public function testTheOwnerCanRenewItsOwnLock(): void
    {
        $userA = $this->createUser();
        $draft = $this->createDraft($userA);

        $service = new NewsletterLockingService();

        $this->assertTrue($service->acquireLock($draft, (int) $userA->id));
        $this->assertTrue(
            $service->acquireLock($draft, (int) $userA->id),
            'Der Inhaber muss seine eigene Sperre verlängern können.'
        );
        $this->assertSame((int) $userA->id, (int) Newsletter::findOrFail($draft->id)->locked_by);
    }

    public function testAnExpiredLockIsTakenOverByTheNextWriter(): void
    {
        $userA = $this->createUser();
        $userB = $this->createUser();
        $draft = $this->createDraft($userA);

        $draft->update([
            'locked_by' => $userA->id,
            'locked_at' => Carbon::now()->subHours(2),
        ]);

        $service = new NewsletterLockingService();

        $this->assertTrue(
            $service->acquireLock(Newsletter::findOrFail($draft->id), (int) $userB->id),
            'Eine abgelaufene Sperre darf übernommen werden.'
        );
        $this->assertSame((int) $userB->id, (int) Newsletter::findOrFail($draft->id)->locked_by);
    }

    public function testReleasingALockClearsBothColumns(): void
    {
        $userA = $this->createUser();
        $draft = $this->createDraft($userA);

        $service = new NewsletterLockingService();
        $service->acquireLock($draft, (int) $userA->id);
        $service->releaseLock($draft);

        $stored = Newsletter::findOrFail($draft->id);
        $this->assertNull($stored->locked_by);
        $this->assertNull($stored->locked_at);
    }

    /**
     * Baut den Controller mit derselben vollständigen Twig-Umgebung wie die
     * übrigen Feature-Tests, weil edit() die echte Seite samt Layout und
     * Navigation rendert.
     */
    private function newsletterController(NewsletterLockingService $lockingService): NewsletterController
    {
        $twig = Twig::create(dirname(__DIR__, 2) . '/templates');
        $environment = $twig->getEnvironment();
        $environment->addFilter(new TwigFilter(
            'person_name',
            static fn(mixed $person): string => (new NameFormatterService())->formatPerson($person)
        ));
        $environment->addGlobal('session', $_SESSION);
        $environment->addGlobal('app_settings', []);
        $environment->addGlobal('current_path', '/newsletters');
        $this->registerMailBadgeStub($environment);
        $environment->addFunction(new TwigFunction('asset_path', static fn(string $path): string => $path));
        $environment->addFunction(new TwigFunction(
            'navigation',
            static function (string $activeNav = ''): array {
                $context = NavigationContext::fromSession($_SESSION, [], '/newsletters', $activeNav);

                return (new NavigationBuilder())->build($context);
            }
        ));

        return new NewsletterController(
            $twig,
            new NewsletterService(
                new NewsletterRecipientService(),
                new Mailer(new NullLogger()),
                new HtmlSanitizer(),
                new MailQueueService(),
                new NullLogger(),
                new NewsletterPlaceholderService(new NameFormatterService()),
                new NewsletterMailRenderer($twig),
                new NewsletterAttachmentService()
            ),
            $lockingService,
            new NewsletterRecipientService(),
            new HtmlSanitizer(),
            new NullLogger(),
            new NameFormatterService(),
            new NewsletterPlaceholderService(new NameFormatterService()),
            new MailQueueService(),
            new NewsletterMailRenderer($twig),
            new NewsletterPolicy($_SESSION),
            new EntityAttachmentService(new NullLogger()),
            new NewsletterAttachmentService()
        );
    }

    /**
     * Zwischen der Prüfung und dem Setzen der Sperre liegt ein Zeitfenster: Ist
     * die Sperre in diesem Moment an jemand anderen gegangen, darf der Controller
     * die Bearbeitungsseite nicht trotzdem ausliefern.
     */
    public function testEditRefusesWhenTheLockWasTakenBetweenCheckAndAcquire(): void
    {
        $userA = $this->createUser();
        $userB = $this->createUser();
        $draft = $this->createDraft($userA);

        $lockingService = $this->createStub(NewsletterLockingService::class);
        $lockingService->method('canEdit')->willReturn(true);
        $lockingService->method('acquireLock')->willReturn(false);

        $_SESSION['user_id'] = (int) $userB->id;
        $_SESSION['can_manage_newsletters'] = true;

        $response = $this->newsletterController($lockingService)->edit(
            $this->makeRequest('GET', '/newsletters/' . $draft->id . '/edit')
                ->withAttribute('id', (string) $draft->id),
            $this->makeResponse()
        );

        $this->assertSame(423, $response->getStatusCode());
    }

    /**
     * Dasselbe Zeitfenster beim Versand: Wer die Sperre nicht bekommen hat, darf
     * den Newsletter nicht verschicken.
     */
    public function testSendRefusesWhenTheLockCannotBeAcquired(): void
    {
        $userA = $this->createUser();
        $userB = $this->createUser();
        $draft = $this->createDraft($userA);

        $lockingService = $this->createStub(NewsletterLockingService::class);
        $lockingService->method('canEdit')->willReturn(true);
        $lockingService->method('isLockedBy')->willReturn(false);
        $lockingService->method('acquireLock')->willReturn(false);

        $_SESSION['user_id'] = (int) $userB->id;
        $_SESSION['can_manage_newsletters'] = true;

        $response = $this->newsletterController($lockingService)->send(
            $this->makeRequest('POST', '/newsletters/' . $draft->id . '/send')
                ->withHeader('Accept', 'application/json')
                ->withAttribute('id', (string) $draft->id),
            $this->makeResponse()
        );

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(
            Newsletter::STATUS_DRAFT,
            Newsletter::findOrFail($draft->id)->status,
            'Ohne Sperre darf der Versand den Status nicht verändern.'
        );
    }

    /**
     * Eine abgelaufene Sperre ist keine Sperre - acquireLock() sieht das seit
     * jeher so, und der Test darüber hält es fest. Das Löschen las dagegen nur
     * die beiden Spalten und hielt einen liegengebliebenen Entwurf damit
     * dauerhaft fest: bearbeiten und versenden durfte ihn jeder, löschen
     * niemand mehr.
     */
    public function testAnExpiredLockDoesNotBlockDeletion(): void
    {
        $userA = $this->createUser();
        $userB = $this->createUser();
        $draft = $this->createDraft($userA);

        $draft->update([
            'locked_by' => $userA->id,
            'locked_at' => Carbon::now()->subHours(2),
        ]);

        $_SESSION['user_id'] = (int) $userB->id;
        $_SESSION['can_manage_newsletters'] = true;

        $response = $this->newsletterController(new NewsletterLockingService())->deleteDraft(
            $this->makeRequest('POST', '/newsletters/' . $draft->id . '/delete')
                ->withAttribute('id', (string) $draft->id),
            $this->makeResponse()
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertNull(
            Newsletter::find($draft->id),
            'Ein Entwurf mit abgelaufener Sperre muss sich löschen lassen.'
        );
    }

    /**
     * Gegenprobe zum Test darüber: Solange die Sperre gilt, bleibt der Entwurf
     * für alle anderen unantastbar.
     */
    public function testAnActiveLockStillBlocksDeletionByAnotherPerson(): void
    {
        $userA = $this->createUser();
        $userB = $this->createUser();
        $draft = $this->createDraft($userA);

        (new NewsletterLockingService())->acquireLock($draft, (int) $userA->id);

        $_SESSION['user_id'] = (int) $userB->id;
        $_SESSION['can_manage_newsletters'] = true;

        $response = $this->newsletterController(new NewsletterLockingService())->deleteDraft(
            $this->makeRequest('POST', '/newsletters/' . $draft->id . '/delete')
                ->withAttribute('id', (string) $draft->id),
            $this->makeResponse()
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertNotNull(
            Newsletter::find($draft->id),
            'Eine gültige fremde Sperre muss das Löschen weiterhin verhindern.'
        );
    }

    /**
     * Die Sperr-Abfrage des Editors darf einen abgelaufenen Vermerk nicht als
     * laufende Bearbeitung melden - sonst zeigt die Oberfläche dauerhaft einen
     * Hinweis auf jemanden, der längst weg ist.
     */
    public function testCheckLockReportsAnExpiredLockAsFree(): void
    {
        $userA = $this->createUser();
        $userB = $this->createUser();
        $draft = $this->createDraft($userA);

        $draft->update([
            'locked_by' => $userA->id,
            'locked_at' => Carbon::now()->subHours(2),
        ]);

        $_SESSION['user_id'] = (int) $userB->id;
        $_SESSION['can_manage_newsletters'] = true;

        $response = $this->newsletterController(new NewsletterLockingService())->checkLock(
            $this->makeRequest('GET', '/newsletters/' . $draft->id . '/lock')
                ->withAttribute('id', (string) $draft->id),
            $this->makeResponse()
        );

        $payload = json_decode((string) $response->getBody(), true);

        $this->assertIsArray($payload);
        $this->assertFalse($payload['locked'], 'Eine abgelaufene Sperre ist keine Sperre.');
    }

    /**
     * Wer das höchste Rollen-Level hält, kann eine fremde Sperre aufheben - etwa
     * wenn jemand den Editor offen gelassen hat und nicht erreichbar ist. Danach
     * geht es direkt in den Editor, der die Sperre für die aufhebende Person setzt.
     */
    public function testTopLevelUserCanForceUnlockAForeignLock(): void
    {
        $userA = $this->createUser();
        $userB = $this->createUser();
        $draft = $this->createDraft($userA);
        (new NewsletterLockingService())->acquireLock($draft, (int) $userA->id);

        $_SESSION['user_id'] = (int) $userB->id;
        $_SESSION['can_manage_newsletters'] = true;
        $_SESSION['role_level'] = Role::MAX_HIERARCHY_LEVEL;

        $response = $this->newsletterController(new NewsletterLockingService())->forceUnlock(
            $this->makeRequest('POST', '/newsletters/' . $draft->id . '/force-unlock')
                ->withAttribute('id', (string) $draft->id),
            $this->makeResponse()
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/newsletters/' . $draft->id . '/edit', $response->getHeaderLine('Location'));
        $this->assertNull(Newsletter::findOrFail($draft->id)->locked_by, 'Die fremde Sperre muss weg sein.');
    }

    /**
     * Im Modal der Newsletter-Liste läuft der Knopf über fetch: Die Antwort nennt
     * das Ziel, das Modal lädt den Editor selbst nach.
     */
    public function testForceUnlockAnswersJsonCallersWithTheEditorInModalForm(): void
    {
        $userA = $this->createUser();
        $userB = $this->createUser();
        $draft = $this->createDraft($userA);
        (new NewsletterLockingService())->acquireLock($draft, (int) $userA->id);

        $_SESSION['user_id'] = (int) $userB->id;
        $_SESSION['can_manage_newsletters'] = true;
        $_SESSION['role_level'] = Role::MAX_HIERARCHY_LEVEL;

        $response = $this->newsletterController(new NewsletterLockingService())->forceUnlock(
            $this->makeRequest('POST', '/newsletters/' . $draft->id . '/force-unlock', ['is_modal' => '1'], [], [
                'X-Requested-With' => 'XMLHttpRequest',
            ])->withAttribute('id', (string) $draft->id),
            $this->makeResponse()
        );

        $payload = json_decode((string) $response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertIsArray($payload);
        $this->assertSame('/newsletters/' . $draft->id . '/edit?modal=1', $payload['redirect']);
        $this->assertNull(Newsletter::findOrFail($draft->id)->locked_by);
    }

    /**
     * Unterhalb des höchsten Levels bleibt die Sperre, was sie war: Wer nur
     * Newsletter verwaltet, darf niemandem die laufende Arbeit wegnehmen.
     */
    public function testForceUnlockIsRefusedBelowTheTopLevel(): void
    {
        $userA = $this->createUser();
        $userB = $this->createUser();
        $draft = $this->createDraft($userA);
        (new NewsletterLockingService())->acquireLock($draft, (int) $userA->id);

        $_SESSION['user_id'] = (int) $userB->id;
        $_SESSION['can_manage_newsletters'] = true;
        $_SESSION['role_level'] = Role::MAX_HIERARCHY_LEVEL - 1;

        $response = $this->newsletterController(new NewsletterLockingService())->forceUnlock(
            $this->makeRequest('POST', '/newsletters/' . $draft->id . '/force-unlock', [], [], [
                'X-Requested-With' => 'XMLHttpRequest',
            ])->withAttribute('id', (string) $draft->id),
            $this->makeResponse()
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame((int) $userA->id, (int) Newsletter::findOrFail($draft->id)->locked_by);
    }

    public function testLockedPageOffersTheUnlockButtonOnlyAtTheTopLevel(): void
    {
        $userA = $this->createUser();
        $userB = $this->createUser();
        $draft = $this->createDraft($userA);
        (new NewsletterLockingService())->acquireLock($draft, (int) $userA->id);

        $_SESSION['user_id'] = (int) $userB->id;
        $_SESSION['can_manage_newsletters'] = true;
        $unlockAction = 'action="/newsletters/' . $draft->id . '/force-unlock"';

        foreach ([Role::MAX_HIERARCHY_LEVEL => true, Role::MAX_HIERARCHY_LEVEL - 1 => false] as $level => $expected) {
            $_SESSION['role_level'] = $level;

            $response = $this->newsletterController(new NewsletterLockingService())->edit(
                $this->makeRequest('GET', '/newsletters/' . $draft->id . '/edit')
                    ->withAttribute('id', (string) $draft->id),
                $this->makeResponse()
            );

            $this->assertSame(423, $response->getStatusCode());
            $this->assertSame(
                $expected,
                str_contains((string) $response->getBody(), $unlockAction),
                "Level {$level}: Knopf " . ($expected ? 'fehlt' : 'darf nicht erscheinen')
            );
        }
    }

    /**
     * Die Grenze selbst, ohne Controller: Der Dienst beantwortet "sperrt das
     * gerade jemand anderes?" mit derselben Ablauffrist wie acquireLock().
     */
    public function testIsLockedByOtherIgnoresAnExpiredLock(): void
    {
        $userA = $this->createUser();
        $userB = $this->createUser();
        $draft = $this->createDraft($userA);

        $service = new NewsletterLockingService();

        $draft->update([
            'locked_by' => $userA->id,
            'locked_at' => Carbon::now()->subHours(2),
        ]);
        $this->assertFalse(
            $service->isLockedByOther(Newsletter::findOrFail($draft->id), (int) $userB->id),
            'Abgelaufen zählt nicht mehr als fremde Sperre.'
        );

        $draft->update(['locked_at' => Carbon::now()]);
        $this->assertTrue(
            $service->isLockedByOther(Newsletter::findOrFail($draft->id), (int) $userB->id),
            'Eine frische fremde Sperre zählt sehr wohl.'
        );
        $this->assertFalse(
            $service->isLockedByOther(Newsletter::findOrFail($draft->id), (int) $userA->id),
            'Die eigene Sperre ist keine fremde.'
        );
    }
}
