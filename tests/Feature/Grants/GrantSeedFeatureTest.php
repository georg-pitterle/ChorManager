<?php

declare(strict_types=1);

namespace Tests\Feature\Grants;

use App\Models\GrantItem;
use App\Models\Role;
use App\Services\DevSeedService;
use CreateGrantTables;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Unit\Bootstrap;

require_once dirname(__DIR__, 3) . '/db/migrations/20261218101000_create_grant_tables.php';

/**
 * Der Dev-Seed für die Förderübersicht: die Startposten bleiben auch nach dem
 * Zurücksetzen erhalten, Gruppen und Buchungen tragen Posten, und das Förderprojekt
 * „Konzertreise Südtirol“ kommt mit Kostenplan und Belegen. Die Quelle wird geprüft;
 * ein echter Seed-Lauf gehört nicht in die Suite.
 */
final class GrantSeedFeatureTest extends TestCase
{
    private string $seed;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        $this->seed = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Services/DevSeedService.php');
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        parent::tearDown();
    }

    public function testTheResetWipesTheStartItemsAndTheSeedRestoresThem(): void
    {
        // Ursache: resetTables() leert jede Tabelle außer phinxlog, auch grant_items.
        $this->assertStringContainsString('array_diff($tables, [\'phinxlog\'])', $this->seed);
        $this->assertStringContainsString('$this->seedGrants(', $this->seed);

        GrantItem::query()->delete();
        $this->assertSame(0, GrantItem::query()->count());

        $created = DevSeedService::restoreGrantStartItems();

        $this->assertSame(count(CreateGrantTables::START_ITEMS), $created);
        $items = GrantItem::query()->ordered()->get();
        $this->assertSame(CreateGrantTables::START_ITEMS, $items->pluck('name')->all());
        $this->assertSame(
            range(10, 10 * count(CreateGrantTables::START_ITEMS), 10),
            $items->pluck('sort_order')->all()
        );
        $this->assertSame([true], $items->pluck('is_active')->unique()->values()->all());
    }

    public function testRestoringTheStartItemsTwiceDoesNotDuplicateOrOverwriteThem(): void
    {
        GrantItem::query()->delete();
        DevSeedService::restoreGrantStartItems();
        GrantItem::query()->where('name', 'Notenkauf')->update(['is_active' => false, 'sort_order' => 999]);
        GrantItem::query()->create(['name' => 'Eigener Posten', 'sort_order' => 1000, 'is_active' => true]);

        $this->assertSame(0, DevSeedService::restoreGrantStartItems());

        $this->assertSame(count(CreateGrantTables::START_ITEMS) + 1, GrantItem::query()->count());
        $notes = GrantItem::query()->where('name', 'Notenkauf')->get();
        $this->assertCount(1, $notes);
        $this->assertFalse($notes->first()->is_active);
        $this->assertSame(999, $notes->first()->sort_order);
    }

    public function testRestoreAddsOnlyTheMissingStartItems(): void
    {
        GrantItem::query()->where('name', 'Werbung')->delete();

        $this->assertSame(1, DevSeedService::restoreGrantStartItems());
        $this->assertSame(1, GrantItem::query()->where('name', 'Werbung')->count());
    }

    public function testTheSeedPlansTheSouthTyrolTripWithPlanAndReceipts(): void
    {
        $this->assertStringContainsString("'Konzertreise Südtirol'", $this->seed);

        $plan = (new ReflectionClass(DevSeedService::class))->getConstant('GRANT_TRIP_PLAN');
        $this->assertIsArray($plan);
        $this->assertGreaterThanOrEqual(6, count($plan));
        $this->assertLessThanOrEqual(7, count($plan));
        foreach ($plan as [$itemName, $amount]) {
            $this->assertContains($itemName, CreateGrantTables::START_ITEMS);
            $this->assertGreaterThan(0, $amount);
        }

        $expenses = (new ReflectionClass(DevSeedService::class))->getConstant('GRANT_TRIP_EXPENSES');
        $this->assertIsArray($expenses);
        $itemless = array_filter($expenses, static fn(array $expense): bool => $expense['item'] === null);
        $this->assertNotEmpty($itemless, 'Eine Buchung ohne Posten zeigt den Hinweis.');
        $this->assertNotEmpty(array_diff_key($expenses, $itemless), 'Buchungen mit eigenem Posten füllen die Postenzeilen.');
    }

    public function testTheConcertGroupKeepsBookingsWithAndWithoutAnItem(): void
    {
        $mapping = (new ReflectionClass(DevSeedService::class))->getConstant('GRANT_GROUP_ITEMS');
        $this->assertSame([
            'Notenmaterial' => 'Notenkauf',
            'Raummiete' => 'Raummiete Proben',
            'Technik' => 'Technik-Equipment',
            'Reise' => 'Fahrtkosten',
            'Sonstiges' => 'Sonstiges',
        ], $mapping);
        $this->assertArrayNotHasKey('Konzert', $mapping);

        // Nach Art der Ausgabe statt reihum: Druckkosten (Plakate, Programmhefte) sind
        // Werbung, Verpflegung ist nicht förderfähig und bleibt bewusst ohne Posten.
        $concert = (new ReflectionClass(DevSeedService::class))->getConstant('GRANT_CONCERT_ITEMS');
        $this->assertSame(['Druckkosten' => 'Werbung', 'Verpflegung' => null], $concert);

        // Saalmiete und AKM kommen als eigene Konzert-Buchungen mit eigenem Posten.
        $running = (new ReflectionClass(DevSeedService::class))->getConstant('GRANT_RUNNING_COSTS');
        $concertItems = [];
        foreach ($running as $row) {
            if ($row[1] === 'Konzert') {
                $concertItems[] = $row[4] ?? null;
            }
        }
        $this->assertSame(['Raummiete Konzert', 'Gebühren (AKM)'], $concertItems);
        foreach ($running as $row) {
            if (isset($row[4])) {
                $this->assertContains($row[4], CreateGrantTables::START_ITEMS);
            }
        }
    }

    /**
     * Die laufenden Kosten zeigen das Paket fürs Förderportal: PDF-Rechnungen, ein großes
     * Handyfoto (wird verkleinert), ein Office-Beleg (eigene Datei) und eine Buchung ohne Beleg.
     */
    public function testRunningCostsCarryReceiptsOfEveryKindForThePortalPackage(): void
    {
        $receipts = (new ReflectionClass(DevSeedService::class))->getConstant('GRANT_RUNNING_COST_RECEIPTS');
        $this->assertSame([
            'Mikrofonkabel und Stative' => 'photo',
            'Kopierlizenz Chorsätze' => 'office',
            'Büromaterial Chorarchiv' => null,
        ], $receipts);

        $descriptions = array_column(
            (array) (new ReflectionClass(DevSeedService::class))->getConstant('GRANT_RUNNING_COSTS'),
            0
        );
        foreach (array_keys($receipts) as $description) {
            $this->assertContains($description, $descriptions);
        }
        $this->assertStringContainsString("'pdf' => DevSeedAttachmentFixtures::pdf(", $this->seed);
    }

    public function testTheSeedReportCountsTheGrantData(): void
    {
        $counters = [
            'grant_items',
            'grant_projects',
            'grant_project_plan_items',
            'finance_group_grant_items',
            'finance_grant_items',
        ];

        foreach ($counters as $counter) {
            $this->assertStringContainsString("'" . $counter . "' => 0", $this->seed, $counter);
        }
    }

    public function testTheAdminRoleHoldsTheGrantRight(): void
    {
        $service = (new ReflectionClass(DevSeedService::class))->newInstanceWithoutConstructor();
        $method = (new ReflectionClass(DevSeedService::class))->getMethod('roleDefinitions');
        $admin = null;
        foreach ($method->invoke($service) as $definition) {
            if ($definition['name'] === 'Admin') {
                $admin = $definition;
            }
        }

        $this->assertNotNull($admin);
        $this->assertContains('can_manage_grants', Role::PERMISSIONS);
        $this->assertSame(1, $admin['can_manage_grants']);
    }
}
