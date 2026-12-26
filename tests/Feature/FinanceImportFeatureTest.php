<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\FinanceController;
use App\Models\BudgetCategory;
use App\Models\Finance;
use App\Models\FinanceAccount;
use App\Models\FinanceGroup;
use App\Models\FinanceRevision;
use App\Services\BudgetService;
use App\Services\FinanceBookingService;
use App\Services\FinanceGroupBudgetRule;
use App\Services\FinanceJournalService;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Builder;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\UploadedFile;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

final class FinanceImportFeatureTest extends TestCase
{
    use TestHttpHelpers;
    use BuildsControllers;

    private const TEST_GROUP = 'Import-Testgruppe';

    private FinanceController $controller;
    /** Derselbe Twig-Doppelgänger auch für einen zweiten Controller im Test. */
    private Twig $view;
    private string $tempDir;
    /** @var array<int, array{0: string, 1: array<string, mixed>}> */
    private array $renderCalls = [];
    private int $baselineId = 0;
    private FinanceAccount $defaultAccount;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->baselineId = (int) Finance::max('id');

        // Ohne Konto scheitert der Import an "Bitte ein Konto ... auswählen": ein
        // eigenes, sehr niedrig einsortiertes Bankkonto stellt sicher, dass die
        // automatische Kontowahl (resolveAccount()) unabhängig vom Datenbestand
        // immer genau dieses Konto trifft und keine Buchung am Stichtag scheitert.
        $this->defaultAccount = FinanceAccount::create([
            'name' => 'Import-Testkonto ' . bin2hex(random_bytes(4)),
            'type' => FinanceAccount::TYPE_BANK,
            'opening_balance' => '0.00',
            'opening_date' => '2000-01-01',
            'is_active' => 1,
            'sort_order' => -1000000,
        ]);

        $this->tempDir = sys_get_temp_dir() . '/chormanager_import_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0777, true);

        $this->renderCalls = [];
        $twig = $this->createStub(Twig::class);
        $twig->method('render')->willReturnCallback(
            function (ResponseInterface $response, string $template, array $data = []): ResponseInterface {
                $this->renderCalls[] = [$template, $data];
                return $response;
            }
        );

        $this->view = $twig;
        $this->controller = $this->financeController(['view' => $twig]);

        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        // Gürtel und Hosenträger: DDL anderer Testklassen committet in MySQL
        // implizit und kann die obige Transaktion vorzeitig beenden. Ohne diese
        // Nachreinigung würden durchgerutschte Zeilen die Dublettenerkennung
        // späterer Läufe verfälschen.
        Finance::query()
            ->where('id', '>', $this->baselineId)
            ->whereNotNull('import_hash')
            ->delete();

        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }

        $_SESSION = [];
        parent::tearDown();
    }

    /** Nur die in diesem Test angelegten Buchungen, nie vorhandene Seed-Daten. */
    private function imported(): Builder
    {
        return Finance::query()
            ->where('id', '>', $this->baselineId)
            ->whereNotNull('import_hash');
    }

    private function upload(string $filename, ?string $content = null): UploadedFile
    {
        $content ??= (string) file_get_contents(dirname(__DIR__) . '/Fixtures/bank_statement_sample.csv');
        $path = $this->tempDir . '/' . bin2hex(random_bytes(4)) . '-' . $filename;
        file_put_contents($path, $content);

        return new UploadedFile($path, $filename, null, filesize($path) ?: null, UPLOAD_ERR_OK);
    }

    private function preview(string $filename = 'auszug.csv', ?string $content = null): ResponseInterface
    {
        $request = $this->makeRequest('POST', '/finances/import/preview')
            ->withUploadedFiles(['statement' => $this->upload($filename, $content)]);

        return $this->controller->importPreview($request, $this->makeResponse());
    }

    /**
     * @param list<int> $indexes
     * @param array<int, list<string>> $groups
     */
    private function confirm(array $indexes, array $groups = [], ?int $accountId = null): ResponseInterface
    {
        $body = [
            'selected' => array_map('strval', $indexes),
            'group_names' => $groups,
        ];
        if ($accountId !== null) {
            $body['finance_account_id'] = (string) $accountId;
        }

        $request = $this->makeRequest('POST', '/finances/import/confirm', $body);

        return $this->controller->importConfirm($request, $this->makeResponse());
    }

    public function testImportActionsAndRoutesAreRegisteredBehindFinanceManagement(): void
    {
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Routes.php');
        $this->assertStringContainsString("'/finances/import/preview'", $routes);
        $this->assertStringContainsString("'/finances/import/confirm'", $routes);
        $this->assertStringContainsString("'/finances/import/cancel'", $routes);
        $this->assertStringContainsString('requiresFinanceManagement', $routes);

        $this->assertFileExists(dirname(__DIR__, 2) . '/templates/finances/import.twig');
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/finances/index.twig');
        $this->assertStringContainsString('/finances/import/preview', $index);
    }

    public function testPreviewParsesTheStatementAndStashesItInTheSession(): void
    {
        $response = $this->preview();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(1, $this->renderCalls);
        $this->assertSame('finances/import.twig', $this->renderCalls[0][0]);
        $this->assertCount(4, $this->renderCalls[0][1]['rows']);

        $this->assertArrayHasKey('finance_import', $_SESSION);
        $this->assertCount(4, $_SESSION['finance_import']['rows']);
        $this->assertSame('auszug.csv', $_SESSION['finance_import']['filename']);
    }

    public function testPreviewRejectsNonCsvUploads(): void
    {
        $response = $this->preview('auszug.txt');

        $this->assertRedirect($response, '/finances');
        $this->assertArrayNotHasKey('finance_import', $_SESSION);
        $this->assertStringContainsString('CSV', (string) $_SESSION['error']);
    }

    public function testPreviewRejectsFilesWithAnUnexpectedLayout(): void
    {
        $response = $this->preview('auszug.csv', "Datum;Wert\n01.02.2026;5\n");

        $this->assertRedirect($response, '/finances');
        $this->assertArrayNotHasKey('finance_import', $_SESSION);
        $this->assertStringContainsString('Buchungsdatum', (string) $_SESSION['error']);
    }

    public function testConfirmCreatesBookingsForTheSelectedRowsOnly(): void
    {
        $this->preview();
        $rows = $_SESSION['finance_import']['rows'];

        $response = $this->confirm([0, 1], [0 => [self::TEST_GROUP]]);

        $this->assertRedirect($response, '/finances');
        $this->assertStringContainsString('2 Buchungen importiert', (string) $_SESSION['success']);
        $this->assertArrayNotHasKey('finance_import', $_SESSION);

        $imported = $this->imported()->with('groups')->orderBy('running_number')->get();
        $this->assertCount(2, $imported);

        $first = $imported[0];
        $this->assertSame($rows[0]['invoice_date'], $first->invoice_date->format('Y-m-d'));
        $this->assertSame($rows[0]['type'], $first->type);
        $this->assertSame($rows[0]['amount'], (string) $first->amount);
        $this->assertSame('bank_transfer', $first->payment_method);
        $this->assertSame($rows[0]['import_hash'], $first->import_hash);

        // Ohne Zuordnung fehlen die Buchungen später in den Budget-Ist-Werten.
        $group = FinanceGroup::where('name', self::TEST_GROUP)->first();
        $this->assertNotNull($group);
        $this->assertSame([(int) $group->id], $first->groups->pluck('id')->map('intval')->all());

        $this->assertSame([], $imported[1]->groupNames());
        $this->assertSame($first->running_number + 1, $imported[1]->running_number);
    }

    /**
     * Dieselbe Zeile zweimal ausgewählt bleibt eine Buchung.
     *
     * Die Vorschau schickt je Zeile ein Kästchen, doppelt kann die Liste also
     * nur ankommen, wenn der Beitrag zusammengebaut wurde - und genau dagegen
     * ist die Übernahme gebaut: Sie liest Betrag und Datum ausschließlich aus
     * dem Sitzungsvorrat. Die Kennungen kamen trotzdem ungeprüft durch, und
     * beide Durchgänge trugen dieselbe `import_hash`. Der UNIQUE-Index hielt die
     * zweite Zeile auf - aber als Ausnahme mitten in der Transaktion, und damit
     * fiel der ganze Import aus, auch die zwanzig einwandfreien Zeilen daneben.
     */
    public function testEachImportRowStoresAllChosenGroups(): void
    {
        $this->preview();

        $this->confirm([0], [0 => [self::TEST_GROUP, 'Anlass ' . self::TEST_GROUP]]);

        $this->assertSame(
            ['Anlass ' . self::TEST_GROUP, self::TEST_GROUP],
            $this->imported()->sole()->groupNames()
        );
    }

    /**
     * Eine Zeile mit zwei Budget-Gruppen weist den ganzen Auszug ab. Die Vorschau
     * kommt mit allen Eingaben zurück - Auswahl, Gruppen, Konto - und markiert
     * die Zeile, statt die Kassierin von vorn beginnen zu lassen.
     */
    public function testAConflictingRowRerendersThePreviewWithTheChoicesAndMarksTheRow(): void
    {
        $this->preview();
        $rows = $_SESSION['finance_import']['rows'];
        $year = (new FinanceGroupBudgetRule(new BudgetService()))
            ->fiscalYearOf($rows[1]['payment_date'], (string) $rows[1]['invoice_date']);
        foreach (['Budget A ' . self::TEST_GROUP, 'Budget B ' . self::TEST_GROUP] as $name) {
            BudgetCategory::create([
                'fiscal_year_start' => $year,
                'finance_group_id' => FinanceGroup::firstOrCreate(['name' => $name])->id,
                'type' => 'expense',
            ]);
        }
        $this->renderCalls = [];

        $response = $this->confirm(
            [0, 1],
            [0 => [self::TEST_GROUP], 1 => ['Budget A ' . self::TEST_GROUP, 'Budget B ' . self::TEST_GROUP]],
            (int) $this->defaultAccount->id
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, $this->imported()->count());
        $this->assertArrayHasKey('finance_import', $_SESSION);
        [$template, $data] = $this->renderCalls[0];
        $this->assertSame('finances/import.twig', $template);
        $this->assertSame([0, 1], $data['selected_indexes']);
        $this->assertSame([self::TEST_GROUP], $data['posted_groups'][0]);
        $this->assertSame([1], array_keys($data['row_messages']));
        $this->assertStringContainsString('beide im Budget', $data['row_messages'][1]);
        $this->assertSame((int) $this->defaultAccount->id, $data['suggested_account_id']);
    }

    public function testConfirmImportsARowSelectedTwiceOnlyOnce(): void
    {
        $this->preview();

        $response = $this->confirm([0, 0, 1]);

        $this->assertRedirect($response, '/finances');
        $this->assertStringContainsString('2 Buchungen importiert', (string) $_SESSION['success']);
        $this->assertArrayNotHasKey('error', $_SESSION);
        $this->assertSame(2, $this->imported()->count());
    }

    public function testAlreadyImportedRowsAreFlaggedAndNeverInsertedTwice(): void
    {
        $this->preview();
        $this->confirm([0, 1, 2, 3]);
        $this->assertSame(4, $this->imported()->count());

        $this->preview();
        $rows = $this->renderCalls[1][1]['rows'];
        foreach ($rows as $row) {
            $this->assertTrue($row['duplicate'], 'Bereits importierte Zeile muss als Dublette markiert sein.');
        }

        $this->confirm([0, 1, 2, 3]);

        $this->assertSame(4, $this->imported()->count());
        $this->assertStringContainsString('0 Buchungen importiert', (string) $_SESSION['success']);
        $this->assertStringContainsString('4 übersprungen', (string) $_SESSION['success']);
    }

    public function testConfirmWithoutSessionPayloadImportsNothing(): void
    {
        $response = $this->confirm([0, 1]);

        $this->assertRedirect($response, '/finances');
        $this->assertSame(0, $this->imported()->count());
        $this->assertNotEmpty($_SESSION['error']);
    }

    public function testConfirmIgnoresAnExpiredSessionPayload(): void
    {
        $this->preview();
        $_SESSION['finance_import']['created_at'] = time() - 7200;

        $response = $this->confirm([0]);

        $this->assertRedirect($response, '/finances');
        $this->assertSame(0, $this->imported()->count());
        $this->assertArrayNotHasKey('finance_import', $_SESSION);
    }

    public function testConfirmRefusesRowsThatCouldNotBeParsed(): void
    {
        $csv = "Buchungsdatum;Valutadatum;Betrag;Währung;Auftraggebername;Auftraggeber IBAN/Kto.Nr.;"
            . "Auftraggeber BIC/BLZ;Empfängername;Empfänger IBAN/Kto.Nr.;Empfänger BIC/BLZ;Text;Verwendungszweck\n"
            . "31.02.2026;31.02.2026;-10,00;EUR;Chorkuma;AT91;BTV;Kaputt;AT42;HYP;Text;Ungueltiges Datum\n";

        $this->preview('auszug.csv', $csv);
        $this->confirm([0]);

        $this->assertSame(0, $this->imported()->count());
        $this->assertStringContainsString('0 Buchungen importiert', (string) $_SESSION['success']);
    }

    /**
     * § 131 BAO: In einem abgeschlossenen Zeitraum darf keine Buchung mehr
     * entstehen - auch nicht über den Kontoauszug-Import.
     */
    public function testConfirmRefusesBookingsInAClosedPeriod(): void
    {
        (new FinanceJournalService())->setClosedUntil('2026-12-31');

        $this->preview();
        $this->confirm([0, 1, 2, 3]);

        $this->assertSame(0, $this->imported()->count());
        $this->assertStringContainsString('0 Buchungen importiert', (string) $_SESSION['success']);
    }

    /**
     * Wird der Buchungsabschluss zwischen der Prüfung in der Vorschau und dem
     * Schreiben verschoben, weist der Dienst den Auszug ab - und die Vorschau
     * kommt mit allen Eingaben zurück und markiert die Zeile. Ohne den eigenen
     * Zweig im Controller landete die Abweisung im allgemeinen Fehlerweg, der
     * den Auszug aus der Sitzung wirft und die Arbeit der Kassierin mitnimmt.
     *
     * Das Rennen wird über einen eigenen Buchungsdienst nachgestellt: Sein
     * Journal meldet den Zahltag der dritten Zeile als gesperrt, das Journal des
     * Controllers - und damit flagKnownRows() - kennt keinen Stichtag.
     */
    public function testAPeriodClosedWhileWritingKeepsTheStatementAndMarksTheRow(): void
    {
        $this->preview();
        $this->renderCalls = [];
        $lockingJournal = new class extends FinanceJournalService {
            public function isLocked(?string $paymentDate): bool
            {
                return $paymentDate === '2026-07-27';
            }

            public function closedUntil(): ?Carbon
            {
                return Carbon::parse('2026-07-31');
            }
        };
        $this->controller = $this->financeController([
            'view' => $this->view,
            'bookings' => new FinanceBookingService($lockingJournal),
        ]);

        $response = $this->confirm([0, 1, 2, 3]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, $this->imported()->count());
        $this->assertArrayHasKey('finance_import', $_SESSION);
        [$template, $data] = $this->renderCalls[0];
        $this->assertSame('finances/import.twig', $template);
        $this->assertSame([2], array_keys($data['row_messages']));
        $this->assertStringContainsString('27.07.2026', $data['row_messages'][2]);
        $this->assertStringContainsString('31.07.2026', $data['row_messages'][2]);
        $this->assertSame([0, 1, 2, 3], $data['selected_indexes']);
    }

    public function testPreviewMarksBookingsInAClosedPeriodAsNotImportable(): void
    {
        (new FinanceJournalService())->setClosedUntil('2026-12-31');

        $this->preview();

        $rows = $this->renderCalls[0][1]['rows'];
        foreach ($rows as $row) {
            $this->assertTrue($row['period_locked'], 'Zeile im abgeschlossenen Zeitraum muss gesperrt sein.');
            $this->assertFalse($row['importable']);
        }
        $this->assertSame(0, $this->renderCalls[0][1]['importable_count']);
        $this->assertSame(4, $this->renderCalls[0][1]['locked_count']);
    }

    /**
     * Die Prüfspur darf keine Lücke haben: Auch importierte Buchungen brauchen
     * einen Journaleintrag, sonst ist nicht nachvollziehbar, woher sie stammen.
     */
    public function testConfirmWritesAJournalEntryForEveryImportedBooking(): void
    {
        $this->preview();
        $this->confirm([0, 1]);

        $importedIds = $this->imported()->pluck('id')->map(static fn($id): int => (int) $id)->all();
        $this->assertCount(2, $importedIds);

        foreach ($importedIds as $financeId) {
            $revision = FinanceRevision::where('finance_id', $financeId)->first();
            $this->assertNotNull($revision, 'Jede importierte Buchung braucht einen Journaleintrag.');
            $this->assertSame(FinanceRevision::ACTION_CREATE, $revision->action);
        }
    }

    /**
     * Zahlungen vor dem Stichtag stecken bereits im Anfangsbestand des Kontos;
     * würden sie importiert, fehlten sie in der Bewegungssumme und der
     * Kassastand ginge nicht mehr auf.
     */
    public function testConfirmSkipsBookingsBeforeTheAccountOpeningDate(): void
    {
        $account = FinanceAccount::create([
            'name' => 'Import-Stichtagskonto ' . bin2hex(random_bytes(4)),
            'type' => FinanceAccount::TYPE_BANK,
            'opening_balance' => '0.00',
            'opening_date' => '2026-08-01',
            'is_active' => 1,
            'sort_order' => 99,
        ]);

        $this->preview();
        $this->confirm([0, 1, 2, 3], [], (int) $account->id);

        // Nur die Buchung vom 04.08.2026 liegt am oder nach dem Stichtag.
        $this->assertSame(1, $this->imported()->count());
        $this->assertStringContainsString('1 Buchungen importiert', (string) $_SESSION['success']);
        $this->assertStringContainsString('3 übersprungen', (string) $_SESSION['success']);
    }

    public function testCancelDiscardsThePendingImport(): void
    {
        $this->preview();
        $this->assertArrayHasKey('finance_import', $_SESSION);

        $response = $this->controller->importCancel(
            $this->makeRequest('POST', '/finances/import/cancel'),
            $this->makeResponse()
        );

        $this->assertRedirect($response, '/finances');
        $this->assertArrayNotHasKey('finance_import', $_SESSION);
        $this->assertSame(0, $this->imported()->count());
    }
}
