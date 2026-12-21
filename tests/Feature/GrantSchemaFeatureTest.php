<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Finance;
use App\Models\FinanceAccount;
use App\Models\FinanceGroup;
use App\Models\GrantItem;
use App\Models\GrantProject;
use App\Util\EntityType;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Förderübersicht, Schema: die Startposten der Migration und die Regeln, die
 * der Datenbank überlassen sind (kein Löschen verwendeter Posten, eine Gruppe
 * höchstens ein Förderprojekt).
 */
final class GrantSchemaFeatureTest extends TestCase
{
    private const START_ITEMS = [
        'Chorleiterhonorar',
        'Raummiete Proben',
        'Notenkauf',
        'probenrelevantes Material',
        'Instrumente',
        'Technik-Equipment',
        'Chorbekleidung',
        'Ausbildung/Workshop',
        'Honorare Mitwirkende',
        'Raummiete Konzert',
        'Technik/Beleuchtung',
        'Aufnahmen',
        'Werbung',
        'Gebühren (AKM)',
        'Fahrtkosten',
        'Nächtigung',
        'Sonstiges',
    ];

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

    public function testStartItemsAreSeededInSpecOrder(): void
    {
        $names = GrantItem::query()->ordered()->pluck('name')->all();

        $this->assertSame(self::START_ITEMS, $names);
        $this->assertSame('Chorleiterhonorar', $names[0]);
        $this->assertSame('Sonstiges', $names[16]);
        $this->assertSame(10, (int) GrantItem::query()->ordered()->first()->sort_order);
    }

    public function testUsedItemCannotBeDeleted(): void
    {
        $item = GrantItem::query()->where('name', 'Notenkauf')->firstOrFail();
        $account = FinanceAccount::query()->firstOrFail();
        Finance::create([
            'running_number' => 987654,
            'invoice_date' => '2026-01-10',
            'description' => 'Noten',
            'type' => Finance::TYPE_EXPENSE,
            'amount' => '12.50',
            'payment_method' => Finance::PAYMENT_METHOD_CASH,
            'finance_account_id' => $account->id,
        ]);
        $finance = Finance::query()->where('running_number', 987654)->firstOrFail();
        $finance->grant_item_id = $item->id;
        $finance->save();

        $this->assertSame($item->id, $finance->grantItem->id);

        $this->expectException(QueryException::class);
        $item->delete();
    }

    public function testUsedItemOnGroupCannotBeDeleted(): void
    {
        $item = GrantItem::query()->where('name', 'Werbung')->firstOrFail();
        $group = FinanceGroup::create(['name' => 'Schema-Test-Gruppe']);
        $group->grant_item_id = $item->id;
        $group->save();

        $this->assertSame($item->id, $group->grantItem->id);

        $this->expectException(QueryException::class);
        $item->delete();
    }

    public function testGroupCanHaveOnlyOneGrantProject(): void
    {
        $group = FinanceGroup::create(['name' => 'Schema-Test-Projektgruppe']);
        $project = GrantProject::create(['name' => 'Erstes', 'finance_group_id' => $group->id]);

        $this->assertSame($project->id, $group->grantProject->id);
        $this->assertSame($group->id, $project->financeGroup->id);

        $this->expectException(QueryException::class);
        GrantProject::create(['name' => 'Zweites', 'finance_group_id' => $group->id]);
    }

    public function testPlanItemsAreOrderedAndDeletedWithTheProject(): void
    {
        $group = FinanceGroup::create(['name' => 'Schema-Test-Plangruppe']);
        $project = GrantProject::create(['name' => 'Plan', 'finance_group_id' => $group->id]);
        $notes = GrantItem::query()->where('name', 'Notenkauf')->firstOrFail();
        $bus = GrantItem::query()->where('name', 'Fahrtkosten')->firstOrFail();
        $project->planItems()->create(['grant_item_id' => $bus->id, 'planned_amount' => '300.00', 'sort_order' => 20]);
        $project->planItems()->create(['grant_item_id' => $notes->id, 'planned_amount' => '100.00', 'sort_order' => 10]);

        $this->assertSame([$notes->id, $bus->id], $project->planItems()->pluck('grant_item_id')->all());

        $project->delete();

        $this->assertSame(
            0,
            (int) Capsule::table('grant_project_plan_items')->where('grant_project_id', $project->id)->count()
        );
    }

    /**
     * Ein Posten steht in einem Kostenplan höchstens einmal.
     *
     * Gesichert hat das bisher niemand: Der Controller prüfte nicht, und in der
     * Datenbank stand nur ein gewöhnlicher Index. Zwei Zeilen desselben Postens
     * zeigten den Posten in der Plantabelle doppelt, und beim Bearbeiten war
     * nicht zu sehen, welche Zeile welche ist. Entschieden in der Nacharbeit zu
     * Review-Lauf 111.
     */
    public function testTheSameItemCannotBeInAPlanTwice(): void
    {
        $group = FinanceGroup::create(['name' => 'Schema-Test-Doppelposten']);
        $project = GrantProject::create(['name' => 'Doppelt', 'finance_group_id' => $group->id]);
        $notes = GrantItem::query()->where('name', 'Notenkauf')->firstOrFail();
        $project->planItems()->create(['grant_item_id' => $notes->id, 'planned_amount' => '100.00', 'sort_order' => 10]);

        $this->expectException(QueryException::class);
        $project->planItems()->create(['grant_item_id' => $notes->id, 'planned_amount' => '200.00', 'sort_order' => 20]);
    }

    /**
     * Derselbe Posten in zwei verschiedenen Plänen bleibt erlaubt - der
     * Schlüssel greift je Projekt, nicht je Posten.
     */
    public function testTheSameItemMayStandInTwoDifferentPlans(): void
    {
        $notes = GrantItem::query()->where('name', 'Notenkauf')->firstOrFail();
        $firstGroup = FinanceGroup::create(['name' => 'Schema-Test-Plan-A']);
        $secondGroup = FinanceGroup::create(['name' => 'Schema-Test-Plan-B']);
        $first = GrantProject::create(['name' => 'Plan A', 'finance_group_id' => $firstGroup->id]);
        $second = GrantProject::create(['name' => 'Plan B', 'finance_group_id' => $secondGroup->id]);

        $first->planItems()->create(['grant_item_id' => $notes->id, 'planned_amount' => '100.00', 'sort_order' => 10]);
        $second->planItems()->create(['grant_item_id' => $notes->id, 'planned_amount' => '200.00', 'sort_order' => 10]);

        $this->assertSame(1, $first->planItems()->count());
        $this->assertSame(1, $second->planItems()->count());
    }

    /**
     * Was die Anwendung als Pflichtfeld behandelt, sagt auch die Datenbank.
     *
     * 20261218101000 hat die Spalten ohne `'null' => false` angelegt; Phinx
     * macht eine Spalte dann nullbar. Betroffen war alles bis auf die
     * Fremdschlüssel des Kostenplans, die 20261221030000 schon festgezogen hat:
     * der Name eines Postens, obwohl ein eindeutiger Schlüssel darauf steht und
     * der Controller ihn als Pflichtfeld prüft; Reihenfolge und Sichtbarkeit,
     * obwohl jeder Schreibweg beide setzt; Name und Gruppe eines
     * Förderprojekts, obwohl die Abrechnung ohne Gruppe nichts findet; und
     * Betrag und Reihenfolge einer Planzeile. Nachgezogen von 20261221040000.
     *
     * Erreichbar war keine dieser Lücken - alle Schreibwege setzen die Werte.
     * Genau das ist der Punkt: Eine Zusicherung, die allein an der Anwendung
     * hängt, hält nur so lange, wie niemand einen zweiten Schreibweg baut.
     *
     * @return void
     */
    public function testMandatoryGrantColumnsRejectNull(): void
    {
        $mandatory = [
            'grant_items' => ['name', 'sort_order', 'is_active'],
            'grant_projects' => ['name', 'finance_group_id'],
            'grant_project_plan_items' => ['grant_project_id', 'grant_item_id', 'planned_amount', 'sort_order'],
        ];

        foreach ($mandatory as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertSame(
                    'NO',
                    $this->nullabilityOf($table, $column),
                    $table . '.' . $column . ' muss NOT NULL sein.'
                );
            }
        }
    }

    /**
     * Wirklich freiwillige Angaben bleiben nullbar - sonst wäre ein Projekt
     * ohne Zeitraum oder eine Planzeile ohne Notiz nicht mehr anzulegen.
     */
    public function testOptionalGrantColumnsStayNullable(): void
    {
        $optional = [
            'grant_projects' => ['start_date', 'end_date', 'notes'],
            'grant_project_plan_items' => ['note'],
        ];

        foreach ($optional as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertSame(
                    'YES',
                    $this->nullabilityOf($table, $column),
                    $table . '.' . $column . ' ist freiwillig und muss nullbar bleiben.'
                );
            }
        }
    }

    private function nullabilityOf(string $table, string $column): ?string
    {
        $row = Capsule::connection()->selectOne(
            'SELECT IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        );

        $this->assertNotNull($row, $table . '.' . $column . ' gibt es nicht.');

        return (string) $row->IS_NULLABLE;
    }

    public function testGrantProjectIsRegisteredAsEntityType(): void
    {
        $this->assertSame(GrantProject::class, EntityType::map()[GrantProject::ENTITY_TYPE] ?? null);
    }
}
