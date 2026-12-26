<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\BudgetController;
use App\Models\BudgetCategory;
use App\Models\BudgetItem;
use App\Models\FinanceGroup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Budgetkategorien und Posten lassen sich anlegen, ändern und löschen, und die Seite
 * zeigt sie.
 *
 * Der ganze Controller lief in keinem Test; geprüft war nur, dass Zeichenketten in
 * seinem Quelltext stehen.
 */
final class BudgetControllerFeatureTest extends TestCase
{
    use RendersRealPages;

    private const YEAR = 2091;
    private const MANAGER = ['user_id' => 1, 'can_manage_budget' => true];

    private function group(string $name): FinanceGroup
    {
        return FinanceGroup::create(['name' => $name . ' ' . bin2hex(random_bytes(4))]);
    }

    private function category(string $groupName = 'Noten'): BudgetCategory
    {
        return BudgetCategory::create([
            'fiscal_year_start' => self::YEAR,
            'finance_group_id' => $this->group($groupName)->id,
            'type' => 'expense',
        ]);
    }

    private function item(BudgetCategory $category): BudgetItem
    {
        return BudgetItem::create([
            'budget_category_id' => $category->id,
            'description' => 'Chorpartituren',
            'planned_amount' => '100.00',
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $args
     */
    private function post(string $action, array $body = [], array $args = []): ResponseInterface
    {
        $controller = $this->controllerFor(BudgetController::class, self::MANAGER);
        $request = $this->makeRequest('POST', '/budget', $body);

        return $args === []
            ? $controller->{$action}($request, $this->makeResponse())
            : $controller->{$action}($request, $this->makeResponse(), $args);
    }

    /** @param array<string, mixed> $session */
    private function renderYear(array $session): \DOMXPath
    {
        return $this->page($this->controllerFor(BudgetController::class, $session)->index(
            $this->makeRequest('GET', '/budget', [], ['year' => (string) self::YEAR]),
            $this->makeResponse()
        ));
    }

    public function testThePageShowsCategoriesWithTheirPlannedSum(): void
    {
        $category = $this->category();
        $this->item($category);
        BudgetItem::create([
            'budget_category_id' => $category->id,
            'description' => 'Leihgebühr',
            'planned_amount' => '1150.50',
        ]);

        $page = $this->renderYear(self::MANAGER);

        $header = $this->textOf($page, '//button[@data-bs-target="#items-' . $category->id . '"]');
        $this->assertStringContainsString((string) $category->group_name, $header);
        $this->assertStringContainsString('Geplant: 1.250,50 €', $header);
        $rows = $this->textOf($page, '//div[@id="items-' . $category->id . '"]//tbody');
        $this->assertStringContainsString('Chorpartituren', $rows);
        $this->assertStringContainsString('Leihgebühr', $rows);
    }

    public function testOnlyBudgetManagersGetTheWriteControls(): void
    {
        $category = $this->category();
        $edit = '//*[@id="modal-edit-category-' . $category->id . '"]';
        $shown = '//button[@data-bs-target="#items-' . $category->id . '"]';

        $this->assertSame(1, $this->matchCount($this->renderYear(self::MANAGER), $edit));

        $reader = $this->renderYear(['user_id' => 1, 'can_read_finances' => true]);
        $this->assertSame(1, $this->matchCount($reader, $shown), 'Lesen bleibt möglich.');
        $this->assertSame(0, $this->matchCount($reader, $edit));
    }

    public function testACategoryIsCreatedForTheChosenGroup(): void
    {
        $group = $this->group('Konzert');

        $response = $this->post('createCategory', [
            'fiscal_year_start' => (string) self::YEAR,
            'type' => 'income',
            'finance_group_id' => (string) $group->id,
        ]);

        $this->assertRedirect($response, '/budget?year=' . self::YEAR);
        $this->assertSame(1, BudgetCategory::where([
            'fiscal_year_start' => self::YEAR,
            'finance_group_id' => $group->id,
            'type' => 'income',
        ])->count());
        $this->assertSame('Kategorie erfolgreich angelegt.', $_SESSION['success'] ?? null);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function invalidCategories(): iterable
    {
        yield 'Jahr außerhalb' => [['fiscal_year_start' => '1899']];
        yield 'unbekannte Art' => [['type' => 'gift']];
        yield 'keine Gruppe' => [['finance_group_id' => '0']];
    }

    /** @param array<string, string> $override */
    #[DataProvider('invalidCategories')]
    public function testAnInvalidCategoryIsRejected(array $override): void
    {
        $before = BudgetCategory::count();

        $this->post('createCategory', $override + [
            'fiscal_year_start' => (string) self::YEAR,
            'type' => 'expense',
            'finance_group_id' => (string) $this->group('Reise')->id,
        ]);

        $this->assertSame($before, BudgetCategory::count());
        $this->assertSame('Ungültige Eingabe. Bitte alle Felder ausfüllen.', $_SESSION['error'] ?? null);
    }

    public function testTheSameCategoryIsNotCreatedTwice(): void
    {
        $category = $this->category();

        $this->post('createCategory', [
            'fiscal_year_start' => (string) self::YEAR,
            'type' => 'expense',
            'finance_group_id' => (string) $category->finance_group_id,
        ]);

        $this->assertSame(1, BudgetCategory::where('fiscal_year_start', self::YEAR)->count());
        $this->assertStringContainsString('existiert bereits', (string) ($_SESSION['error'] ?? ''));
    }

    public function testACategoryMovesToAnotherGroup(): void
    {
        $category = $this->category();
        $target = $this->group('Probenwochenende');

        $response = $this->post(
            'updateCategory',
            ['finance_group_id' => (string) $target->id],
            ['id' => (string) $category->id]
        );

        $this->assertRedirect($response, '/budget?year=' . self::YEAR);
        $this->assertSame((int) $target->id, $category->fresh()?->finance_group_id);
    }

    public function testDeletingACategoryTakesItsItemsAlong(): void
    {
        $category = $this->category();
        $item = $this->item($category);
        $other = $this->category('Saalmiete');

        $response = $this->post('deleteCategory', [], ['id' => (string) $category->id]);

        $this->assertRedirect($response, '/budget?year=' . self::YEAR);
        $this->assertNull(BudgetCategory::find($category->id));
        $this->assertNull(BudgetItem::find($item->id));
        $this->assertNotNull(BudgetCategory::find($other->id));
    }

    public function testAnItemIsCreatedWithTheGermanAmount(): void
    {
        $category = $this->category();

        $response = $this->post(
            'createItem',
            ['description' => ' Notenmappen ', 'planned_amount' => '1.234,50'],
            ['id' => (string) $category->id]
        );

        $this->assertRedirect($response, '/budget?year=' . self::YEAR);
        $item = BudgetItem::where('budget_category_id', $category->id)->firstOrFail();
        $this->assertSame('Notenmappen', $item->description);
        $this->assertSame('1234.50', $item->planned_amount);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidItems(): iterable
    {
        yield 'ohne Bezeichnung' => [' ', '10,00'];
        yield 'kein Betrag' => ['Mappen', 'viel'];
        yield 'negativer Betrag' => ['Mappen', '-5,00'];
    }

    #[DataProvider('invalidItems')]
    public function testAnInvalidItemIsNeitherCreatedNorSaved(string $description, string $amount): void
    {
        $category = $this->category();
        $item = $this->item($category);
        $body = ['description' => $description, 'planned_amount' => $amount];

        $this->post('createItem', $body, ['id' => (string) $category->id]);
        $this->assertStringContainsString('Ungültige Eingabe', (string) ($_SESSION['error'] ?? ''));
        $this->post('updateItem', $body, ['id' => (string) $item->id]);
        $this->assertStringContainsString('Ungültige Eingabe', (string) ($_SESSION['error'] ?? ''));

        $this->assertSame(1, BudgetItem::where('budget_category_id', $category->id)->count());
        $this->assertSame('Chorpartituren', $item->fresh()?->description);
        $this->assertSame('100.00', $item->fresh()?->planned_amount);
    }

    public function testAnItemIsChangedAndDeleted(): void
    {
        $item = $this->item($this->category());

        $changed = $this->post(
            'updateItem',
            ['description' => 'Klavierauszüge', 'planned_amount' => '80'],
            ['id' => (string) $item->id]
        );
        $this->assertRedirect($changed, '/budget?year=' . self::YEAR);
        $this->assertSame('Klavierauszüge', $item->fresh()?->description);
        $this->assertSame('80.00', $item->fresh()?->planned_amount);

        $deleted = $this->post('deleteItem', [], ['id' => (string) $item->id]);
        $this->assertRedirect($deleted, '/budget?year=' . self::YEAR);
        $this->assertNull(BudgetItem::find($item->id));
    }

    /** @return iterable<string, array{string, string}> */
    public static function actionsOnMissingRows(): iterable
    {
        yield 'Kategorie ändern' => ['updateCategory', 'Kategorie nicht gefunden.'];
        yield 'Kategorie löschen' => ['deleteCategory', 'Kategorie nicht gefunden.'];
        yield 'Posten anlegen' => ['createItem', 'Kategorie nicht gefunden.'];
        yield 'Posten ändern' => ['updateItem', 'Posten nicht gefunden.'];
        yield 'Posten löschen' => ['deleteItem', 'Posten nicht gefunden.'];
    }

    #[DataProvider('actionsOnMissingRows')]
    public function testAMissingRowLeadsBackWithAReason(string $action, string $message): void
    {
        $response = $this->post($action, [], ['id' => '999999999']);

        $this->assertRedirect($response, '/budget');
        $this->assertSame($message, $_SESSION['error'] ?? null);
    }
}
