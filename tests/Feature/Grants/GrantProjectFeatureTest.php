<?php

declare(strict_types=1);

namespace Tests\Feature\Grants;

use App\Controllers\GrantProjectController;
use App\Models\Attachment;
use App\Models\Finance;
use App\Models\FinanceAccount;
use App\Models\FinanceGroup;
use App\Models\GrantItem;
use App\Models\GrantProject;
use App\Models\GrantProjectPlanItem;
use App\Persistence\GrantPersistence;
use App\Policies\GrantPolicy;
use App\Policies\NewsletterPolicy;
use App\Policies\SponsoringPolicy;
use App\Policies\TaskPolicy;
use App\Queries\GrantQuery;
use App\Services\AttachmentAccessRegistry;
use App\Services\AttachmentStore;
use App\Services\Files\FileResponseFactory;
use App\Services\Files\FileStorageRegistry;
use App\Services\Files\LocalFileStorage;
use App\Services\Grants\GrantInvoiceArchiveService;
use App\Services\Grants\GrantItemResolver;
use App\Services\Grants\GrantSettlementService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\UploadedFile;
use Slim\Views\Twig;
use Tests\Feature\TestHttpHelpers;
use Tests\Unit\Bootstrap;

/**
 * Förderprojekte: anlegen, ändern, löschen, Kostenplan, Anhänge und Zugriff darauf.
 */
final class GrantProjectFeatureTest extends TestCase
{
    use TestHttpHelpers;
    use PortalPackageFixture;

    private static int $number = 977000;

    /** @var array<string, mixed> */
    private array $rendered = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        $_SESSION = [];
        $this->rendered = [];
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

    public function testCreateStoresProjectWithOptionalDatesAndNotes(): void
    {
        $group = $this->group('Konzertreise');

        $response = $this->post('create', [
            'name' => '  Orgelkonzert  ',
            'finance_group_id' => (string) $group->id,
            'start_date' => '2026-03-01',
            'end_date' => '2026-06-30',
            'notes' => 'Antrag Land',
        ]);

        $project = GrantProject::query()->where('finance_group_id', $group->id)->firstOrFail();
        $this->assertRedirect($response, '/grants/projects/' . $project->id);
        $this->assertSame('Orgelkonzert', $project->name);
        $this->assertSame('2026-03-01', $project->start_date->format('Y-m-d'));
        $this->assertSame('Antrag Land', $project->notes);
    }

    public function testCreateRejectsEmptyNameAndBadDates(): void
    {
        $group = $this->group('G');

        $this->post('create', ['name' => ' ', 'finance_group_id' => (string) $group->id]);
        $this->assertSame('Name ist ein Pflichtfeld.', $_SESSION['error']);

        $this->post('create', [
            'name' => 'X',
            'finance_group_id' => (string) $group->id,
            'start_date' => '2026-07-01',
            'end_date' => '2026-06-01',
        ]);
        $this->assertSame('Das Enddatum liegt vor dem Startdatum.', $_SESSION['error']);

        $this->post('create', ['name' => 'X', 'finance_group_id' => (string) $group->id, 'start_date' => '2026-13-45']);
        $this->assertSame('Ungültiges Datum.', $_SESSION['error']);

        $this->assertSame(0, GrantProject::query()->where('finance_group_id', $group->id)->count());
    }

    public function testGroupWithProjectIsRejected(): void
    {
        $group = $this->group('Belegt');
        $existing = GrantProject::create(['name' => 'Erstes', 'finance_group_id' => $group->id]);

        $this->post('create', ['name' => 'Zweites', 'finance_group_id' => (string) $group->id]);

        $this->assertSame('Diese Gruppe gehört schon zu einem Förderprojekt.', $_SESSION['error']);
        $this->assertSame(1, GrantProject::query()->where('finance_group_id', $group->id)->count());
        $this->assertSame((int) $existing->id, (int) GrantProject::query()->where('finance_group_id', $group->id)->value('id'));
    }

    public function testGroupWithItemIsRejected(): void
    {
        $group = $this->group('Mit Posten');
        $group->grant_item_id = $this->item('Bus')->id;
        $group->save();

        $this->post('create', ['name' => 'Projekt', 'finance_group_id' => (string) $group->id]);

        $this->assertSame(
            'Diese Gruppe ist einem Posten zugeordnet. Die Zuordnung muss zuerst entfernt werden.',
            $_SESSION['error']
        );
        $this->assertSame(0, GrantProject::query()->where('finance_group_id', $group->id)->count());
    }

    public function testIndexOffersOnlyFreeGroupsAndTotals(): void
    {
        $free = $this->group('Frei');
        $taken = $this->group('Vergeben');
        GrantProject::create(['name' => 'P', 'finance_group_id' => $taken->id]);
        $withItem = $this->group('Postengruppe');
        $withItem->grant_item_id = $this->item('Bus')->id;
        $withItem->save();

        $this->controller()->index($this->makeRequest('GET', '/grants/projects'), $this->makeResponse());

        $ids = $this->rendered['data']['free_groups']->pluck('id')->all();
        $this->assertContains($free->id, $ids);
        $this->assertNotContains($taken->id, $ids);
        $this->assertNotContains($withItem->id, $ids);
    }

    public function testUpdateChangesMasterDataButNotTheGroup(): void
    {
        $group = $this->group('G');
        $project = GrantProject::create(['name' => 'Alt', 'finance_group_id' => $group->id]);

        $response = $this->post('update', ['name' => 'Neu', 'notes' => 'Notiz', 'finance_group_id' => '1'], (int) $project->id);

        $this->assertRedirect($response, '/grants/projects/' . $project->id);
        $fresh = $project->fresh();
        $this->assertSame('Neu', $fresh->name);
        $this->assertSame('Notiz', $fresh->notes);
        $this->assertSame((int) $group->id, (int) $fresh->finance_group_id);
    }

    public function testDeleteRemovesPlanAndAttachmentsButNeverBookings(): void
    {
        $group = $this->group('G');
        $project = GrantProject::create(['name' => 'Weg', 'finance_group_id' => $group->id]);
        $item = $this->item('Bus');
        GrantProjectPlanItem::create([
            'grant_project_id' => $project->id,
            'grant_item_id' => $item->id,
            'planned_amount' => '5.00',
            'sort_order' => 1,
        ]);
        $attachment = $this->attachment((int) $project->id);
        $other = $this->attachment((int) $project->id + 100000);
        $finance = $this->expense();
        $finance->groups()->attach($group->id);

        $response = $this->post('delete', [], (int) $project->id);

        $this->assertRedirect($response, '/grants/projects');
        $this->assertNull(GrantProject::query()->find($project->id));
        $this->assertSame(0, GrantProjectPlanItem::query()->where('grant_project_id', $project->id)->count());
        $this->assertNull(Attachment::query()->find($attachment->id));
        $this->assertNotNull(Attachment::query()->find($other->id));
        $this->assertNotNull(Finance::query()->find($finance->id));
        $this->assertNotNull(FinanceGroup::query()->find($group->id));
    }

    public function testFailingAttachmentCleanupAfterDeleteIsLoggedAndFlashedInsteadOfCrashing(): void
    {
        $project = $this->project();
        [$logger, $handler] = $this->logger();
        $failing = new class (new \Psr\Log\NullLogger()) extends \App\Services\EntityAttachmentService {
            public function deleteAllForEntities(string $entityType, array $entityIds): int
            {
                throw new \RuntimeException('Platte voll');
            }
        };
        $query = new GrantQuery();
        $controller = new GrantProjectController(
            $this->createStub(Twig::class),
            $query,
            new GrantPersistence($query),
            new GrantSettlementService(new GrantItemResolver()),
            $failing,
            new GrantPolicy($_SESSION),
            $this->archiveService(),
            new FileResponseFactory(new FileStorageRegistry(new LocalFileStorage(sys_get_temp_dir()))),
            $this->portalPackageService(),
            $logger
        );

        $response = $controller->delete(
            $this->makeRequest('POST', '/grants/projects/' . $project->id . '/delete'),
            $this->makeResponse(),
            ['id' => (string) $project->id]
        );

        $this->assertRedirect($response, '/grants/projects');
        $this->assertNull(GrantProject::query()->find($project->id));
        $record = $this->recordFor($handler, 'grant_project.delete.attachments_failed');
        $this->assertNotNull($record);
        $this->assertInstanceOf(\RuntimeException::class, $record->context['exception']);
        $this->assertArrayHasKey('error', $_SESSION);
        $this->assertArrayNotHasKey('success', $_SESSION);
    }

    public function testPlanReplacesAllRowsAndIgnoresEmptyRows(): void
    {
        $project = $this->project();
        $bus = $this->item('Bus');
        $hall = $this->item('Halle');
        GrantProjectPlanItem::create([
            'grant_project_id' => $project->id,
            'grant_item_id' => $hall->id,
            'planned_amount' => '9.00',
            'sort_order' => 1,
        ]);

        $hotel = $this->item('Hotel');

        $response = $this->post('savePlan', ['items' => [
            ['grant_item_id' => (string) $bus->id, 'planned_amount' => '1.234,50', 'note' => 'Hinfahrt'],
            ['grant_item_id' => '', 'planned_amount' => '', 'note' => ''],
            ['grant_item_id' => (string) $hotel->id, 'planned_amount' => '200', 'note' => ''],
        ]], (int) $project->id);

        $this->assertRedirect($response, '/grants/projects/' . $project->id);
        $rows = GrantProjectPlanItem::query()->where('grant_project_id', $project->id)->orderBy('sort_order')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('1234.50', (string) $rows[0]->planned_amount);
        $this->assertSame('Hinfahrt', $rows[0]->note);
        $this->assertSame('200.00', (string) $rows[1]->planned_amount);
        $this->assertNull($rows[1]->note);
        $this->assertSame(
            [(int) $bus->id, (int) $hotel->id],
            $rows->pluck('grant_item_id')->map(static fn ($v): int => (int) $v)->all()
        );
    }

    /**
     * Derselbe Posten zweimal im Plan wird abgewiesen, und zwar bevor
     * irgendetwas geschrieben ist - der bestehende Plan bleibt also stehen.
     *
     * Die Plantabelle bietet jede Zeile mit derselben vollen Postenauswahl an;
     * denselben Posten zweimal zu wählen ist deshalb ein naheliegender
     * Fehlgriff, kein Angriff. Entschieden in der Nacharbeit zu Review-Lauf 111.
     */
    public function testDuplicateItemInThePlanIsRejected(): void
    {
        $project = $this->project();
        $bus = $this->item('Bus');
        $hall = $this->item('Halle');
        GrantProjectPlanItem::create([
            'grant_project_id' => $project->id,
            'grant_item_id' => $hall->id,
            'planned_amount' => '9.00',
            'sort_order' => 1,
        ]);

        $response = $this->post('savePlan', ['items' => [
            ['grant_item_id' => (string) $bus->id, 'planned_amount' => '10', 'note' => 'Hinfahrt'],
            ['grant_item_id' => (string) $bus->id, 'planned_amount' => '20', 'note' => 'Rückfahrt'],
        ]], (int) $project->id);

        $this->assertRedirect($response, '/grants/projects/' . $project->id);
        $this->assertSame('Ein Posten steht zweimal im Plan.', $_SESSION['error']);
        $this->assertArrayNotHasKey('success', $_SESSION);

        $rows = GrantProjectPlanItem::query()->where('grant_project_id', $project->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame((int) $hall->id, (int) $rows[0]->grant_item_id);
        $this->assertSame('9.00', (string) $rows[0]->planned_amount);
    }

    public function testNegativeOrInvalidAmountSavesNothing(): void
    {
        $project = $this->project();
        $bus = $this->item('Bus');
        GrantProjectPlanItem::create([
            'grant_project_id' => $project->id,
            'grant_item_id' => $bus->id,
            'planned_amount' => '9.00',
            'sort_order' => 1,
        ]);

        foreach (['-5', 'abc', '1e5'] as $amount) {
            $this->post('savePlan', ['items' => [
                ['grant_item_id' => (string) $bus->id, 'planned_amount' => '1', 'note' => ''],
                ['grant_item_id' => (string) $bus->id, 'planned_amount' => $amount, 'note' => ''],
            ]], (int) $project->id);
            $this->assertSame('Der Betrag muss eine Zahl ab 0 sein.', $_SESSION['error'], $amount);
        }

        $rows = GrantProjectPlanItem::query()->where('grant_project_id', $project->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('9.00', (string) $rows[0]->planned_amount);
    }

    public function testAmountWithoutItemIsRejected(): void
    {
        $project = $this->project();

        $this->post('savePlan', ['items' => [['grant_item_id' => '', 'planned_amount' => '5', 'note' => '']]], (int) $project->id);

        $this->assertSame('Zu jedem Betrag gehört ein Posten.', $_SESSION['error']);
        $this->assertSame(0, GrantProjectPlanItem::query()->where('grant_project_id', $project->id)->count());
    }

    public function testHiddenItemIsRejectedUnlessAlreadyInThePlan(): void
    {
        $project = $this->project();
        $hidden = $this->item('Alt', false);

        $this->post('savePlan', ['items' => [
            ['grant_item_id' => (string) $hidden->id, 'planned_amount' => '5', 'note' => ''],
        ]], (int) $project->id);
        $this->assertSame('Ein ausgeblendeter Posten kann nicht neu in den Plan.', $_SESSION['error']);
        $this->assertSame(0, GrantProjectPlanItem::query()->where('grant_project_id', $project->id)->count());

        GrantProjectPlanItem::create([
            'grant_project_id' => $project->id,
            'grant_item_id' => $hidden->id,
            'planned_amount' => '5.00',
            'sort_order' => 1,
        ]);
        $_SESSION = [];
        $this->post('savePlan', ['items' => [
            ['grant_item_id' => (string) $hidden->id, 'planned_amount' => '7', 'note' => ''],
        ]], (int) $project->id);
        $this->assertArrayHasKey('success', $_SESSION);
        $this->assertSame(
            '7.00',
            (string) GrantProjectPlanItem::query()->where('grant_project_id', $project->id)->value('planned_amount')
        );
    }

    public function testDetailShowsSettlementAndSelectableItemsIncludeHiddenPlanItem(): void
    {
        $project = $this->project();
        $active = $this->item('Aktiv');
        $hiddenInPlan = $this->item('AltImPlan', false);
        $hiddenOther = $this->item('AltSonst', false);
        GrantProjectPlanItem::create([
            'grant_project_id' => $project->id,
            'grant_item_id' => $hiddenInPlan->id,
            'planned_amount' => '5.00',
            'sort_order' => 1,
        ]);

        $this->controller()->detail(
            $this->makeRequest('GET', '/grants/projects/' . $project->id),
            $this->makeResponse(),
            ['id' => (string) $project->id]
        );

        $data = $this->rendered['data'];
        $ids = $data['selectable_items']->pluck('id')->all();
        $this->assertContains($active->id, $ids);
        $this->assertContains($hiddenInPlan->id, $ids);
        $this->assertNotContains($hiddenOther->id, $ids);
        $this->assertSame('5.00', $data['overview']->plannedTotal);
    }

    public function testPagesRenderPlanEditorSettlementAndFreeGroups(): void
    {
        $project = $this->project();
        $hidden = $this->item('Alt', false);
        $active = $this->item('Aktiv');
        GrantProjectPlanItem::create([
            'grant_project_id' => $project->id,
            'grant_item_id' => $hidden->id,
            'planned_amount' => '1234.50',
            'note' => 'Zweiter Bus',
            'sort_order' => 1,
        ]);
        $free = $this->group('Freie Gruppe');
        $twig = new \Twig\Environment(new \Twig\Loader\ChainLoader([
            new \Twig\Loader\ArrayLoader(['layout.twig' => '{% block content %}{% endblock %}']),
            new \Twig\Loader\FilesystemLoader(dirname(__DIR__, 3) . '/templates'),
        ]));

        $this->controller()->detail(
            $this->makeRequest('GET', '/grants/projects/' . $project->id),
            $this->makeResponse(),
            ['id' => (string) $project->id]
        );
        $html = $twig->render('grants/project.twig', $this->rendered['data']);

        $this->assertStringContainsString('action="/grants/projects/' . $project->id . '/plan"', $html);
        $this->assertStringContainsString('value="1234,50"', $html);
        $this->assertStringContainsString('value="' . $hidden->id . '" selected>', $html);
        $this->assertStringContainsString($hidden->name . ' (ausgeblendet)', $html);
        $this->assertStringContainsString('name="items[1][grant_item_id]"', $html);
        $this->assertStringContainsString('name="items[__INDEX__][grant_item_id]"', $html);
        $this->assertStringContainsString('1.234,50 €', $html);

        $this->controller()->index($this->makeRequest('GET', '/grants/projects'), $this->makeResponse());
        $list = $twig->render('grants/projects.twig', $this->rendered['data']);
        $this->assertStringContainsString('href="/grants/projects/' . $project->id . '"', $list);
        $this->assertStringContainsString('>' . $free->name . '</option>', $list);
        $this->assertStringContainsString('value="' . $active->id . '"', $html);
    }

    /**
     * Den Hinweis teilen sich Übersicht und Abrechnung. Ein Anteil gibt es nur in der Übersicht;
     * in der Abrechnung führte der Satz „Auf sie wirkt kein Anteil“ in die Irre.
     */
    public function testSettlementHintSpeaksOfTheSumAndNotOfAShare(): void
    {
        $project = $this->project();
        $expense = $this->expense();
        $expense->groups()->sync([$project->finance_group_id]);
        $twig = new \Twig\Environment(new \Twig\Loader\ChainLoader([
            new \Twig\Loader\ArrayLoader(['layout.twig' => '{% block content %}{% endblock %}']),
            new \Twig\Loader\FilesystemLoader(dirname(__DIR__, 3) . '/templates'),
        ]));

        $this->controller()->detail(
            $this->makeRequest('GET', '/grants/projects/' . $project->id),
            $this->makeResponse(),
            ['id' => (string) $project->id]
        );
        $html = $twig->render('grants/project.twig', $this->rendered['data']);

        $this->assertMatchesRegularExpression('/1\s+Ausgabe ohne Posten/', $html);
        $this->assertStringContainsString('in der Summe der Abrechnung nicht enthalten', $html);
        $this->assertStringNotContainsString('kein Anteil', $html);
    }

    public function testDetailOfMissingProjectRedirectsToTheList(): void
    {
        $response = $this->controller()->detail(
            $this->makeRequest('GET', '/grants/projects/999999999'),
            $this->makeResponse(),
            ['id' => '999999999']
        );

        $this->assertRedirect($response, '/grants/projects');
        $this->assertArrayHasKey('error', $_SESSION);
    }

    public function testUploadStoresAttachmentAtTheProjectAndDeleteRemovesOnlyThatOne(): void
    {
        $project = $this->project();
        $path = tempnam(sys_get_temp_dir(), 'grant');
        file_put_contents($path, "%PDF-1.4\n%test\n");
        $upload = new UploadedFile($path, 'Voranschlag.pdf', 'application/pdf', (int) filesize($path), UPLOAD_ERR_OK);

        $request = $this->makeRequest('POST', '/grants/projects/' . $project->id . '/attachments')
            ->withUploadedFiles(['attachments' => [$upload]]);
        $response = $this->controller()->uploadAttachment($request, $this->makeResponse(), ['id' => (string) $project->id]);

        $this->assertRedirect($response, '/grants/projects/' . $project->id);
        $stored = Attachment::query()
            ->where('entity_type', GrantProject::ENTITY_TYPE)
            ->where('entity_id', $project->id)
            ->get();
        $this->assertCount(1, $stored);
        $this->assertSame('Voranschlag.pdf', $stored[0]->original_name);

        $foreign = $this->attachment((int) $project->id + 100000);
        $this->post('deleteAttachment', [], (int) $project->id, (int) $foreign->id);
        $this->assertNotNull(Attachment::query()->find($foreign->id));

        $this->post('deleteAttachment', [], (int) $project->id, (int) $stored[0]->id);
        $this->assertNull(Attachment::query()->find($stored[0]->id));
    }

    public function testUploadToMissingProjectIsRefused(): void
    {
        $response = $this->controller()->uploadAttachment(
            $this->makeRequest('POST', '/grants/projects/999999999/attachments'),
            $this->makeResponse(),
            ['id' => '999999999']
        );

        $this->assertRedirect($response, '/grants/projects');
    }

    public function testRegistryGrantsProjectAttachmentsOnlyWithTheGrantRightAndModule(): void
    {
        $attachment = $this->attachment(1, GrantProject::ENTITY_TYPE);

        $_SESSION = ['can_manage_grants' => true];
        $this->assertTrue($this->registry(['grants' => true])->mayAccess($attachment));
        $this->assertFalse($this->registry(['grants' => false])->mayAccess($attachment));

        $_SESSION = ['can_manage_finances' => true, 'can_read_finances' => true];
        $this->assertFalse($this->registry(['grants' => true])->mayAccess($attachment));
    }

    public function testAllProjectRoutesSitInsideTheGrantGroup(): void
    {
        $routes = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Routes.php');
        $start = (int) strpos($routes, "'/grants',");
        $end = (int) strpos($routes, 'requiresGrantManagement', $start);
        $block = substr($routes, $start, $end - $start);

        foreach (
            [
                "get('/projects'", "post('/projects'", "get('/projects/{id:[0-9]+}'",
                "post('/projects/{id:[0-9]+}/update'", "post('/projects/{id:[0-9]+}/delete'",
                "post('/projects/{id:[0-9]+}/plan'", "'/projects/{id:[0-9]+}/attachments'",
                "'/projects/{id:[0-9]+}/attachments/{attachment_id:[0-9]+}/delete'",
            ] as $route
        ) {
            $this->assertStringContainsString($route, $block);
        }
    }

    /** @param array<string, bool> $modules */
    private function registry(array $modules): AttachmentAccessRegistry
    {
        return new AttachmentAccessRegistry(
            new SponsoringPolicy($_SESSION),
            new TaskPolicy($_SESSION),
            $modules,
            new NewsletterPolicy($_SESSION),
            $_SESSION
        );
    }

    private function controller(): GrantProjectController
    {
        $view = $this->createStub(Twig::class);
        $view->method('render')->willReturnCallback(
            function (ResponseInterface $response, string $template, array $data = []): ResponseInterface {
                $this->rendered = ['template' => $template, 'data' => $data];

                return $response;
            }
        );
        $query = new GrantQuery();

        return new GrantProjectController(
            $view,
            $query,
            new GrantPersistence($query),
            new GrantSettlementService(new GrantItemResolver()),
            $this->attachmentService(),
            new GrantPolicy($_SESSION),
            $this->archiveService(),
            new FileResponseFactory(new FileStorageRegistry(new LocalFileStorage(sys_get_temp_dir()))),
            $this->portalPackageService()
        );
    }

    private function archiveService(): GrantInvoiceArchiveService
    {
        return new GrantInvoiceArchiveService(
            new \App\Services\Grants\GrantAttachmentFiles(AttachmentStore::fromEnvironment(), new \Psr\Log\NullLogger())
        );
    }

    /** @param array<string, mixed> $body */
    private function post(string $method, array $body, ?int $id = null, ?int $attachmentId = null): ResponseInterface
    {
        $request = $this->makeRequest('POST', '/grants/projects', $body);
        if ($id === null) {
            return $this->controller()->{$method}($request, $this->makeResponse());
        }
        $args = ['id' => (string) $id];
        if ($attachmentId !== null) {
            $args['attachment_id'] = (string) $attachmentId;
        }

        return $this->controller()->{$method}($request, $this->makeResponse(), $args);
    }

    private function item(string $name, bool $active = true): GrantItem
    {
        return GrantItem::create([
            'name' => $name . ' ' . self::$number++,
            'sort_order' => 900 + self::$number % 100,
            'is_active' => $active,
        ]);
    }

    private function group(string $name): FinanceGroup
    {
        return FinanceGroup::create(['name' => $name . ' ' . self::$number++]);
    }

    private function project(): GrantProject
    {
        return GrantProject::create(['name' => 'P ' . self::$number++, 'finance_group_id' => $this->group('PG')->id]);
    }

    private function attachment(int $entityId, string $type = GrantProject::ENTITY_TYPE): Attachment
    {
        return Attachment::create([
            'entity_type' => $type,
            'entity_id' => $entityId,
            'filename' => 'seed_' . self::$number++,
            'original_name' => 'Angebot.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 3,
            'file_content' => 'abc',
        ]);
    }

    private function expense(): Finance
    {
        return Finance::create([
            'running_number' => self::$number++,
            'invoice_date' => '2026-03-01',
            'description' => 'Projekt-Test',
            'type' => Finance::TYPE_EXPENSE,
            'amount' => '10.00',
            'payment_method' => Finance::PAYMENT_METHOD_CASH,
            'finance_account_id' => FinanceAccount::query()->firstOrFail()->id,
        ]);
    }
}
