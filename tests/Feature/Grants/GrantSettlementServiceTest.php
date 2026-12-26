<?php

declare(strict_types=1);

namespace Tests\Feature\Grants;

use App\Models\Finance;
use App\Models\FinanceGroup;
use App\Models\GrantItem;
use App\Models\GrantProject;
use App\Models\GrantProjectPlanItem;
use App\Models\Setting;
use App\Services\BudgetService;
use App\Services\FinanceBookingService;
use App\Services\FinanceGroupBudgetRule;
use App\Services\FinanceJournalService;
use App\Services\Grants\GrantItemResolver;
use App\Services\Grants\GrantSettlementService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Feature\FinanceAccountFixture;
use Tests\Unit\Bootstrap;

/**
 * Abrechnung eines Förderprojekts: Plan gegen tatsächliche Ausgaben der Projektgruppe.
 */
final class GrantSettlementServiceTest extends TestCase
{
    use FinanceAccountFixture;

    private FinanceBookingService $bookings;
    private GrantSettlementService $service;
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
        $this->service = new GrantSettlementService(new GrantItemResolver());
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

    /**
     * Seit 20261221030000 steht ein Posten je Plan nur noch einmal, die
     * Zusammenführung zweier Planzeilen desselben Postens ist also kein
     * erreichbarer Zustand mehr und wird hier nicht mehr nachgestellt. Was
     * bleibt, ist der Teil, der weiter trägt: Die Ist-Seite zählt alle
     * Buchungen des Postens, ohne Rücksicht auf das Datum - die Buchung von
     * 2019 und die von 2031 gehören beide dazu.
     */
    public function testActualIsCountedWithoutDateLimit(): void
    {
        $bus = $this->item('Bus');
        $project = $this->project();
        $this->plan($project, $bus, '300.50');
        $this->booking('120.25', '2019-05-01', [$project->financeGroup, $this->group('Kostenart', $bus)]);
        $this->booking('30.00', '2031-05-01', [$project->financeGroup, $this->group('Kostenart', $bus)]);

        $settlement = $this->service->settle($project);

        $this->assertCount(1, $settlement->rows);
        $row = $settlement->rows[0];
        $this->assertSame((int) $bus->id, (int) $row->item->id);
        $this->assertSame('300.50', $row->planned);
        $this->assertSame('150.25', $row->actual);
        $this->assertSame(2, $row->invoiceCount);
        $this->assertSame('300.50', $settlement->plannedTotal);
        $this->assertSame('150.25', $settlement->actualTotal);
    }

    public function testActualWithoutPlanAppearsWithPlanZeroAndPlanWithoutActualWithActualZero(): void
    {
        $planned = $this->item('Geplant');
        $unplanned = $this->item('Ungeplant');
        $project = $this->project();
        $this->plan($project, $planned, '50.00');
        $this->booking('12.00', '2026-02-01', [$project->financeGroup, $this->group('K', $unplanned)]);

        $settlement = $this->service->settle($project);

        $this->assertCount(2, $settlement->rows);
        $byId = [];
        foreach ($settlement->rows as $row) {
            $byId[(int) $row->item->id] = $row;
        }
        $this->assertSame('0.00', $byId[(int) $unplanned->id]->planned);
        $this->assertSame('12.00', $byId[(int) $unplanned->id]->actual);
        $this->assertSame('50.00', $byId[(int) $planned->id]->planned);
        $this->assertSame('0.00', $byId[(int) $planned->id]->actual);
        $this->assertSame(0, $byId[(int) $planned->id]->invoiceCount);
        $this->assertSame('50.00', $settlement->plannedTotal);
        $this->assertSame('12.00', $settlement->actualTotal);
    }

    public function testTotalsAddUpEveryPlanLineAndEveryUnassignedBooking(): void
    {
        $a = $this->item('A');
        $b = $this->item('B');
        $project = $this->project();
        $this->plan($project, $a, '10.25');
        $this->plan($project, $b, '20.50');
        $groups = [$project->financeGroup, $this->group('GA', $a), $this->group('GB', $b)];
        $this->booking('1.10', '2026-02-01', [$project->financeGroup]);
        $this->booking('2.20', '2026-02-02', [$project->financeGroup]);
        $this->booking('3.30', '2026-02-03', $groups);
        $this->booking('4.40', '2026-02-04', $groups);

        $settlement = $this->service->settle($project);

        $this->assertSame('30.75', $settlement->plannedTotal);
        $this->assertSame('3.30', $settlement->withoutItemTotal);
        $this->assertSame('7.70', $settlement->ambiguousTotal);
        $this->assertSame('0.00', $settlement->actualTotal);
    }

    public function testRowsFollowTheItemOrder(): void
    {
        $second = $this->item('Zweiter', 950);
        $first = $this->item('Erster', 940);
        $project = $this->project();
        $this->plan($project, $second, '1.00');
        $this->plan($project, $first, '2.00');

        $settlement = $this->service->settle($project);

        $this->assertSame(
            [(int) $first->id, (int) $second->id],
            array_map(static fn ($row): int => (int) $row->item->id, $settlement->rows)
        );
    }

    public function testReversalPairsIncomeAndOtherProjectsAreLeftOut(): void
    {
        $item = $this->item('Bus');
        $project = $this->project();
        $other = $this->project();
        $kind = $this->group('K', $item);
        $original = $this->booking('70.00', '2026-02-01', [$project->financeGroup, $kind]);
        $this->assertNotNull($this->bookings->reverse($original->fresh(), 1));
        $this->booking('99.00', '2026-02-02', [$project->financeGroup, $kind], Finance::TYPE_INCOME);
        $this->booking('55.00', '2026-02-03', [$other->financeGroup, $kind]);
        $this->booking('3.00', '2026-02-04', [$project->financeGroup, $kind]);

        $settlement = $this->service->settle($project);

        $this->assertSame('3.00', $settlement->actualTotal);
        $this->assertSame(1, $settlement->rows[0]->invoiceCount);
    }

    public function testBookingInTwoProjectGroupsCountsInBothProjects(): void
    {
        $item = $this->item('Bus');
        $a = $this->project();
        $b = $this->project();
        $finance = $this->booking('40.00', '2026-02-01', [$a->financeGroup, $b->financeGroup, $this->group('K', $item)]);

        $this->assertSame('40.00', $this->service->settle($a)->actualTotal);
        $this->assertSame('40.00', $this->service->settle($b)->actualTotal);
        $this->assertSame([(int) $finance->id], $this->service->settle($a)->financeIds());
    }

    public function testOwnItemWinsAndBookingsWithoutOrWithAmbiguousItemGoIntoTheHints(): void
    {
        $bus = $this->item('Bus');
        $hall = $this->item('Halle');
        $project = $this->project();
        $own = $this->booking('10.00', '2026-02-01', [$project->financeGroup]);
        $own->grant_item_id = $bus->id;
        $own->save();
        $none = $this->booking('20.00', '2026-02-02', [$project->financeGroup]);
        $ambiguous = $this->booking(
            '30.00',
            '2026-02-03',
            [$project->financeGroup, $this->group('K1', $bus), $this->group('K2', $hall)]
        );

        $settlement = $this->service->settle($project);

        $this->assertCount(1, $settlement->rows);
        $this->assertSame('10.00', $settlement->actualTotal);
        $this->assertSame([(int) $none->id], array_map(static fn ($f): int => (int) $f->id, $settlement->withoutItem));
        $this->assertSame('20.00', $settlement->withoutItemTotal);
        $this->assertSame(
            [(int) $ambiguous->id],
            array_map(static fn ($f): int => (int) $f->id, $settlement->ambiguous)
        );
        $this->assertSame('30.00', $settlement->ambiguousTotal);
        $this->assertSame([(int) $own->id], $settlement->financeIds());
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

    private function project(): GrantProject
    {
        $group = FinanceGroup::create(['name' => 'Projekt ' . bin2hex(random_bytes(4)) . $this->suffix]);
        $project = GrantProject::create(['name' => 'P' . $this->suffix, 'finance_group_id' => $group->id]);

        return $project->load('financeGroup');
    }

    private function plan(GrantProject $project, GrantItem $item, string $amount): void
    {
        GrantProjectPlanItem::create([
            'grant_project_id' => $project->id,
            'grant_item_id' => $item->id,
            'planned_amount' => $amount,
            'sort_order' => $this->sortOrder++,
        ]);
    }

    /** @param list<FinanceGroup> $groups */
    private function booking(
        string $amount,
        string $invoiceDate,
        array $groups,
        string $type = Finance::TYPE_EXPENSE
    ): Finance {
        $finance = $this->bookings->save(null, [
            'invoice_date' => $invoiceDate,
            'payment_date' => $invoiceDate,
            'description' => 'Projektausgabe',
            'type' => $type,
            'amount' => $amount,
            'finance_account_id' => $this->fixtureAccountId(),
            'payment_method' => Finance::PAYMENT_METHOD_BANK_TRANSFER,
        ], array_map(static fn (FinanceGroup $g): string => (string) $g->name, $groups), 1);
        $this->assertNotNull($finance);

        return $finance;
    }
}
