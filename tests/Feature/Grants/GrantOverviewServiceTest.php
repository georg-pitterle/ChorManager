<?php

declare(strict_types=1);

namespace Tests\Feature\Grants;

use App\Models\Finance;
use App\Models\FinanceGroup;
use App\Models\GrantItem;
use App\Models\GrantProject;
use App\Models\Setting;
use App\Services\BudgetService;
use App\Services\FinanceBookingService;
use App\Services\FinanceGroupBudgetRule;
use App\Services\FinanceJournalService;
use App\Services\Grants\GrantItemResolver;
use App\Services\Grants\GrantOverviewService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Feature\FinanceAccountFixture;
use Tests\Unit\Bootstrap;

/**
 * Förderübersicht der laufenden Kosten: welche Buchungen zählen, Anteil und Rundung,
 * Hinweislisten ohne Einfluss auf die Summe.
 */
final class GrantOverviewServiceTest extends TestCase
{
    use FinanceAccountFixture;

    private const YEAR = 2095;

    private FinanceBookingService $bookings;
    private GrantOverviewService $service;
    private string $suffix;
    private int $sortOrder = 900;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        Setting::updateOrCreate(['setting_key' => 'fiscal_year_start'], ['setting_value' => '01.01.']);
        Setting::where('setting_key', FinanceJournalService::CLOSED_UNTIL_KEY)->delete();
        $this->bookings = new FinanceBookingService(
            new FinanceJournalService(),
            new FinanceGroupBudgetRule(new BudgetService())
        );
        $this->service = new GrantOverviewService(new GrantItemResolver());
        $this->suffix = ' ' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        parent::tearDown();
    }

    public function testInvoiceDateBoundsAreInclusiveAndPaymentDateDoesNotMatter(): void
    {
        $item = $this->item('Notenkauf');
        $group = $this->group('G', $item);
        $this->booking('10.00', self::YEAR . '-01-01', null, [$group]);
        $this->booking('20.00', self::YEAR . '-06-30', self::YEAR . '-09-01', [$group]);
        $this->booking('40.00', self::YEAR . '-07-01', self::YEAR . '-03-01', [$group]);
        $this->booking('80.00', (self::YEAR - 1) . '-12-31', self::YEAR . '-02-01', [$group]);

        $overview = $this->overview();

        $this->assertCount(1, $overview->rows);
        $this->assertSame('30.00', $overview->rows[0]->gross);
        $this->assertCount(2, $overview->rows[0]->finances);
    }

    public function testOpenBookingsCount(): void
    {
        $item = $this->item('Notenkauf');
        $group = $this->group('G', $item);
        $open = $this->booking('15.50', self::YEAR . '-02-01', null, [$group]);

        $overview = $this->overview();

        $this->assertSame('15.50', $overview->rows[0]->gross);
        $this->assertNull($overview->rows[0]->finances[0]->payment_date);
        $this->assertSame((int) $open->id, (int) $overview->rows[0]->finances[0]->id);
    }

    public function testOnlyExpensesCount(): void
    {
        $item = $this->item('Notenkauf');
        $group = $this->group('G', $item);
        $this->booking('99.00', self::YEAR . '-02-01', '2095-02-01', [$group], Finance::TYPE_INCOME);
        $this->booking('5.00', self::YEAR . '-02-02', '2095-02-02', [$group]);

        $overview = $this->overview();

        $this->assertSame('5.00', $overview->rows[0]->gross);
    }

    public function testReversalPairIsLeftOut(): void
    {
        $item = $this->item('Notenkauf');
        $group = $this->group('G', $item);
        $original = $this->booking('70.00', self::YEAR . '-02-01', self::YEAR . '-02-01', [$group]);
        $this->assertNotNull($this->bookings->reverse($original->fresh(), 1));
        $this->booking('3.00', self::YEAR . '-02-03', self::YEAR . '-02-03', [$group]);

        $overview = $this->overview();

        $this->assertSame('3.00', $overview->rows[0]->gross);
        $this->assertCount(1, $overview->rows[0]->finances);
    }

    public function testBookingWithProjectGroupIsLeftOutEvenWithOwnItem(): void
    {
        $item = $this->item('Notenkauf');
        $projectGroup = $this->group('Projekt', null);
        GrantProject::create(['name' => 'Projekt' . $this->suffix, 'finance_group_id' => $projectGroup->id]);
        $own = $this->booking('60.00', self::YEAR . '-02-01', self::YEAR . '-02-01', [$projectGroup]);
        $own->grant_item_id = $item->id;
        $own->save();
        $this->booking('4.00', self::YEAR . '-02-02', self::YEAR . '-02-02', [$this->group('G', $item)]);

        $overview = $this->overview();

        $this->assertSame('4.00', $overview->total);
        $this->assertSame([], $overview->withoutItem);
        $this->assertSame([], $overview->ambiguous);
        $this->assertCount(1, $overview->rows);
    }

    public function testShareIsRoundedHalfUpPerItemAndTotalSumsTheRoundedRows(): void
    {
        $a = $this->item('A');
        $b = $this->item('B');
        $this->booking('7200.01', self::YEAR . '-02-01', self::YEAR . '-02-01', [$this->group('GA', $a)]);
        $this->booking('0.05', self::YEAR . '-02-02', self::YEAR . '-02-02', [$this->group('GB', $b)]);

        $overview = $this->overview([(int) $a->id => 50, (int) $b->id => 50]);

        $this->assertSame('7200.01', $overview->rows[0]->gross);
        $this->assertSame(50, $overview->rows[0]->sharePercent);
        $this->assertSame('3600.01', $overview->rows[0]->credited);
        // 0,05 * 50 % = 0,025 -> kaufmännisch auf 0,03
        $this->assertSame('0.03', $overview->rows[1]->credited);
        $this->assertSame('3600.04', $overview->total);
    }

    public function testNegativeShareIsRoundedHalfAwayFromZero(): void
    {
        $a = $this->item('A');
        $finance = $this->booking('1.50', self::YEAR . '-02-01', self::YEAR . '-02-01', [$this->group('GA', $a)]);
        Finance::query()->whereKey($finance->id)->update(['amount' => '-1.50']);

        $overview = $this->overview([(int) $a->id => 50]);

        // -1,50 * 50 % = -0,75 genau; „+50, dann ganzzahlig teilen“ ergab hier -0,74
        $this->assertSame('-0.75', $overview->rows[0]->credited);
        $this->assertSame('-0.75', $overview->total);
    }

    public function testShareOutsideOneToHundredFallsBackToHundred(): void
    {
        $a = $this->item('A');
        $b = $this->item('B');
        $this->booking('10.00', self::YEAR . '-02-01', self::YEAR . '-02-01', [$this->group('GA', $a)]);
        $this->booking('10.00', self::YEAR . '-02-02', self::YEAR . '-02-02', [$this->group('GB', $b)]);
        $c = $this->item('C');
        $this->booking('10.00', self::YEAR . '-02-03', self::YEAR . '-02-03', [$this->group('GC', $c)]);

        $overview = $this->overview([(int) $a->id => 0, (int) $b->id => 101, (int) $c->id => 1]);

        $this->assertSame(100, $overview->rows[0]->sharePercent);
        $this->assertSame(100, $overview->rows[1]->sharePercent);
        $this->assertSame(1, $overview->rows[2]->sharePercent);
        $this->assertSame('20.10', $overview->total);
    }

    public function testNoItemAndAmbiguousStayOutOfTotalAndShare(): void
    {
        $a = $this->item('A');
        $b = $this->item('B');
        $this->booking('10.00', self::YEAR . '-02-01', self::YEAR . '-02-01', [$this->group('GA', $a)]);
        $none = $this->booking('7.25', self::YEAR . '-02-02', self::YEAR . '-02-02', [$this->group('Leer', null)]);
        $mixed = $this->booking(
            '2.50',
            self::YEAR . '-02-03',
            self::YEAR . '-02-03',
            [$this->group('GA2', $a), $this->group('GB', $b)]
        );

        $none2 = $this->booking('1.00', self::YEAR . '-02-04', self::YEAR . '-02-04', []);
        $mixed2 = $this->booking('0.50', self::YEAR . '-02-05', self::YEAR . '-02-05', [
            $this->group('GA3', $a),
            $this->group('GB2', $b),
        ]);

        $overview = $this->overview([(int) $a->id => 50]);

        $this->assertSame('5.00', $overview->total);
        $this->assertSame([(int) $none->id, (int) $none2->id], array_map(static fn ($f) => (int) $f->id, $overview->withoutItem));
        $this->assertSame('8.25', $overview->withoutItemTotal);
        $this->assertSame([(int) $mixed->id, (int) $mixed2->id], array_map(static fn ($f) => (int) $f->id, $overview->ambiguous));
        $this->assertSame('3.00', $overview->ambiguousTotal);
    }

    public function testRowsFollowSortOrderAndItemsWithoutAmountsAreMissing(): void
    {
        $late = $this->item('Spät', 905);
        $early = $this->item('Früh', 901);
        $this->item('Leer', 903);
        $this->booking('1.00', self::YEAR . '-02-01', self::YEAR . '-02-01', [$this->group('GL', $late)]);
        $this->booking('2.00', self::YEAR . '-02-02', self::YEAR . '-02-02', [$this->group('GE', $early)]);

        $overview = $this->overview();

        $this->assertSame(
            [(int) $early->id, (int) $late->id],
            array_map(static fn ($row) => (int) $row->item->id, $overview->rows)
        );
    }

    public function testOwnItemBeatsGroupAndFinanceIdsListOnlyItemRows(): void
    {
        $groupItem = $this->item('Gruppe');
        $ownItem = $this->item('Eigener');
        $group = $this->group('G', $groupItem);
        $own = $this->booking('9.00', self::YEAR . '-02-01', self::YEAR . '-02-01', [$group]);
        $own->grant_item_id = $ownItem->id;
        $own->save();
        $viaGroup = $this->booking('1.00', self::YEAR . '-02-02', self::YEAR . '-02-02', [$group]);
        $this->booking('3.00', self::YEAR . '-02-03', self::YEAR . '-02-03', [$this->group('Leer', null)]);

        $overview = $this->overview();

        $this->assertSame('9.00', $overview->rows[1]->gross);
        $this->assertEqualsCanonicalizing([(int) $own->id, (int) $viaGroup->id], $overview->financeIds());
    }

    /** @param array<int, int> $shares */
    private function overview(array $shares = []): \App\Services\Grants\GrantOverview
    {
        return $this->service->runningCosts(
            CarbonImmutable::create(self::YEAR, 1, 1),
            CarbonImmutable::create(self::YEAR, 6, 30),
            $shares
        );
    }

    private function item(string $name, ?int $sortOrder = null): GrantItem
    {
        return GrantItem::create([
            'name' => $name . $this->suffix,
            'sort_order' => $sortOrder ?? $this->sortOrder++,
            'is_active' => true,
        ]);
    }

    private function group(string $name, ?GrantItem $item): FinanceGroup
    {
        $group = FinanceGroup::firstOrCreate(['name' => $name . $this->suffix]);
        $group->grant_item_id = $item?->id;
        $group->save();

        return $group;
    }

    /** @param list<FinanceGroup> $groups */
    private function booking(
        string $amount,
        string $invoiceDate,
        ?string $paymentDate,
        array $groups,
        string $type = Finance::TYPE_EXPENSE
    ): Finance {
        $finance = $this->bookings->save(null, [
            'invoice_date' => $invoiceDate,
            'payment_date' => $paymentDate,
            'description' => 'Förderung',
            'type' => $type,
            'amount' => $amount,
            'finance_account_id' => $this->fixtureAccountId(),
            'payment_method' => Finance::PAYMENT_METHOD_BANK_TRANSFER,
        ], array_map(static fn (FinanceGroup $g): string => (string) $g->name, $groups), 1);
        $this->assertNotNull($finance);

        return $finance;
    }
}
