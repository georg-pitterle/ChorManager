<?php

declare(strict_types=1);

namespace Tests\Feature\Grants;

use App\Controllers\GrantController;
use App\Models\Finance;
use App\Models\FinanceGroup;
use App\Models\GrantItem;
use App\Models\Setting;
use App\Policies\GrantPolicy;
use App\Queries\GrantQuery;
use App\Services\BudgetService;
use App\Services\FinanceBookingService;
use App\Services\FinanceGroupBudgetRule;
use App\Services\FinanceJournalService;
use App\Services\Grants\GrantItemResolver;
use App\Services\Grants\GrantOverviewService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Feature\FinanceAccountFixture;
use Tests\Feature\TestHttpHelpers;
use Tests\Feature\TwigViewStubs;
use Tests\Unit\Bootstrap;

/**
 * Seite der Förderübersicht: Parameter, Anzeige der Zeilen, Hinweisliste mit Auswahl nur mit Recht.
 */
final class GrantOverviewPageFeatureTest extends TestCase
{
    use FinanceAccountFixture;
    use TestHttpHelpers;
    use TwigViewStubs;
    use PortalPackageFixture;

    private const YEAR = 2094;

    private FinanceBookingService $bookings;
    private string $suffix;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        Setting::updateOrCreate(['setting_key' => 'fiscal_year_start'], ['setting_value' => '01.01.']);
        Setting::where('setting_key', FinanceJournalService::CLOSED_UNTIL_KEY)->delete();
        $_SESSION = ['user_id' => 1, 'can_manage_grants' => true, 'can_read_finances' => true];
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

    public function testDefaultPeriodIsFirstHalfOfTheCurrentYear(): void
    {
        $html = $this->page([]);

        $year = date('Y');
        $this->assertStringContainsString('name="from"', $html);
        $this->assertStringContainsString('value="' . $year . '-01-01"', $html);
        $this->assertStringContainsString('value="' . $year . '-06-30"', $html);
        $this->assertStringNotContainsString('alert-warning">Ungültig', $html);
    }

    public function testInvalidDateFallsBackToDefaultWithMessage(): void
    {
        $html = $this->page(['from' => '2094-02-31', 'to' => '2094-06-30']);

        $this->assertStringContainsString('Ungültiges Datum', $html);
        $this->assertStringContainsString('value="' . date('Y') . '-01-01"', $html);
    }

    public function testFromAfterToFallsBackToDefaultWithMessage(): void
    {
        $html = $this->page(['from' => '2094-07-01', 'to' => '2094-06-30']);

        $this->assertStringContainsString('Startdatum liegt nach dem Enddatum', $html);
        $this->assertStringContainsString('value="' . date('Y') . '-06-30"', $html);
    }

    public function testRowsShareAndOpenBadgeAreShown(): void
    {
        $item = $this->item('Chorleiter');
        $group = $this->group('G', $item);
        $this->booking('7200.01', '2094-02-01', '2094-02-05', [$group]);
        $this->booking('10.00', '2094-03-01', null, [$group]);

        $html = $this->page(['from' => '2094-01-01', 'to' => '2094-06-30', 'share' => [$item->id => '50']]);

        $this->assertStringContainsString('Chorleiter', $html);
        $this->assertStringContainsString('7.210,01 €', $html);
        $this->assertStringContainsString('3.605,01 €', $html);
        $this->assertMatchesRegularExpression('/name="share\[' . $item->id . '\]"[^>]*value="50"/s', $html);
        $this->assertStringContainsString('badge text-bg-warning">offen', $html);
        $this->assertStringContainsString('Gesamtsumme', $html);
    }

    public function testShareOutsideRangeShowsHundred(): void
    {
        $item = $this->item('Chorleiter');
        $this->booking('10.00', '2094-02-01', '2094-02-05', [$this->group('G', $item)]);

        $html = $this->page(['from' => '2094-01-01', 'to' => '2094-06-30', 'share' => [$item->id => '500']]);

        $this->assertMatchesRegularExpression('/name="share\[' . $item->id . '\]"[^>]*value="100"/s', $html);
    }

    public function testHintListShowsAssignFormWhenUserMayAssign(): void
    {
        $_SESSION['can_manage_finances'] = true;
        $finance = $this->booking('12.00', '2094-02-01', '2094-02-01', [$this->group('Leer', null)]);
        $active = $this->item('Auswahl');

        $html = $this->page(['from' => '2094-01-01', 'to' => '2094-06-30'], '/grants?from=2094-01-01&to=2094-06-30');

        $this->assertStringContainsString('1 Ausgabe ohne Posten', $html);
        $this->assertStringContainsString('action="/finances/bulk-grant-item"', $html);
        $this->assertStringContainsString('name="finance_ids[]" value="' . $finance->id . '"', $html);
        $this->assertStringContainsString('name="return_to" value="/grants?from=2094-01-01&amp;to=2094-06-30"', $html);
        $this->assertStringContainsString('<option value="' . $active->id . '">' . $active->name, $html);
        $this->assertStringContainsString('href="/finances?booking=' . $finance->id . '">im Kassabuch', $html);
        // Leere Auswahl würde den Posten zurücksetzen statt setzen.
        $this->assertMatchesRegularExpression('/name="grant_item_id" required>\s*<option value="" disabled selected>/', $html);
    }

    public function testHintListHasNoAssignFormWithoutFinanceRight(): void
    {
        $_SESSION = ['user_id' => 1, 'can_manage_grants' => true];
        $this->booking('12.00', '2094-02-01', '2094-02-01', [$this->group('Leer', null)]);

        $html = $this->page(['from' => '2094-01-01', 'to' => '2094-06-30']);

        $this->assertStringContainsString('1 Ausgabe ohne Posten', $html);
        $this->assertStringContainsString('Auf sie wirkt kein Anteil.', $html);
        $this->assertStringNotContainsString('/finances/bulk-grant-item', $html);
        // Ohne Finanzrecht führte der Link ins Kassabuch auf 403.
        $this->assertStringNotContainsString('im Kassabuch', $html);
    }

    public function testNoHintWhenEverythingHasAnItem(): void
    {
        $item = $this->item('Alles');
        $this->booking('12.00', '2094-02-01', '2094-02-01', [$this->group('G', $item)]);

        $html = $this->page(['from' => '2094-01-01', 'to' => '2094-06-30']);

        $this->assertStringNotContainsString('grant-hint', $html);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function page(array $query, string $uri = '/grants'): string
    {
        $query = $query === [] ? [] : $query;
        $controller = new GrantController(
            $this->createAppTwig('/grants'),
            new GrantOverviewService(new GrantItemResolver()),
            new GrantQuery(),
            new GrantPolicy($_SESSION),
            new \App\Services\AttachmentDelivery(new \App\Services\AttachmentResponseFactory(), new \Psr\Log\NullLogger()),
            new \App\Services\Grants\GrantInvoiceArchiveService(new \App\Services\Grants\GrantAttachmentFiles(
                \App\Services\AttachmentStore::fromEnvironment(),
                new \Psr\Log\NullLogger()
            )),
            new \App\Services\Files\FileResponseFactory(new \App\Services\Files\FileStorageRegistry(
                new \App\Services\Files\LocalFileStorage(sys_get_temp_dir())
            )),
            new \App\Services\Grants\GrantItemResolver(),
            $this->portalPackageService(),
            new \Psr\Log\NullLogger()
        );
        $request = $this->makeRequest('GET', $uri, [], $query);

        return (string) preg_replace('/\s+/', ' ', (string) $controller->index($request, $this->makeResponse())->getBody());
    }

    private function item(string $name): GrantItem
    {
        return GrantItem::create(['name' => $name . $this->suffix, 'sort_order' => 900, 'is_active' => true]);
    }

    private function group(string $name, ?GrantItem $item): FinanceGroup
    {
        $group = FinanceGroup::firstOrCreate(['name' => $name . $this->suffix]);
        $group->grant_item_id = $item?->id;
        $group->save();

        return $group;
    }

    /** @param list<FinanceGroup> $groups */
    private function booking(string $amount, string $invoiceDate, ?string $paymentDate, array $groups): Finance
    {
        $finance = $this->bookings->save(null, [
            'invoice_date' => $invoiceDate,
            'payment_date' => $paymentDate,
            'description' => 'Förderung',
            'type' => Finance::TYPE_EXPENSE,
            'amount' => $amount,
            'finance_account_id' => $this->fixtureAccountId(),
            'payment_method' => Finance::PAYMENT_METHOD_BANK_TRANSFER,
        ], array_map(static fn (FinanceGroup $g): string => (string) $g->name, $groups), 1);
        $this->assertNotNull($finance);

        return $finance;
    }
}
