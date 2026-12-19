<?php

declare(strict_types=1);

namespace Tests\Feature\Grants;

use App\Models\Finance;
use App\Models\FinanceAccount;
use App\Models\FinanceGroup;
use App\Models\GrantItem;
use App\Models\GrantProject;
use App\Services\Grants\GrantItemResolver;
use App\Services\Grants\ResolvedGrantItem;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Wirksamer Posten einer Buchung: eigener Posten, Gruppe, keiner, uneindeutig.
 */
final class GrantItemResolverTest extends TestCase
{
    private static int $number = 975000;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testOwnItemBeatsGroupItem(): void
    {
        $own = $this->item('Notenkauf');
        $viaGroup = $this->item('Werbung');
        $finance = $this->expense($own, [$this->group('Plakate', $viaGroup)]);

        $result = $this->fresh($finance);

        $this->assertSame(ResolvedGrantItem::STATE_OWN, $result->state);
        $this->assertSame($own->id, $result->item->id);
    }

    public function testSingleGroupItemApplies(): void
    {
        $item = $this->item('Werbung');
        $finance = $this->expense(null, [$this->group('Plakate', $item), $this->group('Ohne Posten', null)]);

        $result = $this->fresh($finance);

        $this->assertSame(ResolvedGrantItem::STATE_GROUP, $result->state);
        $this->assertSame($item->id, $result->item->id);
        $this->assertSame([], $result->projectIds);
    }

    public function testTwoGroupsWithSameItemAreUnambiguous(): void
    {
        $item = $this->item('Werbung');
        $finance = $this->expense(null, [$this->group('Plakate', $item), $this->group('Flyer', $item)]);

        $result = $this->fresh($finance);

        $this->assertSame(ResolvedGrantItem::STATE_GROUP, $result->state);
        $this->assertSame($item->id, $result->item->id);
    }

    public function testTwoGroupsWithDifferentItemsAreAmbiguous(): void
    {
        $finance = $this->expense(null, [
            $this->group('Plakate', $this->item('Werbung')),
            $this->group('Noten', $this->item('Notenkauf')),
        ]);

        $result = $this->fresh($finance);

        $this->assertSame(ResolvedGrantItem::STATE_AMBIGUOUS, $result->state);
        $this->assertNull($result->item);
    }

    public function testNoItemAnywhereMeansNone(): void
    {
        $finance = $this->expense(null, [$this->group('Ohne Posten', null)]);

        $result = $this->fresh($finance);

        $this->assertSame(ResolvedGrantItem::STATE_NONE, $result->state);
        $this->assertNull($result->item);
        $this->assertSame([], $result->projectIds);
    }

    public function testProjectGroupIsSkippedButItsProjectIsListed(): void
    {
        $projectGroup = $this->group('Projekt Orgel', $this->item('Instrumente'));
        $project = GrantProject::create(['name' => 'Orgel', 'finance_group_id' => $projectGroup->id]);
        $item = $this->item('Werbung');
        $finance = $this->expense(null, [$projectGroup, $this->group('Plakate', $item)]);

        $result = $this->fresh($finance);

        $this->assertSame(ResolvedGrantItem::STATE_GROUP, $result->state);
        $this->assertSame($item->id, $result->item->id);
        $this->assertSame([(int) $project->id], $result->projectIds);
    }

    public function testProjectGroupAloneYieldsNoneWithProjectId(): void
    {
        $projectGroup = $this->group('Projekt Orgel', $this->item('Instrumente'));
        $project = GrantProject::create(['name' => 'Orgel', 'finance_group_id' => $projectGroup->id]);

        $result = $this->fresh($this->expense(null, [$projectGroup]));

        $this->assertSame(ResolvedGrantItem::STATE_NONE, $result->state);
        $this->assertSame([(int) $project->id], $result->projectIds);
    }

    public function testHiddenItemStaysEffective(): void
    {
        $item = $this->item('Werbung');
        $item->is_active = false;
        $item->save();
        $finance = $this->expense(null, [$this->group('Plakate', $item)]);

        $result = $this->fresh($finance);

        $this->assertSame(ResolvedGrantItem::STATE_GROUP, $result->state);
        $this->assertSame($item->id, $result->item->id);
    }

    public function testResolveManyKeysByFinanceIdWithoutPerBookingQueries(): void
    {
        $werbung = $this->item('Werbung');
        $noten = $this->item('Notenkauf');
        $group = $this->group('Plakate', $werbung);
        $first = $this->expense(null, [$group]);
        $second = $this->expense($noten, []);
        $third = $this->expense(null, []);
        $ids = [$first->id, $second->id, $third->id];

        $finances = Finance::query()->whereIn('id', $ids)->get()->all();
        // Leeren: ein früherer Test im selben Prozess kann das Log schon befüllt haben.
        Capsule::connection()->flushQueryLog();
        Capsule::connection()->enableQueryLog();
        $resolved = (new GrantItemResolver())->resolveMany($finances);
        $queries = count(Capsule::connection()->getQueryLog());
        Capsule::connection()->disableQueryLog();

        $this->assertSame(ResolvedGrantItem::STATE_GROUP, $resolved[$first->id]->state);
        $this->assertSame(ResolvedGrantItem::STATE_OWN, $resolved[$second->id]->state);
        $this->assertSame(ResolvedGrantItem::STATE_NONE, $resolved[$third->id]->state);
        $this->assertLessThanOrEqual(5, $queries, 'Beziehungen werden einmal für alle Buchungen geladen');
    }

    private function fresh(Finance $finance): ResolvedGrantItem
    {
        return (new GrantItemResolver())->resolve(Finance::query()->findOrFail($finance->id));
    }

    private function item(string $name): GrantItem
    {
        return GrantItem::query()->where('name', $name)->firstOrFail();
    }

    private function group(string $name, ?GrantItem $item): FinanceGroup
    {
        $group = FinanceGroup::create(['name' => $name . ' ' . self::$number++]);
        if ($item !== null) {
            $group->grant_item_id = $item->id;
            $group->save();
        }

        return $group;
    }

    /** @param list<FinanceGroup> $groups */
    private function expense(?GrantItem $item, array $groups): Finance
    {
        $finance = Finance::create([
            'running_number' => self::$number++,
            'invoice_date' => '2026-03-01',
            'description' => 'Resolver-Test',
            'type' => Finance::TYPE_EXPENSE,
            'amount' => '10.00',
            'payment_method' => Finance::PAYMENT_METHOD_CASH,
            'finance_account_id' => FinanceAccount::query()->firstOrFail()->id,
        ]);
        if ($item !== null) {
            $finance->grant_item_id = $item->id;
            $finance->save();
        }
        $finance->groups()->sync(array_map(static fn(FinanceGroup $g): int => (int) $g->id, $groups));

        return $finance;
    }
}
