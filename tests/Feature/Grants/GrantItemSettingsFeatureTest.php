<?php

declare(strict_types=1);

namespace Tests\Feature\Grants;

use App\Controllers\GrantItemController;
use App\Models\Finance;
use App\Models\FinanceAccount;
use App\Models\FinanceGroup;
use App\Models\GrantItem;
use App\Models\GrantProject;
use App\Models\GrantProjectPlanItem;
use App\Persistence\GrantPersistence;
use App\Queries\GrantQuery;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Views\Twig;
use Tests\Feature\TestHttpHelpers;
use Tests\Unit\Bootstrap;

/**
 * Einstellungsseite der Posten: anlegen, umbenennen, ausblenden, verschieben, löschen
 * und die Zuordnung Gruppe -> Posten.
 */
final class GrantItemSettingsFeatureTest extends TestCase
{
    use TestHttpHelpers;

    private static int $number = 976000;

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

    public function testCreateAppendsItemAtTheEnd(): void
    {
        $last = (int) GrantItem::query()->max('sort_order');

        $response = $this->post('create', ['name' => '  Zubehör ' . self::$number . '  ']);

        $this->assertRedirect($response, '/grants/items');
        $this->assertArrayHasKey('success', $_SESSION);
        $item = GrantItem::query()->where('name', 'Zubehör ' . self::$number)->firstOrFail();
        $this->assertTrue($item->is_active);
        $this->assertGreaterThan($last, $item->sort_order);
    }

    public function testDuplicateNameIsRejectedWithMessage(): void
    {
        $before = GrantItem::query()->count();

        $response = $this->post('create', ['name' => 'notenkauf']);

        $this->assertRedirect($response, '/grants/items');
        $this->assertSame('Ein Posten mit diesem Namen existiert bereits.', $_SESSION['error']);
        $this->assertSame($before, GrantItem::query()->count());
    }

    public function testEmptyNameIsRejected(): void
    {
        $before = GrantItem::query()->count();

        $this->post('create', ['name' => '   ']);

        $this->assertSame('Name ist ein Pflichtfeld.', $_SESSION['error']);
        $this->assertSame($before, GrantItem::query()->count());
    }

    /** Die Spalte fasst 100 Zeichen; ein längerer Name soll eine klare Meldung geben statt eines DB-Fehlers. */
    public function testOverlongNameIsRejectedOnCreateAndRename(): void
    {
        $before = GrantItem::query()->count();
        $tooLong = str_repeat('ä', 101);

        $this->post('create', ['name' => $tooLong]);

        $this->assertSame('Der Name ist zu lang (höchstens 100 Zeichen).', $_SESSION['error']);
        $this->assertSame($before, GrantItem::query()->count());

        $item = $this->newItem('Kurz');
        unset($_SESSION['error']);
        $this->post('update', ['name' => $tooLong, 'is_active' => '1'], $item->id);

        $this->assertSame('Der Name ist zu lang (höchstens 100 Zeichen).', $_SESSION['error']);
        $this->assertSame($item->name, GrantItem::query()->findOrFail($item->id)->name);

        $this->post('create', ['name' => str_repeat('ä', 100)]);
        $this->assertSame($before + 2, GrantItem::query()->count());
    }

    public function testRenameKeepsIdAndRejectsTakenName(): void
    {
        $item = $this->newItem('Alt');
        $newName = 'Neu ' . self::$number;

        $this->post('update', ['name' => $newName, 'is_active' => '1'], $item->id);
        $this->assertSame($newName, GrantItem::query()->findOrFail($item->id)->name);

        $this->post('update', ['name' => 'Notenkauf', 'is_active' => '1'], $item->id);
        $this->assertSame('Ein anderer Posten mit diesem Namen existiert bereits.', $_SESSION['error']);
        $this->assertSame($newName, GrantItem::query()->findOrFail($item->id)->name);
    }

    public function testHidingRemovesItemFromActiveList(): void
    {
        $item = $this->newItem('Ausblenden');
        $query = new GrantQuery();
        $this->assertContains($item->id, $query->items(true)->pluck('id')->all());

        // Ohne Häkchen „aktiv“ im Formular ist der Posten ausgeblendet.
        $this->post('update', ['name' => $item->name], $item->id);

        $this->assertNotContains($item->id, $query->items(true)->pluck('id')->all());
        $this->assertContains($item->id, $query->items()->pluck('id')->all());
    }

    public function testUnusedItemCanBeDeleted(): void
    {
        $item = $this->newItem('Löschbar');

        $this->post('delete', [], $item->id);

        $this->assertArrayHasKey('success', $_SESSION);
        $this->assertNull(GrantItem::query()->find($item->id));
    }

    public function testDeleteIsRefusedForEveryKindOfUse(): void
    {
        $viaBooking = $this->newItem('Per Buchung');
        $viaGroup = $this->newItem('Per Gruppe');
        $viaPlan = $this->newItem('Per Kostenplan');

        $finance = $this->expense();
        $finance->grant_item_id = $viaBooking->id;
        $finance->save();

        $group = $this->group('Gruppe A');
        $group->grant_item_id = $viaGroup->id;
        $group->save();

        $project = GrantProject::create(['name' => 'Projekt', 'finance_group_id' => $this->group('Projektgruppe')->id]);
        GrantProjectPlanItem::create([
            'grant_project_id' => $project->id,
            'grant_item_id' => $viaPlan->id,
            'planned_amount' => '10.00',
            'sort_order' => 0,
        ]);

        foreach ([$viaBooking, $viaGroup, $viaPlan] as $item) {
            unset($_SESSION['error']);
            $this->post('delete', [], $item->id);

            $this->assertSame(
                'Der Posten wird verwendet und kann nur ausgeblendet werden.',
                $_SESSION['error'] ?? null,
                $item->name
            );
            $this->assertNotNull(GrantItem::query()->find($item->id), $item->name);
            $this->assertTrue((new GrantQuery())->isItemInUse((int) $item->id), $item->name);

            // Die Gegenprobe zur Löschsperre: Die Liste blendet den Löschen-Knopf
            // über `used_item_ids` aus (grants/items.twig). Beide Seiten fragen
            // dasselbe und laufen seit GrantQuery::itemUsageQueries() über eine
            // Quelle - vorher stand die Dreierkette zweimal da, und eine vierte
            // Tabelle mit `grant_item_id` hätte nur eine davon erwischt.
            $this->assertContains(
                (int) $item->id,
                (new GrantQuery())->usedItemIds(),
                $item->name . ': die Liste muss denselben Posten als verwendet führen wie die Löschsperre.'
            );
        }
    }

    public function testMoveSwapsWithNeighbourAndIsNoOpAtTheEdges(): void
    {
        $order = static fn(): array => (new GrantQuery())->items()->pluck('id')->all();
        $before = $order();
        $this->assertGreaterThan(2, count($before));

        $this->post('move', ['direction' => 'up'], $before[1]);
        $expected = $before;
        [$expected[0], $expected[1]] = [$expected[1], $expected[0]];
        $this->assertSame($expected, $order());

        $this->post('move', ['direction' => 'up'], $expected[0]);
        $this->assertSame($expected, $order());

        $this->post('move', ['direction' => 'down'], $expected[0]);
        $this->assertSame($before, $order());

        $lastId = $before[count($before) - 1];
        $this->post('move', ['direction' => 'down'], $lastId);
        $this->assertSame($before, $order());
    }

    public function testMoveWorksWhenSortOrdersTie(): void
    {
        $first = $this->newItem('Gleichstand A');
        $second = $this->newItem('Gleichstand B');
        $first->sort_order = 500;
        $first->save();
        $second->sort_order = 500;
        $second->save();

        $this->post('move', ['direction' => 'up'], $second->id);

        $ids = (new GrantQuery())->items()->pluck('id')->all();
        $this->assertLessThan(array_search($first->id, $ids, true), array_search($second->id, $ids, true));
    }

    public function testAssignAndClearGroupItem(): void
    {
        $group = $this->group('Plakate');
        $item = $this->newItem('Zuordnen');

        $this->post('assignGroupItem', ['grant_item_id' => (string) $item->id], $group->id);
        $this->assertSame($item->id, FinanceGroup::query()->findOrFail($group->id)->grant_item_id);

        $this->post('assignGroupItem', ['grant_item_id' => ''], $group->id);
        $this->assertNull(FinanceGroup::query()->findOrFail($group->id)->grant_item_id);
    }

    public function testProjectGroupCannotGetAnItem(): void
    {
        $group = $this->group('Projektgruppe');
        GrantProject::create(['name' => 'Orgel', 'finance_group_id' => $group->id]);
        $item = $this->newItem('Für Projekt');

        $this->post('assignGroupItem', ['grant_item_id' => (string) $item->id], $group->id);

        $this->assertSame('Einer Projektgruppe kann kein Posten zugeordnet werden.', $_SESSION['error']);
        $this->assertNull(FinanceGroup::query()->findOrFail($group->id)->grant_item_id);
    }

    public function testHiddenItemCannotBeAssignedButStaysOnItsGroup(): void
    {
        $group = $this->group('Alt-Gruppe');
        $hidden = $this->newItem('Ausgeblendet', false);

        $this->post('assignGroupItem', ['grant_item_id' => (string) $hidden->id], $group->id);
        $this->assertSame('Ein ausgeblendeter Posten kann keiner Gruppe zugeordnet werden.', $_SESSION['error']);
        $this->assertNull(FinanceGroup::query()->findOrFail($group->id)->grant_item_id);

        // Eine bestehende Zuordnung eines inzwischen ausgeblendeten Postens bleibt speicherbar.
        $group->grant_item_id = $hidden->id;
        $group->save();
        unset($_SESSION['error']);
        $this->post('assignGroupItem', ['grant_item_id' => (string) $hidden->id], $group->id);
        $this->assertArrayNotHasKey('error', $_SESSION);
        $this->assertSame($hidden->id, FinanceGroup::query()->findOrFail($group->id)->grant_item_id);
    }

    public function testIndexPassesItemsGroupsAndUsage(): void
    {
        $used = $this->newItem('Verwendet');
        $group = $this->group('Mit Posten');
        $group->grant_item_id = $used->id;
        $group->save();
        $free = $this->newItem('Frei');

        $this->controller()->index($this->makeRequest('GET', '/grants/items'), $this->makeResponse());

        $this->assertSame('grants/items.twig', $this->rendered['template']);
        $data = $this->rendered['data'];
        $this->assertContains($used->id, $data['used_item_ids']);
        $this->assertNotContains($free->id, $data['used_item_ids']);
        $this->assertContains($group->id, $data['groups']->pluck('id')->all());
        $this->assertSame(
            (new GrantQuery())->items(true)->pluck('id')->all(),
            $data['active_items']->pluck('id')->all()
        );
    }

    public function testPageShowsUsageHintHiddenItemAndProjectGroup(): void
    {
        $used = $this->newItem('Verwendet');
        $free = $this->newItem('Frei');
        $hidden = $this->newItem('Alt', false);
        $group = $this->group('Mit altem Posten');
        $group->grant_item_id = $hidden->id;
        $group->save();
        $projectGroup = $this->group('Projektgruppe');
        GrantProject::create(['name' => 'Orgel', 'finance_group_id' => $projectGroup->id]);
        $other = $this->group('Mit Posten');
        $other->grant_item_id = $used->id;
        $other->save();

        $this->controller()->index($this->makeRequest('GET', '/grants/items'), $this->makeResponse());
        $twig = new \Twig\Environment(new \Twig\Loader\ChainLoader([
            new \Twig\Loader\ArrayLoader(['layout.twig' => '{% block content %}{% endblock %}']),
            new \Twig\Loader\FilesystemLoader(dirname(__DIR__, 3) . '/templates'),
        ]));
        $html = $twig->render('grants/items.twig', $this->rendered['data']);

        // Ruhige Liste: Name als Text, Bearbeiten im Dialog, Löschen nur für freie Posten
        // und mit Rückfrage; bei verwendeten bleibt der Knopf gesperrt an seinem Platz.
        $this->assertStringNotContainsString('id="grant-item-name-' . $used->id . '"', $this->beforeModals($html));
        $this->assertMatchesRegularExpression(
            '/id="grantItemEditModal' . $used->id . '".*?action="\/grants\/items\/' . $used->id . '\/update"/s',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/action="\/grants\/items\/' . $free->id . '\/delete"[^>]*data-confirm="/',
            $html
        );
        $this->assertStringNotContainsString('action="/grants/items/' . $used->id . '/delete"', $html);
        $this->assertMatchesRegularExpression(
            '/title="Wird verwendet – nur ausblenden möglich"[^>]*>\s*<button[^>]*disabled/',
            $html
        );
        $this->assertStringContainsString('ausgeblendet</span>', $html);
        $this->assertStringContainsString('value="' . $hidden->id . '" selected>' . $hidden->name . ' (ausgeblendet)', $html);
        $this->assertMatchesRegularExpression(
            '/<select[^>]*id="grant-group-item-' . $projectGroup->id . '"[^>]*disabled>\s*<option value="">Projektgruppe/',
            $html
        );
    }

    public function testAllItemRoutesSitInsideTheGrantGroup(): void
    {
        $routes = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Routes.php');
        $start = (int) strpos($routes, "'/grants',");
        $end = (int) strpos($routes, 'requiresGrantManagement', $start);
        $block = substr($routes, $start, $end - $start);

        foreach (
            [
                "get('/items'", "post('/items'", "post('/items/{id:[0-9]+}/update'",
                "post('/items/{id:[0-9]+}/move'", "post('/items/{id:[0-9]+}/delete'",
                "post('/groups/{id:[0-9]+}/item'",
            ] as $route
        ) {
            $this->assertStringContainsString($route, $block);
        }
    }

    private function controller(): GrantItemController
    {
        $view = $this->createStub(Twig::class);
        $view->method('render')->willReturnCallback(
            function (ResponseInterface $response, string $template, array $data = []): ResponseInterface {
                $this->rendered = ['template' => $template, 'data' => $data];

                return $response;
            }
        );
        $query = new GrantQuery();

        return new GrantItemController($view, $query, new GrantPersistence($query));
    }

    /** @param array<string, mixed> $body */
    private function post(string $method, array $body, ?int $id = null): ResponseInterface
    {
        $request = $this->makeRequest('POST', '/grants', $body);
        if ($id === null) {
            return $this->controller()->{$method}($request, $this->makeResponse());
        }

        return $this->controller()->{$method}($request, $this->makeResponse(), ['id' => (string) $id]);
    }

    /** Seitenteil vor den Bearbeiten-Dialogen: dort stehen die Zeilen der Liste. */
    private function beforeModals(string $html): string
    {
        $position = strpos($html, 'grantItemEditModal');

        return $position === false ? $html : substr($html, 0, $position);
    }

    private function newItem(string $name, bool $active = true): GrantItem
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

    private function expense(): Finance
    {
        return Finance::create([
            'running_number' => self::$number++,
            'invoice_date' => '2026-03-01',
            'description' => 'Posten-Test',
            'type' => Finance::TYPE_EXPENSE,
            'amount' => '10.00',
            'payment_method' => Finance::PAYMENT_METHOD_CASH,
            'finance_account_id' => FinanceAccount::query()->firstOrFail()->id,
        ]);
    }
}
