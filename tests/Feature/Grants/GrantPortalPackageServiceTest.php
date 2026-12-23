<?php

declare(strict_types=1);

namespace Tests\Feature\Grants;

use App\Models\Attachment;
use App\Models\Finance;
use App\Models\GrantItem;
use App\Services\AttachmentStore;
use App\Services\Grants\GrantAttachmentFiles;
use App\Services\Grants\GrantOverviewRow;
use App\Services\Grants\Portal\GrantPortalPackageService;
use App\Services\Grants\Portal\PortalImageNormalizer;
use App\Services\Grants\Portal\PortalLimits;
use App\Services\Grants\Portal\PortalPackagePlanner;
use App\Services\Grants\Portal\PortalSummaryRenderer;
use App\Services\Pdf\TcLibPdfAssembler;
use Illuminate\Database\Capsule\Manager as Capsule;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Tests\Feature\FinanceAccountFixture;
use Tests\Unit\Bootstrap;

/**
 * Das Paket fürs Förderportal: Aufstellung und Belege als ein oder mehrere PDFs unter 10 MB,
 * Office-Belege als eigene Dateien, alles in einem ZIP.
 */
final class GrantPortalPackageServiceTest extends TestCase
{
    use PortalPackageFixture;
    use FinanceAccountFixture;

    private const PDF_FIXTURES = __DIR__ . '/../../Fixtures/pdf/';
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private static int $number = 994000;
    private TestHandler $logs;
    private RecordingAssemblerFactory $assemblers;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        $this->logs = new TestHandler();
        $this->assemblers = new RecordingAssemblerFactory();
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        parent::tearDown();
    }

    public function testSinglePdfHoldsSummaryAndAllInvoicesInRowOrder(): void
    {
        $first = $this->finance('Honorar Februar');
        $this->attachment($first, 'Rechnung.pdf', $this->pdf('plain.pdf'));
        $second = $this->finance('Notenkauf');
        $this->attachment($second, 'Noten.pdf', $this->pdf('objstream.pdf'));
        $this->attachment($second, 'Kassenbon.png', $this->png());

        $files = $this->zipFiles($this->service()->build([$this->row('Chorleitung', [$first, $second])], true, 'Förderübersicht'));

        self::assertSame(['Rechnungen.pdf'], array_keys($files));
        self::assertSame(1 + 2 + 2 + 1, $this->pageCountOf($files['Rechnungen.pdf']));
        $this->assertLogged('grant.portal_package.built');
    }

    public function testPageRefsMatchActualPositions(): void
    {
        $finances = [];
        foreach (['plain.pdf', 'rotated.pdf', 'objstream.pdf'] as $index => $fixture) {
            $finances[$index] = $this->finance('Rechnung ' . $index);
            $this->attachment($finances[$index], $fixture, $this->pdf($fixture));
        }

        $this->zipFiles($this->service()->build([$this->row('Chorleitung', $finances)], true, 'Förderübersicht'));

        $written = $this->writtenAssemblers();
        self::assertCount(1, $written);
        $appended = $written[0]->appended;
        self::assertCount(3, $appended);
        foreach ($appended as $part) {
            $label = $part['pages'] === 1
                ? 'S. ' . $part['firstPage']
                : 'S. ' . $part['firstPage'] . '–' . ($part['firstPage'] + $part['pages'] - 1);
            self::assertContains($label, $written[0]->texts, 'Fundstelle fehlt: ' . $label);
        }
        self::assertSame(2, $appended[0]['firstPage'], 'Die Aufstellung hat eine Seite, der erste Beleg beginnt auf Seite 2.');
    }

    /**
     * Gemessen wurde die Aufstellung mit „nicht im Paket“ in jeder Zeile; lange Fundstellen wie
     * „S. 3–4; 12_Kostenvoranschlag ….xlsx“ brechen aber um und verlängern sie. Ohne erneutes
     * Messen zeigte dann jede Seitenangabe um eine Seite daneben.
     */
    public function testPageRefsStayRightWhenLongLocationsLengthenTheSummary(): void
    {
        $finances = [];
        for ($i = 0; $i < 30; $i++) {
            $finances[$i] = $this->finance('Rechnung ' . $i);
            $this->attachment($finances[$i], 'Rechnung.pdf', $this->pdf('plain.pdf'));
            $this->attachment($finances[$i], 'Kostenvoranschlag Chorwochenende Bildungshaus.xlsx', 'x', self::XLSX);
        }

        $this->zipFiles($this->service()->build([$this->row('Chorleitung', $finances)], true, 'Förderübersicht'));

        $written = $this->writtenAssemblers();
        self::assertGreaterThan(2, $written[0]->appended[0]['firstPage'], 'Die Fundstellen müssen die Aufstellung verlängern.');
        $expected = array_map(
            static fn (array $part): string => 'S. ' . $part['firstPage'] . '–' . ($part['firstPage'] + $part['pages'] - 1),
            $written[0]->appended
        );
        $printed = [];
        foreach ($written[0]->texts as $text) {
            if (preg_match('/^S\. \d+–\d+/', $text, $match) === 1) {
                $printed[] = $match[0];
            }
        }
        self::assertSame($expected, $printed);
    }

    public function testSplitsIntoPartsNamedOneOfN(): void
    {
        $first = $this->finance('Honorar Februar');
        $this->attachment($first, 'Rechnung.pdf', $this->pdf('plain.pdf'));
        $second = $this->finance('Honorar März');
        $this->attachment($second, 'Rechnung.pdf', $this->pdf('plain.pdf'));

        $files = $this->zipFiles($this->service(splitBytes: 4000)->build([$this->row('Chorleitung', [$first, $second])], true, 'Förderübersicht'));

        self::assertSame(['Rechnungen 1 von 2.pdf', 'Rechnungen 2 von 2.pdf'], array_keys($files));
        self::assertStringContainsString('Teil 2, S. 1–2', $this->summaryText());
        self::assertSame(2, $this->pageCountOf($files['Rechnungen 2 von 2.pdf']));
    }

    public function testOversizeRealResultTriggersOneRebuild(): void
    {
        $this->assemblers = new RecordingAssemblerFactory(oversizeWrites: 1);
        $first = $this->finance('Honorar Februar');
        $this->attachment($first, 'Rechnung.pdf', $this->pdf('plain.pdf'));
        $second = $this->finance('Honorar März');
        $this->attachment($second, 'Rechnung.pdf', $this->pdf('plain.pdf'));

        $files = $this->zipFiles($this->service()->build([$this->row('Chorleitung', [$first, $second])], true, 'Förderübersicht'));

        $this->assertLogged('grant.portal_package.oversize_retry');
        self::assertGreaterThan(1, count($files), 'Der zweite Bau teilt enger auf.');
        self::assertStringNotContainsString('größer als 10 MB', $this->summaryText());
    }

    public function testStillTooLargeAfterTheRebuildIsReportedInTheSummary(): void
    {
        $this->assemblers = new RecordingAssemblerFactory(oversizeWrites: 1000);
        $first = $this->finance('Honorar Februar');
        $this->attachment($first, 'Rechnung.pdf', $this->pdf('plain.pdf'));

        $files = $this->zipFiles($this->service()->build([$this->row('Chorleitung', [$first])], true, 'Förderübersicht'));

        self::assertSame(['Rechnungen.pdf'], array_keys($files));
        self::assertStringContainsString('größer als 10 MB', $this->summaryText());
    }

    /**
     * Ein verworfener Bauversuch lässt seine PDF-Teile nicht liegen: Sie werden vor dem
     * nächsten Versuch gelöscht, statt erst am Ende des Baus mit dem Arbeitsverzeichnis.
     * Sonst lagen bei drei Versuchen und sechs Teilen bis zu 180 MB statt 60 MB auf der
     * Platte (Antwort 2 aus Review-Lauf 113).
     */
    public function testPartsOfADiscardedAttemptAreRemovedBeforeTheRebuild(): void
    {
        $this->assemblers = new RecordingAssemblerFactory(oversizeWrites: 1000);
        $finance = $this->finance('Honorar Februar');
        $this->attachment($finance, 'Rechnung.pdf', $this->pdf('plain.pdf'));

        $this->zipFiles($this->service()->build([$this->row('Chorleitung', [$finance])], true, 'Förderübersicht'));

        self::assertSame(
            [0, 0, 0],
            $this->assemblers->partsBeforeWrite,
            'Jeder der drei Versuche beginnt mit einem leeren Arbeitsverzeichnis.'
        );
    }

    public function testUnreadablePdfIsSkippedAndReported(): void
    {
        $broken = $this->finance('Verschlüsselte Rechnung');
        $attachment = $this->attachment($broken, 'geschützt.pdf', $this->pdf('encrypted.pdf'));
        $fine = $this->finance('Honorar März');
        $this->attachment($fine, 'Rechnung.pdf', $this->pdf('plain.pdf'));

        $files = $this->zipFiles($this->service()->build([$this->row('Chorleitung', [$broken, $fine])], true, 'Förderübersicht'));

        self::assertSame(1 + 2, $this->pageCountOf($files['Rechnungen.pdf']));
        $summary = $this->summaryText();
        self::assertStringContainsString('nicht im Paket', $summary);
        self::assertStringContainsString('geschützt.pdf', $summary);
        $record = $this->assertLogged('grant.portal_package.skipped_attachment');
        self::assertSame((int) $attachment->id, $record['context']['attachment_id']);
        self::assertStringNotContainsString('geschützt', json_encode($record['context'], JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function testPdfThatCountsButCannotBeImportedIsSkippedAndReported(): void
    {
        $odd = $this->finance('Rechnung ohne Seitenmaß');
        $this->attachment($odd, 'seltsam.pdf', $this->pdf('no-mediabox.pdf'));
        $fine = $this->finance('Honorar April');
        $this->attachment($fine, 'Rechnung.pdf', $this->pdf('plain.pdf'));

        $files = $this->zipFiles($this->service()->build([$this->row('Chorleitung', [$odd, $fine])], true, 'Förderübersicht'));

        self::assertSame(1 + 2, $this->pageCountOf($files['Rechnungen.pdf']));
        self::assertStringContainsString('seltsam.pdf', $this->summaryText());
        $this->assertLogged('grant.portal_package.skipped_attachment');
    }

    public function testOfficeFilesAreAddedAsOwnEntries(): void
    {
        $finance = $this->finance('Abrechnung Probenwochenende');
        $this->attachment($finance, 'Rechnung.pdf', $this->pdf('plain.pdf'));
        $this->attachment($finance, 'Abrechnung.xlsx', 'xlsx-inhalt', self::XLSX);

        $files = $this->zipFiles($this->service()->build([$this->row('Chorleitung', [$finance])], true, 'Förderübersicht'));

        $officeName = $finance->running_number . '_Abrechnung.xlsx';
        self::assertSame(['Rechnungen.pdf', $officeName], array_keys($files));
        self::assertSame('xlsx-inhalt', $files[$officeName]);
        self::assertStringContainsString($officeName, $this->summaryText());
    }

    public function testTempFilesAreRemovedAlsoOnFailure(): void
    {
        $this->assemblers = new RecordingAssemblerFactory(failOnWrite: true);
        $finance = $this->finance('Honorar Februar');
        $this->attachment($finance, 'Rechnung.pdf', $this->pdf('plain.pdf'));
        $this->attachment($finance, 'Kassenbon.png', $this->png());
        $before = self::grantTempFiles();

        try {
            $this->service()->build([$this->row('Chorleitung', [$finance])], true, 'Förderübersicht');
            self::fail('Der Bau hätte scheitern müssen.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Schreiben absichtlich gescheitert.', $exception->getMessage());
        }

        self::assertSame($before, self::grantTempFiles());
    }

    private function service(int $splitBytes = PortalLimits::SPLIT_BYTES): GrantPortalPackageService
    {
        $logger = new Logger('test', [$this->logs]);

        return new GrantPortalPackageService(
            new PortalPackagePlanner(new PortalImageNormalizer()),
            new PortalSummaryRenderer(),
            new PortalImageNormalizer(),
            new GrantAttachmentFiles(AttachmentStore::fromEnvironment(), $logger),
            $this->assemblers,
            $logger,
            $splitBytes,
            self::portalTempDirectory()
        );
    }

    /** @param list<Finance> $finances */
    private function row(string $name, array $finances): GrantOverviewRow
    {
        $item = GrantItem::create(['name' => $name . ' ' . self::$number++, 'sort_order' => 900, 'is_active' => true]);

        return new GrantOverviewRow($item, '100.00', 100, '100.00', array_map(
            static fn (Finance $finance): Finance => $finance->load('attachments'),
            $finances
        ));
    }

    private function finance(string $description): Finance
    {
        return Finance::create([
            'running_number' => self::$number++,
            'invoice_date' => '2093-02-01',
            'description' => $description,
            'type' => Finance::TYPE_EXPENSE,
            'amount' => '100.00',
            'payment_method' => Finance::PAYMENT_METHOD_CASH,
            'finance_account_id' => $this->fixtureAccountId(),
        ])->refresh();
    }

    private function attachment(Finance $finance, string $name, string $content, string $mime = ''): Attachment
    {
        if ($mime === '') {
            $mime = str_ends_with($name, '.png') ? 'image/png' : 'application/pdf';
        }

        return Attachment::create([
            'entity_type' => Finance::ENTITY_TYPE,
            'entity_id' => $finance->id,
            'filename' => 'portal_' . self::$number++,
            'original_name' => $name,
            'mime_type' => $mime,
            'file_size' => strlen($content),
            'file_content' => $content,
        ]);
    }

    private function pdf(string $fixture): string
    {
        return (string) file_get_contents(self::PDF_FIXTURES . $fixture);
    }

    private function png(): string
    {
        ob_start();
        imagepng(imagecreatetruecolor(40, 60));

        return (string) ob_get_clean();
    }

    /** @return array<string, string> */
    private function zipFiles(string $path): array
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);

        return $files;
    }

    private function pageCountOf(string $pdf): int
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'portal-test');
        file_put_contents($path, $pdf);
        try {
            return (new TcLibPdfAssembler())->countPdfPages($path);
        } finally {
            unlink($path);
        }
    }

    /** @return list<object{texts: list<string>, appended: list<array{path: string, firstPage: int, pages: int}>}> */
    private function writtenAssemblers(): array
    {
        return array_values(array_filter(
            $this->assemblers->created,
            static fn (object $assembler): bool => $assembler->pageCount() > 0
        ));
    }

    /** Text der Aufstellung aus dem letzten Bau (die erste Datei mit Text). */
    private function summaryText(): string
    {
        $withText = array_values(array_filter(
            $this->assemblers->created,
            static fn (object $assembler): bool => $assembler->texts !== []
        ));
        self::assertNotEmpty($withText);

        return implode("\n", $withText[count($withText) - 1]->texts);
    }

    /** @return array{message: string, context: array<string, mixed>} */
    private function assertLogged(string $event): array
    {
        foreach ($this->logs->getRecords() as $record) {
            if (($record->context['event'] ?? null) === $event) {
                return ['message' => $record->message, 'context' => $record->context];
            }
        }
        self::fail('Kein Protokolleintrag ' . $event);
    }

    /** @return list<string> */
    private static function grantTempFiles(): array
    {
        $files = self::portalWorkFiles();
        sort($files);

        return $files;
    }
}
