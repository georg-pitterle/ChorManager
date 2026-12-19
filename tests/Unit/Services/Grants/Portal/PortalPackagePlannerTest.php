<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Grants\Portal;

use App\Models\Attachment;
use App\Models\Finance;
use App\Models\GrantItem;
use App\Services\Grants\GrantOverviewRow;
use App\Services\Grants\Portal\PortalImageNormalizer;
use App\Services\Grants\Portal\PortalLimits;
use App\Services\Grants\Portal\PortalPackagePlan;
use App\Services\Grants\Portal\PortalPackagePlanner;
use App\Services\Grants\Portal\PortalPlannedFile;
use PHPUnit\Framework\TestCase;

/**
 * Der Planer entscheidet nur aus den Metadaten, welche Buchung in welche Datei kommt.
 * Grenzen: 10 MB je Datei, geteilt wird bei 9,5 MB an Buchungsgrenzen, höchstens 6 Dateien.
 */
final class PortalPackagePlannerTest extends TestCase
{
    private const MB = 1024 * 1024;
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private int $nextId = 1;

    public function testEverythingSmallFitsIntoOnePdfInRowOrder(): void
    {
        $plan = $this->plan([
            $this->row('Chorleitung', [$this->finance(3, [$this->pdf(self::MB)]), $this->finance(1, [$this->pdf(self::MB)])]),
            $this->row('Noten', [$this->finance(2, [$this->pdf(self::MB)])]),
        ]);

        self::assertSame(1, $plan->fileCount());
        self::assertSame([[3, 1, 2]], self::runningNumbersPerPdf($plan));
        self::assertSame([], $plan->hints);
    }

    public function testSplitsAtBookingBoundaries(): void
    {
        $plan = $this->plan([$this->row('Chorleitung', [
            $this->finance(1, [$this->pdf(2 * self::MB), $this->pdf(2 * self::MB)]),
            $this->finance(2, [$this->pdf(4 * self::MB)]),
            $this->finance(3, [$this->pdf(4 * self::MB)]),
        ])]);

        // 4 + 4 + Aufstellung passt unter 9,5 MB, die dritte Buchung nicht mehr.
        self::assertSame([[1, 2], [3]], self::runningNumbersPerPdf($plan));
        self::assertFalse($plan->files[0]->oversize);
    }

    public function testSummaryAllowanceCountsOnlyInTheFirstFile(): void
    {
        $plan = $this->plan([$this->row('Chorleitung', [
            $this->finance(1, [$this->pdf(9 * self::MB)]),
            $this->finance(2, [$this->pdf(9 * self::MB)]),
        ])]);

        self::assertSame(9 * self::MB + PortalLimits::SUMMARY_ESTIMATE_BYTES, $plan->files[0]->estimatedBytes);
        self::assertSame(9 * self::MB, $plan->files[1]->estimatedBytes);
    }

    public function testImagesAreEstimatedAfterShrinking(): void
    {
        $plan = $this->plan([$this->row('Noten', [
            $this->finance(1, [$this->attachment('image/jpeg', 4 * self::MB, 'foto.jpg')]),
            $this->finance(2, [$this->attachment('image/png', 100_000, 'klein.png')]),
        ])]);

        $bookings = $plan->files[0]->bookings;
        self::assertSame(PortalLimits::IMAGE_ESTIMATE_CAP, $bookings[0]->estimatedBytes);
        self::assertSame(100_000, $bookings[1]->estimatedBytes);
    }

    public function testOfficeAttachmentsBecomeOwnFiles(): void
    {
        $sheet = $this->attachment(self::XLSX, 50_000, 'Abrechnung.xlsx');
        $plan = $this->plan([$this->row('Chorleitung', [$this->finance(7, [$this->pdf(self::MB), $sheet])])]);

        self::assertSame(2, $plan->fileCount());
        self::assertSame([[7]], self::runningNumbersPerPdf($plan));
        self::assertCount(1, $plan->files[0]->bookings[0]->parts);
        $office = $plan->files[1];
        self::assertSame(PortalPlannedFile::KIND_OFFICE, $office->kind);
        self::assertSame($sheet, $office->attachment);
        self::assertSame(7, (int) $office->finance?->running_number);
    }

    /** Office-Belege gehen unverändert mit; über 10 MB nimmt sie das Portal nicht. */
    public function testOfficeFileLargerThanTheLimitGetsAHint(): void
    {
        $sheet = $this->attachment(self::XLSX, 12 * self::MB, 'Abrechnung.xlsx');
        $plan = $this->plan([$this->row('Chorleitung', [$this->finance(7, [$sheet])])]);

        self::assertSame(['oversize_file'], self::hintCodes($plan));
        self::assertSame(7, $plan->hints[0]->runningNumber);
        self::assertStringContainsString('„Abrechnung.xlsx“ hat 12,0 MB', $plan->hints[0]->message);
        self::assertSame(2, $plan->fileCount(), 'Die Datei geht trotzdem mit.');
    }

    public function testBookingLargerThanTheLimitGetsItsOwnFileAndAHint(): void
    {
        $plan = $this->plan([$this->row('Chorleitung', [
            $this->finance(1, [$this->pdf(self::MB)]),
            $this->finance(2, [$this->pdf(14 * self::MB)]),
            $this->finance(3, [$this->pdf(self::MB)]),
            $this->finance(4, [$this->pdf(self::MB)]),
        ])]);

        self::assertSame([[1], [2], [3, 4]], self::runningNumbersPerPdf($plan));
        self::assertSame([false, true, false], array_map(
            static fn (PortalPlannedFile $file): bool => $file->oversize,
            $plan->files
        ));
        self::assertSame(['oversize_booking'], self::hintCodes($plan));
        self::assertSame(2, $plan->hints[0]->runningNumber);
        self::assertStringContainsString('14,0 MB', $plan->hints[0]->message);
    }

    /**
     * Teilte sich die erste Riesen-Buchung die Datei mit der Aufstellung, wäre gerade das
     * wichtigste Dokument zu groß fürs Portal. Die Aufstellung bekommt deshalb Teil 1 allein.
     */
    public function testFirstBookingTooLargeLeavesTheSummaryAlone(): void
    {
        $plan = $this->plan([$this->row('Chorleitung', [
            $this->finance(1, [$this->pdf(12 * self::MB)]),
            $this->finance(2, [$this->pdf(self::MB)]),
        ])]);

        self::assertSame([[], [1], [2]], self::runningNumbersPerPdf($plan));
        self::assertFalse($plan->files[0]->oversize);
        self::assertTrue($plan->files[1]->oversize);
    }

    public function testMoreThanSixFilesWarnsButStillPlans(): void
    {
        $finances = [];
        for ($number = 1; $number <= 6; $number++) {
            $finances[] = $this->finance($number, [$this->attachment(self::XLSX, 10_000, 'Liste.xlsx')]);
        }
        $plan = $this->plan([$this->row('Chorleitung', $finances)]);

        self::assertSame(7, $plan->fileCount());
        self::assertTrue($plan->exceedsFileLimit());
        self::assertSame(['too_many_files'], self::hintCodes($plan));
        self::assertStringContainsString('7 Dateien', $plan->hints[0]->message);
        self::assertStringContainsString('6 Office-Belege', $plan->hints[0]->message);
        self::assertStringContainsString('als PDF speichern und neu anhängen', $plan->hints[0]->message);
    }

    public function testTooManyPdfPartsAdviseShrinkingTheReceipts(): void
    {
        $finances = [];
        for ($number = 1; $number <= 7; $number++) {
            $finances[] = $this->finance($number, [$this->pdf(9 * self::MB)]);
        }
        $plan = $this->plan([$this->row('Chorleitung', $finances)]);

        self::assertSame(['too_many_files'], self::hintCodes($plan));
        self::assertStringContainsString('große Belege verkleinern', $plan->hints[0]->message);
        self::assertStringNotContainsString('als PDF speichern', $plan->hints[0]->message);
    }

    public function testSixFilesAreFine(): void
    {
        $finances = [];
        for ($number = 1; $number <= 5; $number++) {
            $finances[] = $this->finance($number, [$this->attachment(self::XLSX, 10_000, 'Liste.xlsx')]);
        }
        $plan = $this->plan([$this->row('Chorleitung', $finances)]);

        self::assertSame(6, $plan->fileCount());
        self::assertFalse($plan->exceedsFileLimit());
    }

    public function testUnsupportedFormatIsSkippedWithAHint(): void
    {
        $normalizer = new PortalImageNormalizer();
        $finances = [$this->finance(1, [$this->attachment('application/zip', 1000, 'Belege.zip')])];
        if (!$normalizer->canRead('image/webp')) {
            $finances[] = $this->finance(2, [$this->attachment('image/webp', 1000, 'foto.webp')]);
        }
        $plan = $this->plan([$this->row('Chorleitung', $finances)]);

        self::assertSame([[]], self::runningNumbersPerPdf($plan));
        self::assertSame(array_fill(0, count($finances), 'unsupported_format'), self::hintCodes($plan));
        self::assertStringContainsString('Belege.zip', $plan->hints[0]->message);
    }

    public function testBookingWithoutAttachmentOnlyGetsAHint(): void
    {
        $plan = $this->plan([$this->row('Chorleitung', [$this->finance(5, [])])]);

        self::assertSame(1, $plan->fileCount());
        self::assertSame([[]], self::runningNumbersPerPdf($plan));
        self::assertSame(['no_attachment'], self::hintCodes($plan));
        self::assertSame(5, $plan->hints[0]->runningNumber);
        self::assertSame('Nr. 5 hat keinen Beleg.', $plan->hints[0]->message);
    }

    public function testBookingsWithoutAttachmentShareOneHint(): void
    {
        $plan = $this->plan([
            $this->row('Chorleitung', [$this->finance(12, []), $this->finance(3, [$this->pdf(self::MB)])]),
            $this->row('Noten', [$this->finance(7, [])]),
        ]);

        self::assertSame(['no_attachment'], self::hintCodes($plan));
        self::assertNull($plan->hints[0]->runningNumber);
        self::assertSame('2 Buchungen ohne Beleg: Nr. 7, 12.', $plan->hints[0]->message);
    }

    /** @param list<GrantOverviewRow> $rows */
    private function plan(array $rows): PortalPackagePlan
    {
        return (new PortalPackagePlanner(new PortalImageNormalizer()))->plan($rows);
    }

    /** @param list<Finance> $finances */
    private function row(string $name, array $finances): GrantOverviewRow
    {
        $item = new GrantItem();
        $item->forceFill(['id' => $this->nextId++, 'name' => $name]);

        return new GrantOverviewRow($item, '0.00', 100, '0.00', $finances);
    }

    /** @param list<Attachment> $attachments */
    private function finance(int $runningNumber, array $attachments): Finance
    {
        $finance = new Finance();
        $finance->forceFill(['id' => $this->nextId++, 'running_number' => $runningNumber, 'amount' => '10.00']);
        $finance->setRelation('attachments', collect($attachments));

        return $finance;
    }

    private function pdf(int $bytes): Attachment
    {
        return $this->attachment('application/pdf', $bytes, 'Rechnung.pdf');
    }

    private function attachment(string $mimeType, int $bytes, string $name): Attachment
    {
        $attachment = new Attachment();
        $attachment->forceFill([
            'id' => $this->nextId++,
            'mime_type' => $mimeType,
            'file_size' => $bytes,
            'original_name' => $name,
        ]);

        return $attachment;
    }

    /** @return list<list<int>> laufende Nummern je PDF-Datei */
    private static function runningNumbersPerPdf(PortalPackagePlan $plan): array
    {
        $result = [];
        foreach ($plan->files as $file) {
            if ($file->kind === PortalPlannedFile::KIND_PDF) {
                $result[] = array_map(static fn ($booking): int => (int) $booking->finance->running_number, $file->bookings);
            }
        }

        return $result;
    }

    /** @return list<string> */
    private static function hintCodes(PortalPackagePlan $plan): array
    {
        return array_map(static fn ($hint): string => $hint->code, $plan->hints);
    }
}
