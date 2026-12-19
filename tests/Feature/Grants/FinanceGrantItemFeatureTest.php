<?php

declare(strict_types=1);

namespace Tests\Feature\Grants;

use App\Controllers\FinanceController;
use App\Middleware\AuthMiddleware;
use App\Models\Finance;
use App\Models\FinanceGroup;
use App\Models\FinanceRevision;
use App\Models\GrantItem;
use App\Models\Setting;
use App\Navigation\NavigationBuilder;
use App\Navigation\NavigationContext;
use App\Policies\GrantPolicy;
use App\Services\BudgetService;
use App\Services\FinanceBookingService;
use App\Services\FinanceGroupBudgetRule;
use App\Services\FinanceJournalService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Views\Twig;
use Tests\Feature\BuildsControllers;
use Tests\Feature\FinanceAccountFixture;
use Tests\Feature\TestHttpHelpers;
use Tests\Feature\TwigViewStubs;
use Tests\Unit\Bootstrap;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * Der Posten für Förderungen an der einzelnen Buchung: über die Stapelbearbeitung
 * und den Buchungsdialog setzen, auch im abgeschlossenen Zeitraum, immer mit
 * Journaleintrag. Einnahmen und Storno-Paare bleiben unberührt.
 */
final class FinanceGrantItemFeatureTest extends TestCase
{
    use BuildsControllers;
    use FinanceAccountFixture;
    use TestHttpHelpers;
    use TwigViewStubs;

    private const YEAR = 2096;

    private FinanceBookingService $bookings;
    private string $suffix;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        Setting::updateOrCreate(['setting_key' => 'fiscal_year_start'], ['setting_value' => '01.01.']);
        Setting::where('setting_key', FinanceJournalService::CLOSED_UNTIL_KEY)->delete();
        $_SESSION = ['user_id' => 1, 'can_manage_finances' => true, 'can_read_finances' => true];
        $this->bookings = new FinanceBookingService(
            new FinanceJournalService(),
            new FinanceGroupBudgetRule(new BudgetService())
        );
        $this->suffix = ' ' . bin2hex(random_bytes(4));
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

    public function testSettingAndResettingTheItemIsJournaledWithItsName(): void
    {
        $item = $this->item('Notenkauf');
        $a = $this->booking();
        $b = $this->booking();

        $result = $this->bookings->setGrantItem([(int) $a->id, (int) $b->id], (int) $item->id, 1);

        $this->assertSame(2, $result->changed);
        $this->assertSame((int) $item->id, (int) $a->fresh()->grant_item_id);
        $this->assertSame(['from' => 'aus der Gruppe', 'to' => $item->name], $this->lastChange($a, 'grant_item'));

        $again = $this->bookings->setGrantItem([(int) $a->id], (int) $item->id, 1);
        $this->assertSame(0, $again->changed);
        $this->assertSame(1, $again->unchanged);

        $reset = $this->bookings->setGrantItem([(int) $a->id], null, 1);
        $this->assertSame(1, $reset->changed);
        $this->assertNull($a->fresh()->grant_item_id);
        $this->assertSame(['from' => $item->name, 'to' => 'aus der Gruppe'], $this->lastChange($a, 'grant_item'));
    }

    public function testIncomeIsSkippedAndCounted(): void
    {
        $item = $this->item('Bus');
        $income = $this->booking(Finance::TYPE_INCOME);
        $expense = $this->booking();

        $result = $this->bookings->setGrantItem([(int) $income->id, (int) $expense->id], (int) $item->id, 1);

        $this->assertSame(1, $result->changed);
        $this->assertSame([(int) $income->running_number], $result->skippedIncome);
        $this->assertNull($income->fresh()->grant_item_id);
        $this->assertStringContainsString('1 Einnahme (Nr. ' . $income->running_number . ')', $result->message());
    }

    public function testReversalPairIsSkippedAndCounted(): void
    {
        $item = $this->item('Bus');
        $original = $this->booking();
        $reversal = $this->bookings->reverse($original->fresh(), 1);
        $this->assertNotNull($reversal);

        // Die Gegenbuchung einer Ausgabe ist eine Einnahme: Gezählt wird sie dort.
        $result = $this->bookings->setGrantItem([(int) $original->id], (int) $item->id, 1);

        $this->assertSame(0, $result->changed);
        $this->assertSame([(int) $original->running_number], $result->skippedReversal);
        $this->assertNull($original->fresh()->grant_item_id);
        $this->assertStringContainsString('1 storniert', $result->message());
    }

    public function testExpenseReversingAnIncomeIsSkippedAsReversal(): void
    {
        $item = $this->item('Bus');
        $income = $this->booking(Finance::TYPE_INCOME);
        $reversal = $this->bookings->reverse($income->fresh(), 1);
        $this->assertNotNull($reversal);

        $result = $this->bookings->setGrantItem([(int) $reversal->id], (int) $item->id, 1);

        $this->assertSame([(int) $reversal->running_number], $result->skippedReversal);
        $this->assertNull($reversal->fresh()->grant_item_id);
    }

    public function testLockedPeriodDoesNotStopTheItemAndIsJournaled(): void
    {
        $item = $this->item('Notenkauf');
        $locked = $this->booking(Finance::TYPE_EXPENSE, (self::YEAR - 1) . '-06-01');
        Setting::updateOrCreate(
            ['setting_key' => FinanceJournalService::CLOSED_UNTIL_KEY],
            ['setting_value' => (self::YEAR - 1) . '-12-31']
        );

        $result = $this->bookings->setGrantItem([(int) $locked->id], (int) $item->id, 1);

        $this->assertSame(1, $result->changed);
        $this->assertSame((int) $item->id, (int) $locked->fresh()->grant_item_id);
        $this->assertSame(['from' => 'aus der Gruppe', 'to' => $item->name], $this->lastChange($locked, 'grant_item'));
    }

    public function testHiddenOrUnknownItemIsRejected(): void
    {
        $hidden = $this->item('Alt', false);
        $finance = $this->booking();

        foreach ([(int) $hidden->id, 999999999] as $itemId) {
            try {
                $this->bookings->setGrantItem([(int) $finance->id], $itemId, 1);
                $this->fail('Ein ausgeblendeter oder unbekannter Posten muss abgewiesen werden.');
            } catch (\InvalidArgumentException) {
                $this->assertNull($finance->fresh()->grant_item_id);
            }
        }
    }

    public function testReversalTakesOverTheItem(): void
    {
        $item = $this->item('Notenkauf');
        $original = $this->booking();
        $this->bookings->setGrantItem([(int) $original->id], (int) $item->id, 1);

        $reversal = $this->bookings->reverse($original->fresh(), 1);

        $this->assertNotNull($reversal);
        $this->assertSame((int) $item->id, (int) $reversal->fresh()->grant_item_id);
    }

    public function testTheDialogStoresTheItemOnlyForExpenses(): void
    {
        $item = $this->item('Notenkauf');
        $controller = $this->controller();

        $controller->save($this->makeRequest('POST', '/finances/save', $this->bookingBody([
            'grant_item_id' => (string) $item->id,
        ])), $this->makeResponse());
        $expense = Finance::query()->where('description', 'Dialog' . $this->suffix)->firstOrFail();
        $this->assertSame((int) $item->id, (int) $expense->grant_item_id);

        $controller->save($this->makeRequest('POST', '/finances/save', $this->bookingBody([
            'id' => (string) $expense->id,
            'type' => Finance::TYPE_INCOME,
            'grant_item_id' => (string) $item->id,
        ])), $this->makeResponse());
        $this->assertNull($expense->fresh()->grant_item_id);
        $this->assertSame(['from' => $item->name, 'to' => 'aus der Gruppe'], $this->lastChange($expense, 'grant_item'));
    }

    public function testTheDialogRejectsAHiddenItemButKeepsTheCurrentOne(): void
    {
        $hidden = $this->item('Alt', false);
        $controller = $this->controller();
        $finance = $this->booking();

        $controller->save($this->makeRequest('POST', '/finances/save', $this->bookingBody([
            'id' => (string) $finance->id,
            'grant_item_id' => (string) $hidden->id,
        ])), $this->makeResponse());
        $this->assertNull($finance->fresh()->grant_item_id);
        $this->assertSame('Diesen Posten gibt es nicht oder er ist ausgeblendet.', $_SESSION['error'] ?? null);

        // Schon gesetzt und unverändert gespeichert: Das Ausblenden nimmt ihn der Buchung nicht weg.
        Finance::query()->whereKey($finance->id)->update(['grant_item_id' => $hidden->id]);
        unset($_SESSION['error']);
        $controller->save($this->makeRequest('POST', '/finances/save', $this->bookingBody([
            'id' => (string) $finance->id,
            'description' => 'Geändert' . $this->suffix,
            'grant_item_id' => (string) $hidden->id,
        ])), $this->makeResponse());
        $this->assertSame('Geändert' . $this->suffix, $finance->fresh()->description);
        $this->assertSame((int) $hidden->id, (int) $finance->fresh()->grant_item_id);
    }

    public function testTheDialogIgnoresTheItemWithoutTheModule(): void
    {
        $item = $this->item('Notenkauf');
        $controller = $this->controller(false);

        $controller->save($this->makeRequest('POST', '/finances/save', $this->bookingBody([
            'grant_item_id' => (string) $item->id,
        ])), $this->makeResponse());

        $finance = Finance::query()->where('description', 'Dialog' . $this->suffix)->firstOrFail();
        $this->assertNull($finance->grant_item_id);
    }

    public function testBulkRouteRedirectsToASafeReturnTargetAndReportsErrors(): void
    {
        $item = $this->item('Notenkauf');
        $finance = $this->booking();
        $controller = $this->controller();

        $response = $controller->bulkGrantItem($this->makeRequest('POST', '/finances/bulk-grant-item', [
            'finance_ids' => [(string) $finance->id],
            'grant_item_id' => (string) $item->id,
            'return_to' => '/grants?from=2096-01-01',
        ]), $this->makeResponse());
        $this->assertRedirect($response, '/grants?from=2096-01-01');
        $this->assertSame('1 Buchung geändert.', $_SESSION['success']);

        $response = $controller->bulkGrantItem($this->makeRequest('POST', '/finances/bulk-grant-item', [
            'finance_ids' => [(string) $finance->id],
            'grant_item_id' => '',
            'return_to' => 'https://example.org/',
        ]), $this->makeResponse());
        $this->assertRedirect($response, '/finances');
        $this->assertNull($finance->fresh()->grant_item_id);

        $hidden = $this->item('Alt', false);
        $controller->bulkGrantItem($this->makeRequest('POST', '/finances/bulk-grant-item', [
            'finance_ids' => [(string) $finance->id],
            'grant_item_id' => (string) $hidden->id,
        ]), $this->makeResponse());
        $this->assertSame('Diesen Posten gibt es nicht oder er ist ausgeblendet.', $_SESSION['error']);

        $controller->bulkGrantItem($this->makeRequest('POST', '/finances/bulk-grant-item', [
            'grant_item_id' => (string) $item->id,
        ]), $this->makeResponse());
        $this->assertSame('Bitte mindestens eine Buchung auswählen.', $_SESSION['error']);
    }

    /**
     * Wer die Finanzen nur sieht, braucht das Förderrecht - und bekommt damit nur den
     * Posten, nicht den Buchungsdialog und nicht die Gruppen.
     */
    public function testRightsOnTheRoutes(): void
    {
        $item = $this->item('Notenkauf');
        $finance = $this->booking();
        $body = ['finance_ids' => [(string) $finance->id], 'grant_item_id' => (string) $item->id];

        $manage = ['user_id' => 1, 'can_manage_finances' => true];
        $readGrants = ['user_id' => 1, 'can_read_finances' => true, 'can_manage_grants' => true];
        $grantsOnly = ['user_id' => 1, 'can_manage_grants' => true];
        $readOnly = ['user_id' => 1, 'can_read_finances' => true];

        $this->assertSame(302, $this->dispatch($manage, '/finances/bulk-grant-item', $body));
        $this->assertSame(302, $this->dispatch($readGrants, '/finances/bulk-grant-item', $body));
        $this->assertSame(403, $this->dispatch($readGrants, '/finances/save', $this->bookingBody()));
        $this->assertSame(403, $this->dispatch($readGrants, '/finances/bulk-groups', $body + [
            'group_name' => 'Konzert', 'mode' => 'add',
        ]));
        $this->assertSame(403, $this->dispatch($grantsOnly, '/finances/bulk-grant-item', $body));
        $this->assertSame(403, $this->dispatch($readOnly, '/finances/bulk-grant-item', $body));
    }

    public function testRouteIsMissingWithoutTheModule(): void
    {
        $this->expectException(HttpNotFoundException::class);

        $this->dispatch(
            ['user_id' => 1, 'can_manage_finances' => true],
            '/finances/bulk-grant-item',
            ['finance_ids' => ['1'], 'grant_item_id' => ''],
            false
        );
    }

    public function testTheCashbookShowsTheItemColumnOnlyWithTheModule(): void
    {
        $notes = $this->item('Notenkauf');
        $bus = $this->item('Bus');
        $notesGroup = $this->group('Noten', $notes);
        $busGroup = $this->group('Reise', $bus);
        $this->booking(Finance::TYPE_EXPENSE, null, [$notesGroup->name]);
        $this->booking(Finance::TYPE_EXPENSE, null, [$notesGroup->name, $busGroup->name]);

        $html = $this->renderIndex(true);
        $this->assertStringContainsString('data-sort-key="grant_item"', $html);
        $this->assertMatchesRegularExpression('/<th[^>]*data-sort-key="grant_item"[^>]*data-filter="choice"/', $html);
        $this->assertStringContainsString('data-filter-grant_item="' . $notes->name . '"', $html);
        $this->assertStringContainsString('data-filter-grant_item="nicht eindeutig"', $html);
        $this->assertStringContainsString('name="grant_item_id"', $html);
        $this->assertStringContainsString('data-grant-item-groups=', $html);

        $without = $this->renderIndex(false);
        $this->assertStringNotContainsString('data-sort-key="grant_item"', $without);
        $this->assertStringNotContainsString('data-filter-grant_item', $without);
        $this->assertStringNotContainsString('name="grant_item_id"', $without);
        $this->assertStringNotContainsString('bulk-grant-item', $without);
    }

    /**
     * Der Link „im Kassabuch“ aus der Förderübersicht führt zur Buchung selbst: Der
     * Server wählt das Geschäftsjahr nach ihrem Zahldatum (nicht dem Kalenderjahr der
     * Rechnung) und markiert sie, damit die Seite ihren Dialog öffnet.
     */
    public function testLinkToABookingOpensItsFiscalYearAndMarksIt(): void
    {
        Setting::updateOrCreate(['setting_key' => 'fiscal_year_start'], ['setting_value' => '01.07.']);
        // Zahlung im März: gehört ins Geschäftsjahr, das im Juli davor begann.
        $finance = $this->booking(Finance::TYPE_EXPENSE, self::YEAR . '-03-01');

        $html = $this->renderIndex(true, ['booking' => (string) $finance->id]);

        $this->assertStringContainsString('data-open-booking="' . $finance->id . '"', $html);
        $this->assertStringContainsString('data-finance-id="' . $finance->id . '"', $html);
        $this->assertStringContainsString('<option value="' . (self::YEAR - 1) . '" selected>', $html);

        $unknown = $this->renderIndex(true, ['booking' => '999999999']);
        $this->assertStringNotContainsString('data-open-booking=', $unknown);
    }

    public function testReadersWithGrantRightGetOnlyTheItemActions(): void
    {
        $this->item('Notenkauf');
        $this->booking();

        $_SESSION = ['user_id' => 1, 'can_read_finances' => true, 'can_manage_grants' => true];
        $html = $this->renderIndex(true);

        $this->assertMatchesRegularExpression('/data-finance-select\s/', $html);
        $this->assertStringContainsString('/finances/bulk-grant-item', $html);
        $this->assertStringNotContainsString('/finances/bulk-groups', $html);
        $this->assertStringNotContainsString('name="mode"', $html);
        $this->assertStringNotContainsString('id="financeModal"', $html);

        $_SESSION = ['user_id' => 1, 'can_read_finances' => true];
        $readerHtml = $this->renderIndex(true);
        $this->assertStringNotContainsString('data-finance-select', $readerHtml);
        $this->assertStringNotContainsString('bulk-grant-item', $readerHtml);
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $body
     */
    private function dispatch(array $session, string $path, array $body, bool $grantsEnabled = true): int
    {
        $_SESSION = $session;
        $controller = $this->controller($grantsEnabled);
        $passThrough = new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request);
            }
        };
        $entries = [
            'settings' => ['modules' => ['finance' => true, 'grants' => $grantsEnabled]],
            AuthMiddleware::class => $passThrough,
            FinanceController::class => $controller,
        ];
        $container = new class ($entries) implements ContainerInterface {
            /** @param array<string, mixed> $entries */
            public function __construct(private array $entries)
            {
            }

            public function get(string $id): mixed
            {
                return $this->entries[$id] ?? throw new \RuntimeException('Nicht im Test-Container: ' . $id);
            }

            public function has(string $id): bool
            {
                return array_key_exists($id, $this->entries);
            }
        };

        AppFactory::setContainer($container);
        $app = AppFactory::create();
        $routes = require dirname(__DIR__, 3) . '/src/Routes.php';
        $routes($app);

        return $app->handle($this->makeRequest('POST', $path, $body))->getStatusCode();
    }

    private function controller(bool $grantsEnabled = true): FinanceController
    {
        return $this->financeController([
            'view' => $this->createStub(Twig::class),
            'bookings' => $this->bookings,
            'grantsEnabled' => $grantsEnabled,
        ]);
    }

    /** @param array<string, string> $query */
    private function renderIndex(bool $grantsEnabled, array $query = ['year' => (string) self::YEAR]): string
    {
        $modules = ['finance' => true, 'budget' => true, 'grants' => $grantsEnabled];
        $twig = new Twig(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'));
        $environment = $twig->getEnvironment();
        $environment->addFilter(new \Twig\TwigFilter(
            'person_name',
            static fn(mixed $person): string => (new \App\Services\NameFormatterService())->formatPerson($person)
        ));
        $environment->addGlobal('session', $_SESSION);
        $environment->addGlobal('current_path', '/finances');
        $environment->addGlobal('app_settings', []);
        $environment->addGlobal('csrf_token', 'test-token');
        $environment->addGlobal('settings', ['modules' => $modules]);
        $this->registerMailBadgeStub($environment);
        $this->registerAttachmentPreviewStub($environment);
        $environment->addFunction(new TwigFunction('asset_path', static fn(string $path): string => $path));
        $environment->addFunction(new TwigFunction(
            'navigation',
            static function (string $activeNav = '') use ($modules): array {
                $context = NavigationContext::fromSession($_SESSION, ['modules' => $modules], '/finances', $activeNav);

                return (new NavigationBuilder())->build($context);
            }
        ));

        $controller = $this->financeController([
            'view' => $twig,
            'bookings' => $this->bookings,
            'grantPolicy' => new GrantPolicy($_SESSION),
            'grantsEnabled' => $grantsEnabled,
        ]);
        $request = $this->makeRequest('GET', '/finances', [], $query);
        $response = $controller->index($request, $this->makeResponse());
        $this->assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function bookingBody(array $overrides = []): array
    {
        return array_merge([
            'invoice_date' => self::YEAR . '-03-01',
            'payment_date' => self::YEAR . '-03-01',
            'description' => 'Dialog' . $this->suffix,
            'type' => Finance::TYPE_EXPENSE,
            'finance_account_id' => (string) $this->fixtureAccountId(),
            'amount' => '20,00',
        ], $overrides);
    }

    /** @return array{from: mixed, to: mixed}|null */
    private function lastChange(Finance $finance, string $field): ?array
    {
        $revision = FinanceRevision::query()
            ->where('finance_id', $finance->id)
            ->where('action', FinanceRevision::ACTION_UPDATE)
            ->orderByDesc('id')
            ->first();

        return $revision?->changeSet()[$field] ?? null;
    }

    private function item(string $name, bool $active = true): GrantItem
    {
        return GrantItem::create(['name' => $name . $this->suffix, 'sort_order' => 900, 'is_active' => $active]);
    }

    private function group(string $name, GrantItem $item): FinanceGroup
    {
        $group = FinanceGroup::firstOrCreate(['name' => $name . $this->suffix]);
        $group->grant_item_id = $item->id;
        $group->save();

        return $group;
    }

    /**
     * @param list<string> $groupNames vollständige Namen
     */
    private function booking(
        string $type = Finance::TYPE_EXPENSE,
        ?string $paymentDate = null,
        array $groupNames = []
    ): Finance {
        $paymentDate ??= self::YEAR . '-03-01';
        $finance = $this->bookings->save(null, [
            'invoice_date' => $paymentDate,
            'payment_date' => $paymentDate,
            'description' => 'Postentest',
            'type' => $type,
            'amount' => '20.00',
            'finance_account_id' => $this->fixtureAccountId(),
            'payment_method' => Finance::PAYMENT_METHOD_BANK_TRANSFER,
        ], $groupNames, 1);
        $this->assertNotNull($finance);

        return $finance;
    }
}
