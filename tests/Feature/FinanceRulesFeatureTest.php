<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BudgetCategory;
use App\Models\BudgetItem;
use App\Models\Finance;
use App\Models\FinanceAccount;
use App\Models\FinanceGroup;
use App\Models\FinanceRevision;
use App\Models\Setting;
use App\Services\BudgetService;
use App\Services\FinanceAccountService;
use App\Services\FinanceAccountWriteService;
use App\Services\FinanceBookingService;
use App\Services\FinanceCsvExportService;
use App\Services\FinanceGroupBudgetRule;
use App\Services\FinanceGroupConflictException;
use App\Services\FinanceJournalService;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Rechenregeln der Kassa, die ein Mutationslauf als ungeprüft gemeldet hat: Summen über
 * mehrere Zeilen, der erste und der letzte Tag eines Zeitraums, die Vergabe der Laufnummern.
 */
final class FinanceRulesFeatureTest extends TestCase
{
    use FinanceAccountFixture;

    /** Weit weg von allem, was andere Tests oder der Seed-Bestand anlegen. */
    private const YEAR = 2071;

    private FinanceJournalService $journal;
    private FinanceBookingService $bookings;
    private BudgetService $budget;
    private string $suffix;

    protected function setUp(): void
    {
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        $this->fiscalYearStartsOn('01.09.');
        $this->journal = new FinanceJournalService();
        $this->journal->setClosedUntil(null);
        $this->budget = new BudgetService();
        $this->bookings = new FinanceBookingService($this->journal, new FinanceGroupBudgetRule($this->budget));
        $this->suffix = ' ' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Capsule::connection()->rollBack();
    }

    /** @param array{0: int, 1: int} $expected */
    #[DataProvider('fiscalConfigProvider')]
    public function testFiscalConfigKeepsValidDaysAndReplacesInvalidOnes(string $setting, array $expected): void
    {
        $this->fiscalYearStartsOn($setting);

        $this->assertSame($expected, array_slice($this->budget->getFiscalConfig(), 0, 2));
    }

    /** @return iterable<string, array{0: string, 1: array{0: int, 1: int}}> */
    public static function fiscalConfigProvider(): iterable
    {
        yield 'Mitte des Monats' => ['15.02.', [15, 2]];
        yield 'letzter gültiger Tag' => ['31.12.', [31, 12]];
        yield 'Tag zu groß' => ['32.03.', [1, 3]];
        yield 'Tag Null' => ['0.03.', [1, 3]];
        yield 'Monat zu groß' => ['05.13.', [5, 9]];
        yield 'kein Datum' => ['Unsinn', [1, 9]];
    }

    #[DataProvider('todayProvider')]
    public function testTheFiscalYearChangesOnItsFirstDay(string $today, int $expected): void
    {
        $this->fiscalYearStartsOn('15.09.');
        Carbon::setTestNow($today);

        $this->assertSame($expected, $this->budget->defaultFiscalYearStart());
    }

    /** @return iterable<string, array{0: string, 1: int}> */
    public static function todayProvider(): iterable
    {
        yield 'Vormonat, später Tag' => ['2071-08-20', 2070];
        yield 'letzter Tag' => ['2071-09-14', 2070];
        yield 'erster Tag' => ['2071-09-15', 2071];
        yield 'Folgemonat, früher Tag' => ['2071-10-01', 2071];
    }

    /** Auch das Ende eines Jahres richtet sich nach dem Februar, in dem es liegt. */
    public function testTheFiscalYearEndsInALeapYearOnTheRightDay(): void
    {
        $this->assertSame('2072-02-28', $this->budget->datesForYear(2071, 29, 2)[1]->format('Y-m-d'));
        $this->assertSame('2073-02-27', $this->budget->datesForYear(2072, 29, 2)[1]->format('Y-m-d'));
    }

    public function testAvailableYearsCoverThePlanningSpanAndEveryBudgetedYear(): void
    {
        $this->category('Früher', Finance::TYPE_INCOME, ['1.00'], 2060);
        Carbon::setTestNow('2071-10-01');
        $existing = BudgetCategory::query()->distinct()->pluck('fiscal_year_start')->map(intval(...))->all();
        $expected = array_unique([2060, ...range(2069, 2074), ...$existing]);
        sort($expected);

        $years = $this->budget->buildAvailableYears();

        $this->assertSame($expected, array_keys($years));
        $this->assertSame('01.09.2071 – 31.08.2072', $years[2071]);
    }

    public function testBudgetTotalsAddUpEveryCategory(): void
    {
        $concert = $this->category('Konzert', Finance::TYPE_EXPENSE, ['100.25', '50.00']);
        $travel = $this->category('Reise', Finance::TYPE_EXPENSE, ['20.50']);
        $this->booking('30.15', '2071-09-01', [$concert]);
        $this->booking('10.10', '2072-08-31', [$travel]);
        $this->booking('999.00', '2071-08-31', [$travel]);

        $overview = $this->budget->getOverview(self::YEAR);

        $this->assertSame(['120.10', '10.40'], array_column($overview['expense'], 'diff'));
        $this->assertSame(
            ['planned' => '170.75', 'actual' => '40.25', 'diff' => '130.50', 'reversed' => '0.00'],
            $overview['totals']['expense']
        );
        $this->assertSame([], $overview['income']);
        $this->assertFalse($overview['has_reversals']);
    }

    #[DataProvider('typeProvider')]
    public function testAReversalOnEitherSideIsAnnounced(string $type): void
    {
        $group = $this->category('Konzert', $type, ['100.00']);
        $original = $this->booking('30.15', '2071-10-01', [$group], $type);
        $this->bookings->reverse($original, 1);

        $overview = $this->budget->getOverview(self::YEAR);

        $this->assertSame('30.15', $overview['totals'][$type]['reversed']);
        $this->assertSame('0.00', $overview['totals'][$type]['actual']);
        $this->assertTrue($overview['has_reversals']);
    }

    /** @return iterable<string, array{0: string}> */
    public static function typeProvider(): iterable
    {
        yield 'Einnahme' => [Finance::TYPE_INCOME];
        yield 'Ausgabe' => [Finance::TYPE_EXPENSE];
    }

    /** Eine Laufnummer wird nie ein zweites Mal vergeben, auch wenn ihre Buchung weg ist. */
    public function testARunningNumberIsNeverReused(): void
    {
        $first = $this->booking('1.00', '2071-10-01');
        $second = $this->booking('1.00', '2071-10-02');
        $this->assertSame($first->running_number + 1, $second->running_number);
        FinanceRevision::where('finance_id', $second->id)->delete();
        $second->delete();

        $this->assertSame($second->running_number + 1, $this->booking('1.00', '2071-10-03')->running_number);
    }

    /** Hinkt der Zähler der Tabelle hinterher, zählt die Tabelle. */
    public function testTheRunningNumberCatchesUpWithTheTable(): void
    {
        $highest = $this->booking('1.00', '2071-10-01')->running_number;
        Setting::where('setting_key', Setting::KEY_NEXT_RUNNING_NUMBER)->update(['setting_value' => '0']);

        $this->assertSame($highest + 1, $this->booking('1.00', '2071-10-02')->running_number);
    }

    #[DataProvider('lockProvider')]
    public function testTheClosedPeriodIncludesItsLastDay(?string $paymentDate, bool $locked): void
    {
        $this->journal->setClosedUntil('2071-12-31');

        $this->assertSame($locked, $this->journal->isLocked($paymentDate));
    }

    /** @return iterable<string, array{0: string|null, 1: bool}> */
    public static function lockProvider(): iterable
    {
        yield 'letzter gesperrter Tag' => ['2071-12-31', true];
        yield 'erster offener Tag' => ['2072-01-01', false];
        yield 'offener Posten' => [null, false];
    }

    public function testReopeningThePeriodUnlocksIt(): void
    {
        $this->journal->setClosedUntil('2071-12-31');
        $this->journal->setClosedUntil('');

        $this->assertNull($this->journal->closedUntil());
        $this->assertFalse($this->journal->isLocked('2071-01-01'));
    }

    /** Weder hinaus aus dem abgeschlossenen Zeitraum noch hinein. */
    public function testABookingCannotBeMovedAcrossTheClosingDate(): void
    {
        $closed = $this->booking('1.00', '2071-12-31');
        $open = $this->booking('1.00', '2072-01-01');
        $this->journal->setClosedUntil('2071-12-31');

        $this->assertNull($this->bookings->save($closed->id, $this->record('1.00', '2072-01-01'), [], 1));
        $this->assertNull($this->bookings->save($open->id, $this->record('1.00', '2071-12-31'), [], 1));
        $this->assertSame('2071-12-31', $closed->refresh()->payment_date?->format('Y-m-d'));
        $this->assertSame('2072-01-01', $open->refresh()->payment_date?->format('Y-m-d'));
    }

    public function testAReversalIsRecordedInTheJournal(): void
    {
        $original = $this->booking('1.00', '2071-10-01');

        $reversal = $this->bookings->reverse($original, 1);

        $this->assertNotNull($reversal);
        $this->assertSame(
            [FinanceRevision::ACTION_REVERSE],
            FinanceRevision::where('finance_id', $reversal->id)->pluck('action')->all()
        );
    }

    /** Eine gesperrte Buchung in der Auswahl hält die dahinter nicht auf. */
    public function testABulkChangeSkipsTheLockedBookingOnly(): void
    {
        $closed = $this->booking('1.00', '2071-10-01');
        $open = $this->booking('1.00', '2072-02-01');
        $this->journal->setClosedUntil('2071-12-31');
        $group = 'Stapel' . $this->suffix;

        $this->bookings->bulkChangeGroup([$closed->id, $open->id], $group, FinanceBookingService::BULK_ADD, 1);

        $this->assertSame([], $closed->refresh()->groupNames());
        $this->assertSame([$group], $open->refresh()->groupNames());
    }

    public function testOnlyBookingsOfTheYearWithASecondBudgetedGroupConflict(): void
    {
        $first = $this->category('Konzert', Finance::TYPE_EXPENSE, ['1.00']);
        $second = $this->category('Reise', Finance::TYPE_EXPENSE, ['1.00']);
        $rows = [];
        foreach (['2071-08-31', '2071-09-01', '2072-08-31', '2072-09-01'] as $date) {
            $rows[$date] = $this->rawBooking('1.00', $date, [$first, $second]);
        }
        $this->rawBooking('1.00', '2071-10-01', [$first]);

        $this->assertSame(
            [$rows['2071-09-01']->id, $rows['2072-08-31']->id],
            (new FinanceGroupBudgetRule($this->budget))->conflictingBookingIds((int) $first->id, self::YEAR)
        );
    }

    /** Der Tag der Zahlung entscheidet, die Rechnung nur bei offenen Posten. */
    #[DataProvider('fiscalYearProvider')]
    public function testTheFiscalYearOfABookingFollowsThePayment(?string $paid, string $invoiced, int $expected): void
    {
        $this->fiscalYearStartsOn('15.09.');

        $this->assertSame(
            $expected,
            (new FinanceGroupBudgetRule($this->budget))->fiscalYearOf($paid, $invoiced)
        );
    }

    /** @return iterable<string, array{0: string|null, 1: string, 2: int}> */
    public static function fiscalYearProvider(): iterable
    {
        yield 'letzter Tag des alten Jahres' => ['2071-09-14', '2071-10-01', 2070];
        yield 'erster Tag des neuen Jahres' => ['2071-09-15', '2071-08-01', 2071];
        yield 'offener Posten' => [null, '2071-08-01', 2070];
    }

    /** Budgetiert ist nur das Jahr der Zahlung; im Jahr der Rechnung gäbe es keinen Konflikt. */
    public function testTheBudgetConflictIsCheckedInTheYearOfThePayment(): void
    {
        $groups = [
            (string) $this->category('Konzert', Finance::TYPE_EXPENSE, ['1.00'])->name,
            (string) $this->category('Reise', Finance::TYPE_EXPENSE, ['1.00'])->name,
        ];

        $this->expectException(FinanceGroupConflictException::class);
        $this->bookings->save(
            null,
            ['invoice_date' => '2071-08-31'] + $this->record('1.00', '2071-09-01'),
            $groups,
            1
        );
    }

    public function testABulkChangeGoesOnAfterAnUnchangedBooking(): void
    {
        $group = FinanceGroup::create(['name' => 'Stapel' . $this->suffix]);
        $already = $this->booking('1.00', '2071-10-01', [$group]);
        $other = $this->booking('1.00', '2071-10-02');

        $this->bookings->bulkChangeGroup(
            [$already->id, $other->id],
            (string) $group->name,
            FinanceBookingService::BULK_ADD,
            1
        );

        $this->assertSame([$group->name], $other->refresh()->groupNames());
    }

    public function testStatementTotalsAddUpEveryAccount(): void
    {
        $period = [Carbon::parse('2071-09-01'), Carbon::parse('2072-08-31')];
        $service = new FinanceAccountService();
        $before = $service->statement(...$period)['totals'];
        foreach (['10.10', '20.20'] as $index => $amount) {
            $account = $this->account('Konto ' . $index, '100.00', '2071-10-01');
            $this->rawBooking($amount, '2071-10-01', [], Finance::TYPE_INCOME, $account);
            $this->rawBooking($amount, '2071-09-30', [], Finance::TYPE_INCOME, $account);
        }

        $after = $service->statement(...$period)['totals'];

        $this->assertEqualsWithDelta(30.30, $after['income'] - $before['income'], 0.001);
        $this->assertEqualsWithDelta(230.30, $after['closing'] - $before['closing'], 0.001);
        $this->assertSame(2, $after['before_opening_count'] - $before['before_opening_count']);
    }

    /** Ein Stichtag darf auch dann nicht wandern, wenn nur einer der beiden Tage gesperrt ist. */
    public function testTheOpeningDateCannotLeaveTheClosedPeriod(): void
    {
        $account = $this->account('Gesperrt', '100.00', '2071-10-01');
        $this->journal->setClosedUntil('2071-12-31');

        $result = (new FinanceAccountWriteService($this->journal))
            ->save((int) $account->id, $this->accountPayload($account, '100.00', '2072-01-01'), 1);

        $this->assertNull($result['account']);
        $this->assertStringContainsString('31.12.2071', (string) $result['error']);
        $this->assertSame('2071-10-01', FinanceAccountService::openingDate($account->refresh()));
    }

    public function testAChangedOpeningBalanceIsLoggedWithBothValues(): void
    {
        $handler = new TestHandler();
        $writer = new FinanceAccountWriteService($this->journal, new Logger('test', [$handler]));
        $account = $this->account('Offen', '100.00', '2071-10-01');

        $writer->save((int) $account->id, $this->accountPayload($account, '100.00', '2071-10-01'), 7);
        $this->assertSame([], $this->openingChanges($handler));

        $writer->save((int) $account->id, $this->accountPayload($account, '250.00', '2071-10-01'), 7);
        $this->assertSame(
            [['opening_balance' => ['from' => '100.00', 'to' => '250.00']]],
            $this->openingChanges($handler)
        );
    }

    /** Excel überliest führenden Leerraum und wertet das erste sichtbare Zeichen aus. */
    public function testAFormulaBehindWhitespaceIsNeutralized(): void
    {
        $finance = $this->rawBooking('1.00', '2071-10-01', [], Finance::TYPE_INCOME);
        $finance->update(['description' => " \t=1+1"]);

        $csv = (new FinanceCsvExportService())->build([$finance->refresh()]);

        $this->assertStringContainsString("' \t=1+1", $csv);
        $this->assertStringContainsString('Eingang', $csv);
        $this->assertStringNotContainsString('Ausgang', $csv);
    }

    private function fiscalYearStartsOn(string $value): void
    {
        Setting::updateOrCreate(['setting_key' => Setting::KEY_FISCAL_YEAR_START], ['setting_value' => $value]);
    }

    /** @param list<string> $planned */
    private function category(string $name, string $type, array $planned, int $year = self::YEAR): FinanceGroup
    {
        $group = FinanceGroup::create(['name' => $name . $this->suffix]);
        $category = BudgetCategory::create([
            'fiscal_year_start' => $year, 'finance_group_id' => $group->id, 'type' => $type,
        ]);
        foreach ($planned as $amount) {
            BudgetItem::create([
                'budget_category_id' => $category->id, 'description' => 'Plan', 'planned_amount' => $amount,
            ]);
        }

        return $group;
    }

    /** @return array<string, mixed> */
    private function record(string $amount, string $date, string $type = Finance::TYPE_EXPENSE): array
    {
        return [
            'invoice_date' => $date,
            'payment_date' => $date,
            'description' => 'Regelprobe',
            'type' => $type,
            'amount' => $amount,
            'payment_method' => 'bank_transfer',
            'finance_account_id' => $this->fixtureAccountId(),
        ];
    }

    /** @param list<FinanceGroup> $groups */
    private function booking(
        string $amount,
        string $date,
        array $groups = [],
        string $type = Finance::TYPE_EXPENSE
    ): Finance {
        $names = array_map(static fn (FinanceGroup $group): string => (string) $group->name, $groups);
        $finance = $this->bookings->save(null, $this->record($amount, $date, $type), $names, 1);
        $this->assertNotNull($finance);

        return $finance;
    }

    /**
     * An den Regeln vorbei gespeichert, für Bestände, die es so nicht mehr geben dürfte.
     *
     * @param list<FinanceGroup> $groups
     */
    private function rawBooking(
        string $amount,
        string $date,
        array $groups,
        string $type = Finance::TYPE_EXPENSE,
        ?FinanceAccount $account = null
    ): Finance {
        $finance = Finance::create([
            'running_number' => (int) Finance::max('running_number') + 1,
            'finance_account_id' => $account->id ?? $this->fixtureAccountId(),
        ] + $this->record($amount, $date, $type));
        $finance->groups()->attach(array_column($groups, 'id'));

        return $finance;
    }

    private function account(string $name, string $balance, string $date): FinanceAccount
    {
        return FinanceAccount::create([
            'name' => $name . $this->suffix, 'type' => FinanceAccount::TYPE_BANK, 'iban' => null,
            'opening_balance' => $balance, 'opening_date' => $date, 'is_active' => true, 'sort_order' => 999,
        ]);
    }

    /** @return array<string, mixed> */
    private function accountPayload(FinanceAccount $account, string $balance, string $date): array
    {
        return [
            'name' => $account->name, 'type' => $account->type, 'opening_balance' => $balance, 'opening_date' => $date,
        ];
    }

    /** @return list<mixed> */
    private function openingChanges(TestHandler $handler): array
    {
        $changes = [];
        foreach ($handler->getRecords() as $record) {
            if (($record->context['event'] ?? null) === 'finance.account.opening_changed') {
                $changes[] = $record->context['changes'];
            }
        }

        return $changes;
    }
}
