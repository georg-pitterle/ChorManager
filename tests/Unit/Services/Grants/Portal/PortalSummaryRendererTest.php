<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Grants\Portal;

use App\Models\Finance;
use App\Models\GrantItem;
use App\Services\Grants\GrantOverviewRow;
use App\Services\Grants\GrantSettlementRow;
use App\Services\Grants\Portal\PortalHint;
use App\Services\Grants\Portal\PortalPageRef;
use App\Services\Grants\Portal\PortalSummaryRenderer;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Die Aufstellung vorne im Paket: dieselben Zahlen wie die Ansicht, je Rechnung die
 * Fundstelle im Paket, am Ende die Hinweise.
 */
final class PortalSummaryRendererTest extends TestCase
{
    private int $nextId = 1;

    public function testTotalsMatchTheOverview(): void
    {
        // Wie GrantOverviewService: angerechnet je Zeile gerundet, Summe aus den gerundeten Zeilen.
        $rows = [
            new GrantOverviewRow($this->item('Chorleitung'), '7200.01', 50, '3600.01', [$this->finance(1, '7200.01')]),
            new GrantOverviewRow($this->item('Noten'), '100.00', 100, '100.00', [$this->finance(2, '100.00')]),
        ];

        $text = $this->render($rows, true)->allText();

        self::assertStringContainsString('7.200,01 €', $text);
        self::assertStringContainsString('50 %', $text);
        self::assertStringContainsString('3.600,01 €', $text);
        self::assertStringContainsString('7.300,01 €', $text);
        self::assertStringContainsString('3.700,01 €', $text);
    }

    public function testEveryInvoiceIsListedWithItsLocation(): void
    {
        $finance = $this->finance(17, '45.90', 'Notenkauf Weihnachtskonzert');
        $rows = [new GrantOverviewRow($this->item('Noten'), '45.90', 100, '45.90', [$finance])];

        $text = $this->render($rows, true, [], [(int) $finance->id => 'Teil 2, S. 3–4'])->allText();

        self::assertStringContainsString('17', $text);
        self::assertStringContainsString('12.03.2026', $text);
        self::assertStringContainsString('Notenkauf Weihnachtskonzert', $text);
        self::assertStringContainsString('45,90 €', $text);
        self::assertStringContainsString('Teil 2, S. 3–4', $text);
    }

    public function testInvoiceWithoutLocationIsMarked(): void
    {
        $rows = [new GrantOverviewRow($this->item('Noten'), '10.00', 100, '10.00', [$this->finance(3, '10.00')])];

        self::assertStringContainsString('nicht im Paket', $this->render($rows, true)->allText());
    }

    public function testLongListsBreakPagesAndPageCountMatches(): void
    {
        $finances = [];
        for ($number = 1; $number <= 80; $number++) {
            $finances[] = $this->finance($number, '12.50', str_repeat('Chorleiterhonorar Probenwochenende ', 4));
        }
        $rows = [new GrantOverviewRow($this->item('Chorleitung'), '1000.00', 100, '1000.00', $finances)];
        $renderer = new PortalSummaryRenderer();

        $expected = $renderer->pageCount(new RecordingCanvas(), 'Förderübersicht', $rows, true, []);
        $canvas = $this->render($rows, true);

        self::assertGreaterThan(1, $expected);
        self::assertSame($expected, $canvas->pageCount());
        foreach ($canvas->pages as $index => $page) {
            self::assertContains('Beschreibung', $page, 'Spaltenkopf fehlt auf Seite ' . ($index + 1));
            self::assertContains(sprintf('Aufstellung – Seite %d von %d', $index + 1, $expected), $page);
        }
        self::assertSame(80, substr_count($canvas->allText(), 'nicht im Paket'));
    }

    public function testProjectSummaryHasNoShareColumns(): void
    {
        $rows = [new GrantSettlementRow($this->item('Busfahrt'), '1500.00', '1480.50', 1, [$this->finance(4, '1480.50')])];

        $text = $this->render($rows, false)->allText();

        self::assertStringNotContainsString('Anteil', $text);
        self::assertStringNotContainsString('angerechnet', $text);
        self::assertStringContainsString('1.500,00 €', $text);
        self::assertStringContainsString('1.480,50 €', $text);
    }

    public function testHintsAreListedAtTheEnd(): void
    {
        $rows = [new GrantOverviewRow($this->item('Noten'), '10.00', 100, '10.00', [$this->finance(3, '10.00')])];
        $hints = [new PortalHint(PortalHint::NO_ATTACHMENT, 'Beleg 3 hat keinen Beleg.', 3)];

        $canvas = $this->render($rows, true, $hints);

        $last = $canvas->pages[array_key_last($canvas->pages)];
        self::assertContains('Hinweise zum Paket', $last);
        self::assertStringContainsString('Beleg 3 hat keinen Beleg.', implode("\n", $last));
    }

    public function testPageRefLabels(): void
    {
        self::assertSame('S. 3–4', (new PortalPageRef(1, 3, 4, 1))->label());
        self::assertSame('S. 3', (new PortalPageRef(1, 3, 3, 1))->label());
        self::assertSame('Teil 2, S. 3–4', (new PortalPageRef(2, 3, 4, 2))->label());
    }

    /**
     * @param list<GrantOverviewRow|GrantSettlementRow> $rows
     * @param list<PortalHint> $hints
     * @param array<int, string> $locations
     */
    private function render(array $rows, bool $withShare, array $hints = [], array $locations = []): RecordingCanvas
    {
        $canvas = new RecordingCanvas();
        (new PortalSummaryRenderer())->render($canvas, 'Förderübersicht', $rows, $withShare, $hints, $locations);

        return $canvas;
    }

    private function item(string $name): GrantItem
    {
        $item = new GrantItem();
        $item->forceFill(['id' => $this->nextId++, 'name' => $name]);

        return $item;
    }

    private function finance(int $runningNumber, string $amount, string $description = 'Rechnung'): Finance
    {
        $finance = new Finance();
        $finance->forceFill([
            'id' => $this->nextId++,
            'running_number' => $runningNumber,
            'amount' => $amount,
            'description' => $description,
            'invoice_date' => CarbonImmutable::create(2026, 3, 12),
        ]);

        return $finance;
    }
}
