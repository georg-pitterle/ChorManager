<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Logging\RequestContext;
use App\Models\BudgetCategory;
use App\Models\BudgetItem;
use App\Models\Role;
use App\Models\User;
use App\Services\NameFormatterService;
use App\Services\SessionAuthService;
use App\Util\PasswordHasher;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

final class BudgetFeatureTest extends TestCase
{
    public function testBudgetModelsExposeExpectedMassAssignmentAndCasts(): void
    {
        $category = new BudgetCategory();
        $item = new BudgetItem();

        $this->assertSame('budget_categories', $category->getTable());
        $this->assertSame([
            'fiscal_year_start',
            'finance_group_id',
            'type',
        ], $category->getFillable());
        $this->assertSame('integer', $category->getCasts()['fiscal_year_start'] ?? null);

        $this->assertSame('budget_items', $item->getTable());
        $this->assertSame([
            'budget_category_id',
            'description',
            'planned_amount',
        ], $item->getFillable());
        $this->assertSame('decimal:2', $item->getCasts()['planned_amount'] ?? null);
    }

    public function testBudgetModelsExposeExpectedRelationTypes(): void
    {
        Bootstrap::setupTestDatabase();

        $this->assertInstanceOf(HasMany::class, (new BudgetCategory())->items());
        $this->assertInstanceOf(BelongsTo::class, (new BudgetItem())->category());
    }

    public function testRoleModelAllowsBudgetPermissionMassAssignment(): void
    {
        $fillable = (new Role())->getFillable();
        $sheetArchiveIndex = array_search('can_manage_sheet_archive', $fillable, true);

        $this->assertIsInt($sheetArchiveIndex);
        $this->assertSame('can_manage_budget', $fillable[$sheetArchiveIndex + 1] ?? null);
    }

    /**
     * Das Budget-Recht kommt beim Anmelden in der Sitzung an.
     *
     * Vorher suchte diese Prüfung die Zeichenkette "can_manage_budget" im
     * Quelltext des Dienstes. Seit die Rechte über eine Liste laufen, steht der
     * Name dort nicht mehr wörtlich - am Verhalten ändert das nichts, und genau
     * das gehört geprüft.
     */
    public function testSessionAuthServiceSetsCanManageBudgetKey(): void
    {
        Bootstrap::setupTestDatabase();
        $_SESSION = [];

        $role = Role::create([
            'name' => 'Budget-Rolle ' . bin2hex(random_bytes(4)),
            'hierarchy_level' => 10,
            'can_manage_budget' => 1,
        ]);

        $user = User::create([
            'first_name' => 'Berta',
            'last_name' => 'Budget',
            'email' => 'budget.' . bin2hex(random_bytes(6)) . '@example.test',
            'password' => PasswordHasher::hash('irrelevant'),
            'is_active' => 1,
        ]);
        $user->roles()->attach($role->id);
        $user->load('roles', 'voiceGroups');

        (new SessionAuthService(new NameFormatterService(), new RequestContext()))
            ->setAuthenticatedUser($user);

        $this->assertTrue($_SESSION['can_manage_budget']);

        $user->delete();
        $role->delete();
    }

    /**
     * Der Controller prüft die Art gegen `BudgetCategory::TYPES` und nicht gegen
     * eine eigene Aufzählung.
     *
     * Vorher stand hier die Aufzählung `['income', 'expense']` als Text im Test.
     * Das hielt nur fest, dass im Controller irgendetwas steht - gegen das ENUM
     * der Spalte stand weder im Controller noch hier etwas. Jetzt zeigt der
     * Controller auf die Liste am Modell, und
     * `ModelSchemaConsistencyTest::testWertelistenDeckenDasEnumAb` hält diese
     * Liste gegen `budget_categories.type`. Die Werte stehen damit genau einmal
     * da, und zwar an der Spalte gemessen.
     */
    public function testBudgetControllerValidatesTypeEnum(): void
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/BudgetController.php');
        $this->assertIsString($content);
        $this->assertStringContainsString('in_array($type, BudgetCategory::TYPES, true)', $content);
        $this->assertSame(['income', 'expense'], BudgetCategory::TYPES);
    }

    public function testBudgetControllerNormalizeAmountHandlesComma(): void
    {
        $rc = new \ReflectionClass(\App\Controllers\BudgetController::class);
        $this->assertTrue($rc->hasMethod('normalizeAmount'));
        $method = $rc->getMethod('normalizeAmount');
        $this->assertTrue($method->isPrivate());
    }

    /**
     * Das Budget hatte eine eigene, aeltere Kopie der Betragsnormalisierung. Sie
     * kannte die Tausenderpunkte ohne Dezimalstelle nicht: "1.234.567" hat das
     * Kassabuch angenommen und das Budget als ungueltig abgewiesen. Derselbe
     * Betrag muss an beiden Stellen dasselbe bedeuten.
     */
    #[DataProvider('groupedAmountProvider')]
    public function testBudgetNormalizesAmountsLikeTheCashbook(string $input, string $expected): void
    {
        $rc = new \ReflectionClass(\App\Controllers\BudgetController::class);
        $method = $rc->getMethod('normalizeAmount');
        $controller = $rc->newInstanceWithoutConstructor();

        $this->assertSame(
            $expected,
            $method->invoke($controller, $input),
            sprintf('"%s" muss im Budget wie im Kassabuch gelesen werden.', $input)
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function groupedAmountProvider(): array
    {
        return [
            'Dezimalkomma' => ['1234,50', '1234.50'],
            'Tausenderpunkt mit Dezimalkomma' => ['1.234,50', '1234.50'],
            'Tausenderkomma mit Dezimalpunkt' => ['1,234.50', '1234.50'],
            'Tausenderpunkte ohne Dezimalstelle' => ['1.234.567', '1234567.00'],
            'Tausenderkommas ohne Dezimalstelle' => ['1,234,567', '1234567.00'],
            'Leerzeichen als Gruppierung' => ['1 234,50', '1234.50'],
        ];
    }

    public function testRoleEditScriptBindsBudgetPermissionCheckbox(): void
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/public/js/roles.js');

        $this->assertIsString($content);
        $this->assertStringContainsString('data-budget', $content);
        $this->assertStringContainsString('edit_can_manage_budget', $content);
    }
}
