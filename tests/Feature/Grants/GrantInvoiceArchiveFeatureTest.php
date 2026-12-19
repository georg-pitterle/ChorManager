<?php

declare(strict_types=1);

namespace Tests\Feature\Grants;

use App\Controllers\AttachmentController;
use App\Controllers\GrantController;
use App\Controllers\GrantProjectController;
use App\Middleware\RoleMiddleware;
use App\Models\Attachment;
use App\Models\Finance;
use App\Models\FinanceGroup;
use App\Models\GrantItem;
use App\Models\GrantProject;
use App\Persistence\GrantPersistence;
use App\Policies\GrantPolicy;
use App\Policies\NewsletterPolicy;
use App\Policies\SponsoringPolicy;
use App\Policies\TaskPolicy;
use App\Queries\GrantQuery;
use App\Services\AttachmentAccessRegistry;
use App\Services\AttachmentDelivery;
use App\Services\AttachmentResponseFactory;
use App\Services\AttachmentStore;
use App\Services\Files\FileResponseFactory;
use App\Services\Files\FileStorageRegistry;
use App\Services\Files\LocalFileStorage;
use App\Services\Grants\GrantAttachmentFiles;
use App\Services\Grants\GrantInvoiceArchiveService;
use App\Services\Grants\GrantItemResolver;
use App\Services\Grants\GrantOverviewRow;
use App\Services\Grants\GrantOverviewService;
use App\Services\Grants\GrantSettlementRow;
use App\Services\Grants\GrantSettlementService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Feature\FinanceAccountFixture;
use Tests\Feature\TestHttpHelpers;
use Tests\Feature\TwigViewStubs;
use Tests\Unit\Bootstrap;

/**
 * Rechnungen der Förderübersicht: einzeln öffnen (nur Ausgaben, nicht storniert) und als ZIP
 * mit Ordnern je Posten und einer Aufstellung.csv herunterladen.
 */
final class GrantInvoiceArchiveFeatureTest extends TestCase
{
    use FinanceAccountFixture;
    use TestHttpHelpers;
    use TwigViewStubs;
    use PortalPackageFixture;

    private const YEAR = 2093;
    private const BOM = "\xEF\xBB\xBF";
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    private const CSV_HEADER_SHARE = 'Posten;"Laufende Nummer";Rechnungsdatum;Beschreibung;Betrag;Anteil;angerechnet;Dateien';
    private const CSV_HEADER_PROJECT = 'Posten;"Laufende Nummer";Rechnungsdatum;Beschreibung;Betrag;Dateien';

    private static int $number = 993000;
    private string $suffix;
    private TestHandler $logs;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        $_SESSION = ['user_id' => 1, 'can_manage_grants' => true];
        $this->suffix = ' ' . bin2hex(random_bytes(3));
        $this->logs = new TestHandler();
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

    public function testZipHasNumberedFoldersNumberedFilesAndCsvWithShare(): void
    {
        $music = $this->item('Chorleiterhonorar');
        $bus = $this->item('Bus/Reise ..');
        $first = $this->finance('100.00', self::YEAR . '-02-01', 'Honorar Februar');
        $this->attachment($first, 'Rechnung.pdf', 'eins');
        $this->attachment($first, 'rechnung.pdf', 'zwei');
        $withoutReceipt = $this->finance('33.33', self::YEAR . '-03-01', 'Honorar März; bar');
        $ticket = $this->finance('7200.01', self::YEAR . '-04-01', 'Busfahrt');
        $this->attachment($ticket, 'Ticket.png', 'png');

        $files = $this->zipFiles($this->archive()->build([
            new GrantOverviewRow($music, '133.33', 50, '66.67', [$first, $withoutReceipt]),
            new GrantOverviewRow($bus, '7200.01', 100, '7200.01', [$ticket]),
        ], true));

        $musicFolder = '01 ' . $music->name . '/';
        $busFolder = '02 Bus_Reise _' . $this->suffix . '/';
        $this->assertSame('eins', $files[$musicFolder . $first->running_number . '_Rechnung.pdf']);
        $this->assertSame('zwei', $files[$musicFolder . $first->running_number . '_rechnung_2.pdf']);
        $this->assertSame('png', $files[$busFolder . $ticket->running_number . '_Ticket.png']);

        $csv = $files['Aufstellung.csv'];
        $this->assertStringStartsWith(self::BOM . self::CSV_HEADER_SHARE . "\n", $csv);
        $this->assertStringContainsString(
            '"' . $music->name . '";' . $first->running_number . ';01.02.' . self::YEAR . ';"Honorar Februar";100,00;50;50,00;"'
                . $musicFolder . $first->running_number . '_Rechnung.pdf, '
                . $musicFolder . $first->running_number . '_rechnung_2.pdf"' . "\n",
            $csv
        );
        $this->assertStringContainsString(
            ';' . $withoutReceipt->running_number . ';01.03.' . self::YEAR . ';"Honorar März; bar";33,33;50;16,67;' . "\n",
            $csv
        );
        $this->assertStringContainsString(';7200,01;100;7200,01;"' . $busFolder, $csv);
    }

    public function testCreditedCentsAreDistributedSoTheyAddUpToTheRow(): void
    {
        $item = $this->item('Kleinkram');
        $cent = [
            $this->finance('0.01', self::YEAR . '-02-01', 'Eins'),
            $this->finance('0.01', self::YEAR . '-02-01', 'Zwei'),
            $this->finance('0.01', self::YEAR . '-02-01', 'Drei'),
        ];
        $mixedItem = $this->item('Gemischt');
        $mixed = [
            $this->finance('10.01', self::YEAR . '-02-02', 'A'),
            $this->finance('20.03', self::YEAR . '-02-02', 'B'),
            $this->finance('-5.05', self::YEAR . '-02-02', 'C'),
        ];

        $rows = $this->csvRows($this->zipFiles($this->archive()->build([
            // 3 x 0,01 zu 50 %: Zeile 0,015 -> 0,02; je Buchung 0,005
            new GrantOverviewRow($item, '0.03', 50, '0.02', $cent),
            // 24,99 zu 33 %: Zeile 8,2467 -> 8,25
            new GrantOverviewRow($mixedItem, '24.99', 33, '8.25', $mixed),
        ], true))['Aufstellung.csv']);

        $this->assertSame(
            ['Eins' => '0,01', 'Zwei' => '0,01', 'Drei' => '0,00', 'A' => '3,30', 'B' => '6,61', 'C' => '-1,66'],
            array_column($rows, 6, 3)
        );
    }

    public function testFailedBuildLeavesNoTempFiles(): void
    {
        $good = $this->finance('1.00', self::YEAR . '-02-01', 'Mit Datei');
        $this->attachment($good, 'Datei.pdf', 'inhalt');
        $broken = $this->finance('1.00', self::YEAR . '-02-01', 'Defekter Betrag');
        $broken->setRawAttributes(array_merge($broken->getAttributes(), ['amount' => 'kaputt']));
        $before = $this->tempFiles();

        try {
            // Die erste Zeile hat schon eine Temp-Kopie angelegt, wenn die zweite scheitert.
            $this->archive()->build([
                new GrantOverviewRow($this->item('Gut'), '1.00', 100, '1.00', [$good]),
                new GrantOverviewRow($this->item('Kaputt'), '1.00', 100, '1.00', [$broken]),
            ], true);
            $this->fail('Der Aufbau hätte scheitern müssen.');
        } catch (\Throwable $exception) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $exception);
        }

        $this->assertSame([], array_values(array_diff($this->tempFiles(), $before)));
    }

    public function testProjectCsvHasNoShareColumns(): void
    {
        $item = $this->item('Technik');
        $finance = $this->finance('12.50', self::YEAR . '-05-05', 'Kabel');

        $files = $this->zipFiles($this->archive()->build([
            new GrantSettlementRow($this->item('Nur Plan'), '100.00', '0.00', 0, []),
            new GrantSettlementRow($item, '20.00', '12.50', 1, [$finance]),
        ], false));

        $this->assertSame(
            self::BOM . self::CSV_HEADER_PROJECT . "\n"
                . '"' . $item->name . '";' . $finance->running_number . ';05.05.' . self::YEAR . ";Kabel;12,50;\n",
            $files['Aufstellung.csv']
        );
    }

    public function testCsvTextCellsCannotStartAFormula(): void
    {
        $item = GrantItem::create(['name' => '+Posten' . $this->suffix, 'sort_order' => 900, 'is_active' => true]);
        $finance = $this->finance('-5.00', self::YEAR . '-05-05', '=HYPERLINK("x")');

        $csv = $this->zipFiles($this->archive()->build([
            new GrantSettlementRow($item, '0.00', '-5.00', 1, [$finance]),
        ], false))['Aufstellung.csv'];

        $this->assertStringContainsString("\n\"'+Posten" . $this->suffix . '";', $csv);
        $this->assertStringContainsString(';"\'=HYPERLINK(""x"")";-5,00;', $csv);

        $spaced = $this->finance('1.00', self::YEAR . '-05-05', '  =1+1');
        $windows = GrantItem::create(['name' => 'Saal: A*B?' . $this->suffix . '.', 'sort_order' => 900, 'is_active' => true]);
        $this->attachment($spaced, 'Rechnung<1>.pdf ', 'x');
        $files = $this->zipFiles($this->archive()->build([
            new GrantSettlementRow($windows, '0.00', '1.00', 1, [$spaced]),
        ], false));
        $this->assertStringContainsString(";\"'  =1+1\";", $files['Aufstellung.csv']);
        $this->assertArrayHasKey(
            '01 Saal_ A_B_' . $this->suffix . '_/' . $spaced->running_number . '_Rechnung_1_.pdf',
            $files
        );
    }

    public function testMissingFileIsSkippedMarkedInCsvAndLogged(): void
    {
        $item = $this->item('Miete');
        $finance = $this->finance('50.00', self::YEAR . '-01-10', 'Saalmiete');
        $missing = $this->attachment($finance, 'Weg.pdf', 'x');
        Attachment::query()->whereKey($missing->id)->update([
            'storage_driver' => Attachment::DRIVER_LOCAL,
            'storage_path' => 'ab/cd/abcdef0123456789abcdef0123456789',
            'file_content' => null,
        ]);

        $files = $this->zipFiles($this->archive()->build([
            new GrantOverviewRow($item, '50.00', 100, '50.00', [$finance]),
        ], true));

        $this->assertSame(['Aufstellung.csv'], array_keys($files));
        $this->assertStringContainsString('_Weg.pdf (Datei fehlt)', $files['Aufstellung.csv']);
        $records = array_values(array_filter(
            $this->logs->getRecords(),
            static fn ($record): bool => ($record->context['event'] ?? null) === 'grant.archive.attachment_missing'
        ));
        $this->assertCount(1, $records);
        $this->assertSame((int) $missing->id, $records[0]->context['attachment_id']);
    }

    public function testEmptySelectionGivesOnlyTheCsvHeader(): void
    {
        $files = $this->zipFiles($this->archive()->build([], true));

        $this->assertSame([self::BOM . self::CSV_HEADER_SHARE . "\n"], array_values($files));
    }

    public function testOverviewArchiveStreamsZipOfTheViewAndRemovesTheTempFile(): void
    {
        $item = $this->item('Noten');
        $group = $this->group($item);
        $finance = $this->finance('40.00', self::YEAR . '-02-02', 'Notenkauf', [$group]);
        $this->attachment($finance, 'Noten.pdf', 'pdf');
        $outside = $this->finance('99.00', self::YEAR . '-08-01', 'Außerhalb', [$group]);
        $this->attachment($outside, 'Später.pdf', 'später');
        $before = $this->tempZips();

        $response = $this->overviewController()->archive(
            $this->makeRequest('GET', '/grants/archive', [], [
                'from' => self::YEAR . '-01-01',
                'to' => self::YEAR . '-06-30',
                'share' => [$item->id => '50'],
            ]),
            $this->makeResponse()
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/zip', $response->getHeaderLine('Content-Type'));
        $this->assertStringContainsString(
            'attachment; filename="Foerderuebersicht_' . self::YEAR . '-01-01_' . self::YEAR . '-06-30.zip"', // naming:ascii
            $response->getHeaderLine('Content-Disposition')
        );
        $this->assertSame([], array_values(array_diff($this->tempZips(), $before)), 'Temp-Datei bleibt liegen');

        $files = $this->zipFromBody((string) $response->getBody());
        $this->assertSame('pdf', $files['01 ' . $item->name . '/' . $finance->running_number . '_Noten.pdf']);
        $this->assertNotContains('später', $files);
        $this->assertStringContainsString(';40,00;50;20,00;', $files['Aufstellung.csv']);
    }

    public function testProjectArchiveContainsTheSettlementBookings(): void
    {
        $item = $this->item('Saal');
        $projectGroup = FinanceGroup::create(['name' => 'Projektgruppe' . $this->suffix]);
        $project = GrantProject::create(['name' => 'Sommer/Konzert', 'finance_group_id' => $projectGroup->id]);
        $finance = $this->finance('80.00', self::YEAR . '-06-01', 'Saalmiete', [$projectGroup]);
        $finance->grant_item_id = $item->id;
        $finance->save();
        $this->attachment($finance, 'Miete.pdf', 'miete');

        $response = $this->projectController()->archive(
            $this->makeRequest('GET', '/grants/projects/' . $project->id . '/archive'),
            $this->makeResponse(),
            ['id' => (string) $project->id]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString(
            'filename="Abrechnung_Sommer_Konzert.zip"',
            $response->getHeaderLine('Content-Disposition')
        );
        $files = $this->zipFromBody((string) $response->getBody());
        $this->assertSame('miete', $files['01 ' . $item->name . '/' . $finance->running_number . '_Miete.pdf']);
        $this->assertStringStartsWith(self::BOM . self::CSV_HEADER_PROJECT, $files['Aufstellung.csv']);

        $missing = $this->projectController()->archive(
            $this->makeRequest('GET', '/grants/projects/999999999/archive'),
            $this->makeResponse(),
            ['id' => '999999999']
        );
        $this->assertSame('/grants/projects', $missing->getHeaderLine('Location'));
    }

    public function testInvoiceIsServedOnlyForUnreversedExpenses(): void
    {
        $expense = $this->finance('10.00', self::YEAR . '-01-05', 'Ausgabe', [$this->group($this->item('Beleg'))]);
        $receipt = $this->attachment($expense, 'Beleg.pdf', 'beleg');
        $income = $this->finance('10.00', self::YEAR . '-01-05', 'Einnahme', [], Finance::TYPE_INCOME);
        $incomeReceipt = $this->attachment($income, 'Einnahme.pdf', 'einnahme');
        $reversed = $this->finance('10.00', self::YEAR . '-01-05', 'Storniert');
        $reversedReceipt = $this->attachment($reversed, 'Storniert.pdf', 'storniert');
        $reversal = $this->finance('-10.00', self::YEAR . '-01-06', 'Storno', [], Finance::TYPE_EXPENSE, (int) $reversed->id);
        $reversalReceipt = $this->attachment($reversal, 'Storno.pdf', 'storno');
        $projectFile = Attachment::create([
            'entity_type' => GrantProject::ENTITY_TYPE,
            'entity_id' => 1,
            'filename' => 'seed_' . self::$number++,
            'original_name' => 'Angebot.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 3,
            'file_content' => 'abc',
        ]);

        $download = $this->invoice('invoiceDownload', (int) $receipt->id);
        $this->assertSame(200, $download->getStatusCode());
        $this->assertSame('beleg', (string) $download->getBody());
        $this->assertStringStartsWith('attachment;', $download->getHeaderLine('Content-Disposition'));

        $inline = $this->invoice('invoice', (int) $receipt->id);
        $this->assertSame(200, $inline->getStatusCode());
        $this->assertStringStartsWith('inline;', $inline->getHeaderLine('Content-Disposition'));

        foreach ([$incomeReceipt, $reversedReceipt, $reversalReceipt, $projectFile] as $refused) {
            $this->assertSame(404, $this->invoice('invoiceDownload', (int) $refused->id)->getStatusCode());
            $this->assertSame(404, $this->invoice('invoice', (int) $refused->id)->getStatusCode());
        }
        $this->assertSame(404, $this->invoice('invoice', 999999999)->getStatusCode());
        $denied = array_filter(
            $this->logs->getRecords(),
            static fn ($record): bool => ($record->context['event'] ?? null) === 'grant.invoice.access.denied'
        );
        $this->assertCount(9, $denied);

        $general = new AttachmentController(
            new AttachmentAccessRegistry(
                new SponsoringPolicy($_SESSION),
                new TaskPolicy($_SESSION),
                ['finance' => true, 'grants' => true],
                new NewsletterPolicy($_SESSION),
                $_SESSION
            ),
            $this->delivery(),
            new NullLogger()
        );
        $this->assertSame(404, $general->download(
            $this->makeRequest('GET', '/attachments/' . $receipt->id . '/download'),
            $this->makeResponse(),
            ['id' => (string) $receipt->id]
        )->getStatusCode());
    }

    public function testInvoiceOnlyForBookingsThatCanStandInAnItemRow(): void
    {
        $own = $this->finance('1.00', self::YEAR . '-01-05', 'Eigener Posten');
        $own->grant_item_id = $this->item('Eigen')->id;
        $own->save();
        $viaGroup = $this->finance('1.00', self::YEAR . '-01-05', 'Über Gruppe', [$this->group($this->item('Gruppe'))]);
        $projectGroup = FinanceGroup::create(['name' => 'Projekt ohne Posten' . $this->suffix]);
        GrantProject::create(['name' => 'P' . $this->suffix, 'finance_group_id' => $projectGroup->id]);
        $inProject = $this->finance('1.00', self::YEAR . '-01-05', 'Im Projekt ohne Posten', [$projectGroup]);
        $projectWithItem = $this->finance('1.00', self::YEAR . '-01-05', 'Im Projekt mit Posten', [$projectGroup]);
        $projectWithItem->grant_item_id = $this->item('Projektposten')->id;
        $projectWithItem->save();
        $none = $this->finance('1.00', self::YEAR . '-01-05', 'Ohne Posten');
        $ambiguous = $this->finance('1.00', self::YEAR . '-01-05', 'Zwei Posten', [
            $this->group($this->item('A')),
            $this->group($this->item('B')),
        ]);

        foreach ([$own, $viaGroup, $projectWithItem] as $served) {
            $receipt = $this->attachment($served, 'Ja.pdf', 'ja');
            $this->assertSame(200, $this->invoice('invoiceDownload', (int) $receipt->id)->getStatusCode(), $served->description);
            $this->assertSame(200, $this->invoice('invoice', (int) $receipt->id)->getStatusCode(), $served->description);
        }
        foreach ([$none, $ambiguous, $inProject] as $refused) {
            $receipt = $this->attachment($refused, 'Nein.pdf', 'nein');
            $this->assertSame(404, $this->invoice('invoiceDownload', (int) $receipt->id)->getStatusCode(), $refused->description);
            $this->assertSame(404, $this->invoice('invoice', (int) $receipt->id)->getStatusCode(), $refused->description);
        }
    }

    public function testAttachmentDeletedBetweenCheckAndDeliveryIsLoggedAsDenied(): void
    {
        $gone = new Attachment();
        $gone->setRawAttributes(['id' => 999999999, 'entity_type' => 'task', 'mime_type' => 'application/pdf']);

        $download = $this->delivery()->download($this->makeResponse(), $gone);
        $preview = $this->delivery()->preview($this->makeRequest('GET', '/'), $this->makeResponse(), $gone);

        $this->assertSame([404, 404], [$download->getStatusCode(), $preview->getStatusCode()]);
        $denied = array_values(array_filter(
            $this->logs->getRecords(),
            static fn ($record): bool => ($record->context['event'] ?? null) === 'attachment.access.denied'
        ));
        $this->assertCount(2, $denied);
        $this->assertSame(
            ['event' => 'attachment.access.denied', 'attachment_id' => 999999999, 'entity_type' => 'task'],
            $denied[0]->context
        );
    }

    public function testNonPreviewableInvoiceOpensAsDownload(): void
    {
        $expense = $this->finance('10.00', self::YEAR . '-01-05', 'Word', [$this->group($this->item('Word'))]);
        $doc = $this->attachment(
            $expense,
            'Rechnung.docx',
            'docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
        );

        $response = $this->invoice('invoice', (int) $doc->id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('attachment;', $response->getHeaderLine('Content-Disposition'));
    }

    public function testInvoiceAndArchiveRoutesSitInsideTheGrantGroupWhichRejectsWithoutTheRight(): void
    {
        $routes = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Routes.php');
        $start = (int) strpos($routes, "'/grants',");
        $end = (int) strpos($routes, 'requiresGrantManagement', $start);
        $block = substr($routes, $start, $end - $start);
        foreach (
            [
                "get('/archive'", "get('/invoices/{attachment_id:[0-9]+}'",
                "'/invoices/{attachment_id:[0-9]+}/download'", "get('/projects/{id:[0-9]+}/archive'",
                "get('/portal-package'", "'/projects/{id:[0-9]+}/portal-package'",
            ] as $route
        ) {
            $this->assertStringContainsString($route, $block);
        }

        $_SESSION = ['user_id' => 7, 'can_manage_finances' => true, 'can_read_finances' => true];
        $status = (new RoleMiddleware(gates: ['requiresGrantManagement']))->process(
            (new ServerRequestFactory())->createServerRequest('GET', '/grants/invoices/1'),
            new class implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(200);
                }
            }
        )->getStatusCode();
        $this->assertSame(403, $status);
    }

    public function testOverviewLinksInvoicesMarksMissingReceiptsAndOffersTheArchive(): void
    {
        $item = $this->item('Druck');
        $group = $this->group($item);
        $withReceipt = $this->finance('15.00', self::YEAR . '-02-03', 'Plakate', [$group]);
        $receipt = $this->attachment($withReceipt, 'Plakat.pdf', 'p');
        $this->finance('5.00', self::YEAR . '-02-04', 'Flyer', [$group]);

        $html = (string) $this->overviewController(true)->index(
            $this->makeRequest('GET', '/grants', [], [
                'from' => self::YEAR . '-01-01',
                'to' => self::YEAR . '-06-30',
                'share' => [$item->id => '50'],
            ]),
            $this->makeResponse()
        )->getBody();

        $this->assertStringContainsString('href="/grants/invoices/' . $receipt->id . '"', $html);
        $this->assertStringContainsString('Plakat.pdf', $html);
        $this->assertStringContainsString('ohne Beleg', $html);
        $this->assertStringContainsString(
            'href="/grants/archive?from=' . self::YEAR . '-01-01&amp;to=' . self::YEAR . '-06-30&amp;share%5B'
                . $item->id . '%5D=50"',
            $html
        );
        $this->assertStringContainsString('Alle Rechnungen herunterladen', $html);
    }

    public function testProjectPageLinksInvoicesAndOffersTheArchive(): void
    {
        $item = $this->item('Licht');
        $projectGroup = FinanceGroup::create(['name' => 'Lichtprojekt' . $this->suffix]);
        $project = GrantProject::create(['name' => 'Licht', 'finance_group_id' => $projectGroup->id]);
        $finance = $this->finance('8.00', self::YEAR . '-06-01', 'Scheinwerfer', [$projectGroup]);
        $finance->grant_item_id = $item->id;
        $finance->save();
        $receipt = $this->attachment($finance, 'Licht.pdf', 'l');
        $bare = $this->finance('2.00', self::YEAR . '-06-02', 'Kabelbinder', [$projectGroup]);
        $bare->grant_item_id = $item->id;
        $bare->save();

        $rendered = [];
        $view = $this->createStub(Twig::class);
        $view->method('render')->willReturnCallback(
            function (ResponseInterface $response, string $template, array $data = []) use (&$rendered): ResponseInterface {
                $rendered = $data;

                return $response;
            }
        );
        $this->projectController($view)->detail(
            $this->makeRequest('GET', '/grants/projects/' . $project->id),
            $this->makeResponse(),
            ['id' => (string) $project->id]
        );
        $html = $this->createAppTwig('/grants/projects/' . $project->id)
            ->getEnvironment()
            ->render('grants/project.twig', $rendered);

        $this->assertStringContainsString('href="/grants/invoices/' . $receipt->id . '"', $html);
        $this->assertStringContainsString('Kabelbinder', $html);
        $this->assertStringContainsString('ohne Beleg', $html);
        $this->assertStringContainsString('href="/grants/projects/' . $project->id . '/archive"', $html);
    }

    public function testOverviewPortalPackageIsAZipWithTheInvoicePdf(): void
    {
        $item = $this->item('Noten');
        $group = $this->group($item);
        $finance = $this->finance('40.00', self::YEAR . '-02-02', 'Notenkauf', [$group]);
        $this->attachment($finance, 'Noten.pdf', (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/pdf/plain.pdf'));
        $income = $this->finance('500.00', self::YEAR . '-02-03', 'Spende', [$group], Finance::TYPE_INCOME);
        $this->attachment($income, 'Spende.xlsx', 'spende', self::XLSX);
        $before = $this->portalWorkFiles();

        $response = $this->overviewController()->portalPackage(
            $this->makeRequest('GET', '/grants/portal-package', [], [
                'from' => self::YEAR . '-01-01',
                'to' => self::YEAR . '-06-30',
                'share' => [$item->id => '50'],
            ]),
            $this->makeResponse()
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/zip', $response->getHeaderLine('Content-Type'));
        $this->assertStringContainsString(
            "filename*=UTF-8''" . rawurlencode('Förderportal 01.01.' . self::YEAR . '–30.06.' . self::YEAR . '.zip'),
            $response->getHeaderLine('Content-Disposition')
        );
        $this->assertSame($before, $this->portalWorkFiles(), 'Temp-Dateien bleiben liegen');
        $files = $this->zipFromBody((string) $response->getBody());
        $this->assertSame(['Rechnungen.pdf'], array_keys($files), 'Einnahmen gehören nicht ins Paket.');
        $this->assertStringStartsWith('%PDF', $files['Rechnungen.pdf']);
    }

    public function testProjectPortalPackageUsesTheSettlementRows(): void
    {
        $item = $this->item('Saal');
        $projectGroup = FinanceGroup::create(['name' => 'Projektgruppe' . $this->suffix]);
        $project = GrantProject::create(['name' => 'Sommer/Konzert', 'finance_group_id' => $projectGroup->id]);
        $finance = $this->finance('80.00', self::YEAR . '-06-01', 'Saalmiete', [$projectGroup]);
        $finance->grant_item_id = $item->id;
        $finance->save();
        $this->attachment($finance, 'Miete.xlsx', 'miete', self::XLSX);

        $response = $this->projectController()->portalPackage(
            $this->makeRequest('GET', '/grants/projects/' . $project->id . '/portal-package'),
            $this->makeResponse(),
            ['id' => (string) $project->id]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString(
            "filename*=UTF-8''" . rawurlencode('Förderportal Sommer_Konzert.zip'),
            $response->getHeaderLine('Content-Disposition')
        );
        $files = $this->zipFromBody((string) $response->getBody());
        $this->assertSame(['Rechnungen.pdf', $finance->running_number . '_Miete.xlsx'], array_keys($files));

        $missing = $this->projectController()->portalPackage(
            $this->makeRequest('GET', '/grants/projects/999999999/portal-package'),
            $this->makeResponse(),
            ['id' => '999999999']
        );
        $this->assertSame('/grants/projects', $missing->getHeaderLine('Location'));
    }

    public function testOverviewOffersThePortalPackageWithItsPreCheck(): void
    {
        $item = $this->item('Druck');
        $group = $this->group($item);
        for ($day = 1; $day <= 6; $day++) {
            $finance = $this->finance('10.00', self::YEAR . '-02-0' . $day, 'Liste ' . $day, [$group]);
            $this->attachment($finance, 'Liste.xlsx', 'x', self::XLSX);
        }

        $html = (string) $this->overviewController(true)->index(
            $this->makeRequest('GET', '/grants', [], ['from' => self::YEAR . '-01-01', 'to' => self::YEAR . '-06-30']),
            $this->makeResponse()
        )->getBody();
        $html = (string) preg_replace('/\s+/', ' ', $html);

        $this->assertMatchesRegularExpression('#href="/grants/portal-package\?from=' . self::YEAR . '-01-01&amp;to=#', $html);
        $this->assertStringContainsString('7 Dateien', $html);
        $this->assertStringContainsString('höchstens 6', $html);
    }

    public function testProjectPageOffersThePortalPackage(): void
    {
        $item = $this->item('Licht');
        $projectGroup = FinanceGroup::create(['name' => 'Lichtprojekt' . $this->suffix]);
        $project = GrantProject::create(['name' => 'Licht', 'finance_group_id' => $projectGroup->id]);
        $finance = $this->finance('8.00', self::YEAR . '-06-01', 'Scheinwerfer', [$projectGroup]);
        $finance->grant_item_id = $item->id;
        $finance->save();
        $this->attachment($finance, 'Licht.pdf', 'l');

        $rendered = [];
        $view = $this->createStub(Twig::class);
        $view->method('render')->willReturnCallback(
            function (ResponseInterface $response, string $template, array $data = []) use (&$rendered): ResponseInterface {
                $rendered = $data;

                return $response;
            }
        );
        $this->projectController($view)->detail(
            $this->makeRequest('GET', '/grants/projects/' . $project->id),
            $this->makeResponse(),
            ['id' => (string) $project->id]
        );
        $html = $this->createAppTwig('/grants/projects/' . $project->id)
            ->getEnvironment()
            ->render('grants/project.twig', $rendered);

        $this->assertStringContainsString('href="/grants/projects/' . $project->id . '/portal-package"', $html);
        $this->assertStringContainsString('1 Datei', $html);
    }

    /** @return list<string> */
    private function portalWorkFiles(): array
    {
        return glob(sys_get_temp_dir() . '/grant-portal-*') ?: [];
    }

    private function invoice(string $method, int $attachmentId): ResponseInterface
    {
        return $this->overviewController()->{$method}(
            $this->makeRequest('GET', '/grants/invoices/' . $attachmentId),
            $this->makeResponse(),
            ['attachment_id' => (string) $attachmentId]
        );
    }

    private function archive(): GrantInvoiceArchiveService
    {
        return new GrantInvoiceArchiveService(
            new GrantAttachmentFiles(AttachmentStore::fromEnvironment(), new Logger('test', [$this->logs]))
        );
    }

    private function delivery(): AttachmentDelivery
    {
        return new AttachmentDelivery(new AttachmentResponseFactory(), new Logger('test', [$this->logs]));
    }

    private function files(): FileResponseFactory
    {
        return new FileResponseFactory(new FileStorageRegistry(new LocalFileStorage(sys_get_temp_dir())));
    }

    private function overviewController(bool $realView = false): GrantController
    {
        return new GrantController(
            $realView ? $this->createAppTwig('/grants') : $this->createStub(Twig::class),
            new GrantOverviewService(new GrantItemResolver()),
            new GrantQuery(),
            new GrantPolicy($_SESSION),
            $this->delivery(),
            $this->archive(),
            $this->files(),
            new GrantItemResolver(),
            $this->portalPackageService(new Logger('test', [$this->logs])),
            new Logger('test', [$this->logs])
        );
    }

    private function projectController(?Twig $view = null): GrantProjectController
    {
        $query = new GrantQuery();

        return new GrantProjectController(
            $view ?? $this->createStub(Twig::class),
            $query,
            new GrantPersistence($query),
            new GrantSettlementService(new GrantItemResolver()),
            $this->attachmentService(),
            new GrantPolicy($_SESSION),
            $this->archive(),
            $this->files(),
            $this->portalPackageService(),
            new NullLogger()
        );
    }

    /** @return list<string> */
    private function tempFiles(): array
    {
        return array_merge(glob(sys_get_temp_dir() . '/grant-zip*') ?: [], glob(sys_get_temp_dir() . '/grant-file*') ?: []);
    }

    /** @return list<list<string>> Datenzeilen der CSV ohne Kopfzeile */
    private function csvRows(string $csv): array
    {
        $lines = array_filter(explode("\n", substr($csv, 3)), static fn (string $line): bool => $line !== '');
        $rows = array_map(static fn (string $line): array => str_getcsv($line, ';', '"', ''), array_values($lines));
        array_shift($rows);

        return $rows;
    }

    /** @return list<string> */
    private function tempZips(): array
    {
        return glob(sys_get_temp_dir() . '/grant-zip*') ?: [];
    }

    /** @return array<string, string> Name im ZIP => Inhalt */
    private function zipFiles(string $path): array
    {
        $this->assertFileExists($path);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (!str_ends_with($name, '/')) {
                $files[$name] = (string) $zip->getFromIndex($i);
            }
        }
        $zip->close();
        unlink($path);

        return $files;
    }

    /** @return array<string, string> */
    private function zipFromBody(string $body): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'test-zip');
        file_put_contents($path, $body);

        return $this->zipFiles($path);
    }

    private function item(string $name): GrantItem
    {
        return GrantItem::create(['name' => $name . $this->suffix, 'sort_order' => 900, 'is_active' => true]);
    }

    private function group(GrantItem $item): FinanceGroup
    {
        $group = FinanceGroup::create(['name' => 'Gruppe ' . self::$number++ . $this->suffix]);
        $group->grant_item_id = $item->id;
        $group->save();

        return $group;
    }

    /** @param list<FinanceGroup> $groups */
    private function finance(
        string $amount,
        string $invoiceDate,
        string $description,
        array $groups = [],
        string $type = Finance::TYPE_EXPENSE,
        ?int $reversalOf = null
    ): Finance {
        $finance = Finance::create([
            'running_number' => self::$number++,
            'invoice_date' => $invoiceDate,
            'description' => $description,
            'type' => $type,
            'amount' => $amount,
            'payment_method' => Finance::PAYMENT_METHOD_CASH,
            'finance_account_id' => $this->fixtureAccountId(),
            'reversal_of_id' => $reversalOf,
        ]);
        foreach ($groups as $group) {
            $finance->groups()->attach($group->id);
        }

        return $finance->refresh();
    }

    private function attachment(Finance $finance, string $name, string $content, string $mime = ''): Attachment
    {
        if ($mime === '') {
            $mime = str_ends_with($name, '.png') ? 'image/png' : 'application/pdf';
        }

        return Attachment::create([
            'entity_type' => Finance::ENTITY_TYPE,
            'entity_id' => $finance->id,
            'filename' => 'seed_' . self::$number++,
            'original_name' => $name,
            'mime_type' => $mime,
            'file_size' => strlen($content),
            'file_content' => $content,
        ]);
    }
}
