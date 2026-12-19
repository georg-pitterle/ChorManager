<?php

declare(strict_types=1);

namespace App\Services\Grants\Portal;

use App\Models\Finance;
use App\Services\Grants\GrantOverviewRow;
use App\Services\Grants\GrantSettlementRow;
use App\Services\Pdf\PdfCanvas;
use App\Services\Pdf\TextWrapper;
use App\Util\DecimalCents;

/**
 * Die Aufstellung vorne im Paket: je Postenzeile die Beträge wie in der Ansicht, darunter
 * die Rechnungen mit ihrer Fundstelle im Paket, am Ende die Summen und die Hinweise.
 *
 * pageCount() und render() teilen sich dasselbe Layout: Die Seitenzahl der Aufstellung muss
 * feststehen, bevor die Fundstellen der Belege berechnet werden können.
 */
final class PortalSummaryRenderer
{
    private const FONT = 9.0;
    private const LINE = 12.0;
    private const TITLE_HEIGHT = 44.0;
    private const CONTINUED_HEIGHT = 20.0;
    private const COLUMN_HEAD_HEIGHT = 18.0;

    private const COL_NUMBER = 32.0;
    private const COL_DATE = 58.0;
    private const COL_AMOUNT = 68.0;
    private const COL_LOCATION = 104.0;
    private const GAP = 6.0;
    private const LOCATION_GAP = 14.0;

    /**
     * @param list<GrantOverviewRow|GrantSettlementRow> $rows
     * @param list<PortalHint> $hints
     * @param array<int, string> $locations Fundstelle je Buchungs-ID; lange Angaben brechen um
     */
    public function pageCount(
        PdfCanvas $measure,
        string $title,
        array $rows,
        bool $withShare,
        array $hints,
        array $locations = []
    ): int {
        return \count($this->paginate($measure, $this->blocks($measure, $rows, $withShare, $hints, $locations)));
    }

    /**
     * @param list<GrantOverviewRow|GrantSettlementRow> $rows
     * @param list<PortalHint> $hints
     * @param array<int, string> $locations Fundstelle je Buchungs-ID
     */
    public function render(
        PdfCanvas $canvas,
        string $title,
        array $rows,
        bool $withShare,
        array $hints,
        array $locations
    ): void {
        $pages = $this->paginate($canvas, $this->blocks($canvas, $rows, $withShare, $hints, $locations));
        $total = \count($pages);
        $left = $canvas->contentLeft();

        foreach ($pages as $index => $blocks) {
            $canvas->addPage();
            $y = $canvas->contentTop();
            if ($index === 0) {
                $canvas->text($left, $y, $title, 13.0, 'B');
                $canvas->text($left, $y + 18.0, 'Aufstellung der Rechnungen · erstellt am ' . date('d.m.Y'), 8.0);
                $y += self::TITLE_HEIGHT;
            } else {
                $canvas->text($left, $y, $title . ' (Fortsetzung)', 9.0, 'B');
                $y += self::CONTINUED_HEIGHT;
            }
            $y = $this->drawColumnHead($canvas, $y);
            foreach ($blocks as $block) {
                ($block['draw'])($canvas, $y);
                $y += $block['height'];
            }
            $footer = sprintf('Aufstellung – Seite %d von %d', $index + 1, $total);
            $canvas->text($left, $canvas->contentBottom() + 8.0, $footer, 7.0);
        }
    }

    /**
     * @param list<GrantOverviewRow|GrantSettlementRow> $rows
     * @param list<PortalHint> $hints
     * @param array<int, string> $locations
     * @return list<array{height: float, keepWithNext: bool, draw: callable(PdfCanvas, float): void}>
     */
    private function blocks(PdfCanvas $canvas, array $rows, bool $withShare, array $hints, array $locations): array
    {
        $left = $canvas->contentLeft();
        $width = $canvas->contentWidth();
        $blocks = [];
        $grossTotal = 0;
        $secondTotal = 0;

        foreach ($rows as $row) {
            if ($row instanceof GrantOverviewRow) {
                $gross = DecimalCents::parse($row->gross);
                $second = DecimalCents::parse($row->credited);
                $summary = $withShare
                    ? sprintf(
                        'Gesamt %s · Anteil %d %% · angerechnet %s',
                        self::money($gross),
                        $row->sharePercent,
                        self::money($second)
                    )
                    : 'Gesamt ' . self::money($gross);
            } else {
                $second = DecimalCents::parse($row->planned);
                $gross = DecimalCents::parse($row->actual);
                $summary = sprintf('geplant %s · abgerechnet %s', self::money($second), self::money($gross));
            }
            $grossTotal += $gross;
            $secondTotal += $second;
            $name = (string) $row->item->name;
            $blocks[] = [
                'height' => 36.0,
                'keepWithNext' => $row->finances !== [],
                'draw' => static function (PdfCanvas $canvas, float $y) use ($left, $width, $name, $summary): void {
                    $canvas->text($left, $y + 6.0, $name, 10.0, 'B');
                    $canvas->text($left, $y + 19.0, $summary, 8.0);
                    $canvas->line($left, $y + 33.0, $left + $width, $y + 33.0);
                },
            ];
            foreach ($row->finances as $finance) {
                $blocks[] = $this->invoiceBlock($canvas, $finance, $locations[(int) $finance->id] ?? 'nicht im Paket');
            }
        }

        $totals = $rows === [] || $rows[0] instanceof GrantOverviewRow
            ? ($withShare
                ? sprintf('Summe gesamt %s · angerechnet %s', self::money($grossTotal), self::money($secondTotal))
                : 'Summe ' . self::money($grossTotal))
            : sprintf('Summe geplant %s · abgerechnet %s', self::money($secondTotal), self::money($grossTotal));
        $blocks[] = [
            'height' => 30.0,
            'keepWithNext' => false,
            'draw' => static function (PdfCanvas $canvas, float $y) use ($left, $width, $totals): void {
                $canvas->line($left, $y + 6.0, $left + $width, $y + 6.0);
                $canvas->text($left, $y + 10.0, $totals, 10.0, 'B');
            },
        ];

        if ($hints !== []) {
            $blocks[] = [
                'height' => 26.0,
                'keepWithNext' => true,
                'draw' => static function (PdfCanvas $canvas, float $y) use ($left): void {
                    $canvas->text($left, $y + 10.0, 'Hinweise zum Paket', 10.0, 'B');
                },
            ];
            foreach ($hints as $hint) {
                $lines = $this->wrap($canvas, '– ' . $hint->message, $width);
                $blocks[] = [
                    'height' => \count($lines) * self::LINE + 2.0,
                    'keepWithNext' => false,
                    'draw' => static function (PdfCanvas $canvas, float $y) use ($left, $lines): void {
                        foreach ($lines as $offset => $line) {
                            $canvas->text($left, $y + $offset * self::LINE, $line, self::FONT);
                        }
                    },
                ];
            }
        }

        return $blocks;
    }

    /** @return array{height: float, keepWithNext: bool, draw: callable(PdfCanvas, float): void} */
    private function invoiceBlock(PdfCanvas $canvas, Finance $finance, string $location): array
    {
        $left = $canvas->contentLeft();
        $descriptionWidth = $this->descriptionWidth($canvas);
        $descriptionX = $left + self::COL_NUMBER + self::COL_DATE;
        $amountRight = $descriptionX + $descriptionWidth + self::GAP + self::COL_AMOUNT;
        $locationX = $amountRight + self::LOCATION_GAP;

        $description = $this->wrap($canvas, (string) $finance->description, $descriptionWidth);
        $locationLines = $this->wrap($canvas, $location, self::COL_LOCATION);
        $number = (string) $finance->running_number;
        $date = $finance->invoice_date?->format('d.m.Y') ?? '';
        $amount = self::money(DecimalCents::parse((string) $finance->amount));
        $amountWidth = $canvas->stringWidth($amount, self::FONT);

        return [
            'height' => max(\count($description), \count($locationLines), 1) * self::LINE + 4.0,
            'keepWithNext' => false,
            'draw' => static function (
                PdfCanvas $canvas,
                float $y
            ) use (
                $left,
                $descriptionX,
                $amountRight,
                $amountWidth,
                $locationX,
                $number,
                $date,
                $amount,
                $description,
                $locationLines
            ): void {
                $y += 2.0;
                $canvas->text($left, $y, $number, self::FONT);
                $canvas->text($left + self::COL_NUMBER, $y, $date, self::FONT);
                foreach ($description as $offset => $line) {
                    $canvas->text($descriptionX, $y + $offset * self::LINE, $line, self::FONT);
                }
                $canvas->text($amountRight - $amountWidth, $y, $amount, self::FONT);
                foreach ($locationLines as $offset => $line) {
                    $canvas->text($locationX, $y + $offset * self::LINE, $line, self::FONT);
                }
            },
        ];
    }

    private function drawColumnHead(PdfCanvas $canvas, float $y): float
    {
        $left = $canvas->contentLeft();
        $descriptionX = $left + self::COL_NUMBER + self::COL_DATE;
        $amountRight = $descriptionX + $this->descriptionWidth($canvas) + self::GAP + self::COL_AMOUNT;
        $canvas->text($left, $y, 'Nr.', 8.0, 'B');
        $canvas->text($left + self::COL_NUMBER, $y, 'Datum', 8.0, 'B');
        $canvas->text($descriptionX, $y, 'Beschreibung', 8.0, 'B');
        $canvas->text($amountRight - $canvas->stringWidth('Betrag', 8.0), $y, 'Betrag', 8.0, 'B');
        $canvas->text($amountRight + self::LOCATION_GAP, $y, 'im Paket', 8.0, 'B');
        $canvas->line($left, $y + 12.0, $left + $canvas->contentWidth(), $y + 12.0);

        return $y + self::COLUMN_HEAD_HEIGHT;
    }

    /**
     * @param list<array{height: float, keepWithNext: bool, draw: callable(PdfCanvas, float): void}> $blocks
     * @return list<list<array{height: float, keepWithNext: bool, draw: callable(PdfCanvas, float): void}>>
     */
    private function paginate(PdfCanvas $canvas, array $blocks): array
    {
        $pages = [[]];
        $y = $canvas->contentTop() + self::TITLE_HEIGHT + self::COLUMN_HEAD_HEIGHT;
        $bottom = $canvas->contentBottom();

        foreach ($blocks as $index => $block) {
            $needed = $block['height'] + ($block['keepWithNext'] ? ($blocks[$index + 1]['height'] ?? 0.0) : 0.0);
            if ($pages[\count($pages) - 1] !== [] && $y + $needed > $bottom) {
                $pages[] = [];
                $y = $canvas->contentTop() + self::CONTINUED_HEIGHT + self::COLUMN_HEAD_HEIGHT;
            }
            $pages[\count($pages) - 1][] = $block;
            $y += $block['height'];
        }

        return $pages;
    }

    private function descriptionWidth(PdfCanvas $canvas): float
    {
        $fixed = self::COL_NUMBER + self::COL_DATE + self::GAP + self::COL_AMOUNT + self::LOCATION_GAP + self::COL_LOCATION;

        return max(80.0, $canvas->contentWidth() - $fixed);
    }

    /** @return list<string> */
    private function wrap(PdfCanvas $canvas, string $text, float $width): array
    {
        $lines = TextWrapper::wrap(
            $text,
            $width,
            self::FONT,
            static fn (string $part, float $size): float => $canvas->stringWidth($part, $size)
        );

        return $lines === [] ? [''] : array_values($lines);
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.') . ' €';
    }
}
