<?php

declare(strict_types=1);

namespace App\Services\Grants\Portal;

use App\Models\Attachment;
use App\Models\Finance;
use App\Services\Grants\GrantAttachmentFiles;
use App\Services\Grants\GrantOverviewRow;
use App\Services\Grants\GrantSettlementRow;
use App\Services\Pdf\PdfAssemblerFactory;
use App\Services\Pdf\UnreadablePdfException;
use Psr\Log\LoggerInterface;

/**
 * Baut das Paket fürs Förderportal als ZIP: `Rechnungen.pdf` (oder `Rechnungen 1 von 3.pdf` …)
 * mit der Aufstellung vorne und den Belegen dahinter, Office-Belege als eigene Dateien.
 *
 * Ablauf: Plan aus den Metadaten → Belege in ein eigenes Arbeitsverzeichnis kopieren, Bilder
 * verkleinern, Seiten zählen (nicht lesbare Belege fallen heraus und werden gemeldet) →
 * Seitenzahl der Aufstellung → Fundstellen → Dateien schreiben. Wird ein Teil trotz Schätzung
 * größer als 10 MB, folgt genau ein Bau mit engerer Teilung; bleibt es dabei, steht das als
 * Hinweis in der Aufstellung.
 */
final class GrantPortalPackageService
{
    private const MISSING_EVENT = 'grant.portal_package.attachment_missing';
    private const MAX_MEASURE_ROUNDS = 4;

    private readonly string $tempDirectory;

    public function __construct(
        private readonly PortalPackagePlanner $planner,
        private readonly PortalSummaryRenderer $renderer,
        private readonly PortalImageNormalizer $images,
        private readonly GrantAttachmentFiles $files,
        private readonly PdfAssemblerFactory $assemblers,
        private readonly LoggerInterface $logger,
        private readonly int $splitBytes = PortalLimits::SPLIT_BYTES,
        ?string $tempDirectory = null,
    ) {
        // Eigenes Verzeichnis nur für Tests: parallele Testprozesse teilen sich sonst /tmp
        // und sähen beim Prüfen auf liegengebliebene Dateien die Arbeitsdateien der anderen.
        $this->tempDirectory = $tempDirectory ?? sys_get_temp_dir();
    }

    /**
     * Vorab-Prüfung für die Seite: nur aus den Metadaten, ohne eine Datei zu öffnen.
     *
     * @param list<GrantOverviewRow|GrantSettlementRow> $rows
     */
    public function plan(array $rows): PortalPackagePlan
    {
        return $this->planner->plan($rows, $this->splitBytes);
    }

    /**
     * Baut das ZIP in eine Temp-Datei und gibt deren Pfad zurück; löschen muss der Aufrufer.
     *
     * @param list<GrantOverviewRow|GrantSettlementRow> $rows Postenzeilen in der Reihenfolge der Ansicht
     * @param bool $withShare Anteil und angerechnet (laufende Kosten, nicht bei Projekten)
     * @param string $title Überschrift der Aufstellung
     */
    public function build(array $rows, bool $withShare, string $title): string
    {
        $started = microtime(true);
        $workDir = $this->createWorkDir();
        $zipPath = null;

        try {
            $prepared = [];
            $buildHints = [];
            $plan = $this->planner->plan($rows, $this->splitBytes);
            $this->prepare($plan, $prepared, $buildHints, $workDir);
            [$officeEntries, $officeNames] = $this->officeEntries($plan, $buildHints, $workDir);

            $attempt = 1;
            $written = $this->writePdfs($plan, $rows, $withShare, $title, $buildHints, $prepared, $officeNames, $workDir);
            $tooLarge = self::unplannedOversize($written);
            if ($tooLarge !== []) {
                $split = self::tighterSplit($tooLarge);
                $this->logger->info('Grant portal package part larger than estimated, rebuilding.', [
                    'event' => 'grant.portal_package.oversize_retry',
                    'largest_bytes' => max(array_column($tooLarge, 'bytes')),
                    'split_bytes' => $split,
                ]);
                $plan = $this->planner->plan($rows, $split);
                $this->prepare($plan, $prepared, $buildHints, $workDir);
                self::discard($written);
                $attempt = 2;
                $written = $this->writePdfs($plan, $rows, $withShare, $title, $buildHints, $prepared, $officeNames, $workDir);
                $tooLarge = self::unplannedOversize($written);
                if ($tooLarge !== []) {
                    foreach ($tooLarge as $file) {
                        $buildHints['oversize_file_' . $file['number']] = new PortalHint(PortalHint::OVERSIZE_FILE, sprintf(
                            'Teil %d ist mit %s größer als 10 MB und muss vor dem Hochladen verkleinert werden.',
                            $file['number'],
                            PortalPackagePlanner::megabytes($file['bytes'])
                        ));
                    }
                    self::discard($written);
                    $attempt = 3;
                    $written = $this->writePdfs($plan, $rows, $withShare, $title, $buildHints, $prepared, $officeNames, $workDir);
                }
            }

            $zipPath = $this->zip($written, $officeEntries);
            $this->logger->info('Grant portal package built.', [
                'event' => 'grant.portal_package.built',
                'files' => \count($written) + \count($officeEntries),
                'bytes' => array_sum(array_column($written, 'bytes')),
                'attempts' => $attempt,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);

            return $zipPath;
        } catch (\Throwable $exception) {
            if ($zipPath !== null) {
                @unlink($zipPath);
            }
            throw $exception;
        } finally {
            self::removeWorkDir($workDir);
        }
    }

    /**
     * Holt jeden Beleg des Plans einmal als Datei und zählt seine Seiten. Ergebnisse bleiben
     * über einen zweiten Bau hinweg im Zwischenspeicher.
     *
     * @param array<int, array{kind: string, path: string, pages: int, image: ?NormalizedImage}|null> $prepared
     * @param array<string, PortalHint> $buildHints
     */
    private function prepare(PortalPackagePlan $plan, array &$prepared, array &$buildHints, string $workDir): void
    {
        $measure = $this->assemblers->create();
        foreach ($plan->pdfFiles() as $file) {
            foreach ($file->bookings as $booking) {
                foreach ($booking->parts as $attachment) {
                    $id = (int) $attachment->id;
                    if (\array_key_exists($id, $prepared)) {
                        continue;
                    }
                    $prepared[$id] = null;
                    $tempFiles = [];
                    $path = $this->files->copyToTemp($attachment, $tempFiles, self::MISSING_EVENT, $workDir);
                    if ($path === null) {
                        $buildHints['missing_' . $id] = self::partHint($booking->finance, $attachment, 'fehlt im Speicher');
                        continue;
                    }
                    if ((string) $attachment->mime_type === PortalLimits::PDF_MIME_TYPE) {
                        try {
                            $pages = $measure->countPdfPages($path);
                            $prepared[$id] = ['kind' => 'pdf', 'path' => $path, 'pages' => $pages, 'image' => null];
                        } catch (UnreadablePdfException) {
                            $this->skipped($attachment, 'unreadable_pdf');
                            $buildHints['unreadable_' . $id] = self::partHint(
                                $booking->finance,
                                $attachment,
                                'ließ sich nicht lesen (beschädigt oder verschlüsselt)'
                            );
                        }
                        continue;
                    }
                    // Gleich ins Arbeitsverzeichnis: Lag das verkleinerte Bild erst im
                    // Temp-Verzeichnis des Systems, musste es von dort hierher verschoben
                    // werden - und ein rename() über Dateisystemgrenzen hinweg scheitert,
                    // worauf der Pfad ins Leere zeigte und der ganze Download abbrach,
                    // statt nur diesen einen Beleg zu überspringen.
                    $image = $this->images->normalize($path, (string) $attachment->mime_type, $workDir);
                    if ($image === null) {
                        $this->skipped($attachment, 'unreadable_image');
                        $buildHints['unreadable_' . $id] = self::partHint(
                            $booking->finance,
                            $attachment,
                            'ließ sich als Bild nicht lesen'
                        );
                        continue;
                    }
                    $prepared[$id] = ['kind' => 'image', 'path' => $image->path, 'pages' => 1, 'image' => $image];
                }
            }
        }
    }

    /**
     * Office-Belege als eigene ZIP-Einträge `<lfd. Nr.>_<Originalname>`, dazu ihre Namen je
     * Buchung für die Fundstelle in der Aufstellung.
     *
     * @param array<string, PortalHint> $buildHints
     * @return array{0: list<array{name: string, path: string}>, 1: array<int, list<string>>}
     */
    private function officeEntries(PortalPackagePlan $plan, array &$buildHints, string $workDir): array
    {
        $entries = [];
        $names = [];
        $used = ['rechnungen.pdf' => true];
        foreach ($plan->files as $file) {
            if ($file->kind !== PortalPlannedFile::KIND_OFFICE || $file->finance === null || $file->attachment === null) {
                continue;
            }
            $tempFiles = [];
            $path = $this->files->copyToTemp($file->attachment, $tempFiles, self::MISSING_EVENT, $workDir);
            if ($path === null) {
                $hint = self::partHint($file->finance, $file->attachment, 'fehlt im Speicher');
                $buildHints['missing_' . (int) $file->attachment->id] = $hint;
                continue;
            }
            $name = GrantAttachmentFiles::uniqueName(
                $used,
                $file->finance->running_number . '_'
                    . GrantAttachmentFiles::safeName((string) $file->attachment->original_name, 'Beleg')
            );
            $entries[] = ['name' => $name, 'path' => $path];
            $names[(int) $file->finance->id][] = $name;
        }

        return [$entries, $names];
    }

    /**
     * @param list<GrantOverviewRow|GrantSettlementRow> $rows
     * @param array<string, PortalHint> $buildHints
     * @param array<int, array{kind: string, path: string, pages: int, image: ?NormalizedImage}|null> $prepared
     * @param array<int, list<string>> $officeNames
     * @return list<array{number: int, path: string, bytes: int, oversize: bool, estimated: int}>
     */
    private function writePdfs(
        PortalPackagePlan $plan,
        array $rows,
        bool $withShare,
        string $title,
        array $buildHints,
        array $prepared,
        array $officeNames,
        string $workDir
    ): array {
        $hints = [...$plan->hints, ...array_values($buildHints)];
        $pdfFiles = $plan->pdfFiles();
        // Die Fundstellen hängen an der Länge der Aufstellung, und die Aufstellung an den
        // Fundstellen: lange Angaben brechen um. Gemessen wird deshalb, bis die Seitenzahl
        // steht; die Angaben wachsen nur mit der Seitenzahl, das endet nach wenigen Runden.
        $measure = $this->assemblers->create();
        $summaryPages = $this->renderer->pageCount($measure, $title, $rows, $withShare, $hints);
        $locations = $this->locations($pdfFiles, $summaryPages, $prepared, $officeNames);
        for ($round = 0; $round < self::MAX_MEASURE_ROUNDS; $round++) {
            $measured = $this->renderer->pageCount($measure, $title, $rows, $withShare, $hints, $locations);
            if ($measured === $summaryPages) {
                break;
            }
            $summaryPages = $measured;
            $locations = $this->locations($pdfFiles, $summaryPages, $prepared, $officeNames);
        }

        $written = [];
        foreach ($pdfFiles as $index => $file) {
            $pdf = $this->assemblers->create();
            if ($index === 0) {
                $this->renderer->render($pdf, $title, $rows, $withShare, $hints, $locations);
            }
            foreach ($file->bookings as $booking) {
                foreach ($booking->parts as $attachment) {
                    $part = $prepared[(int) $attachment->id] ?? null;
                    if ($part === null) {
                        continue;
                    }
                    if ($part['image'] !== null) {
                        $pdf->appendImagePage($part['image']);
                    } else {
                        $pdf->appendPdf($part['path']);
                    }
                }
            }
            $path = $workDir . '/part-' . bin2hex(random_bytes(4)) . '.pdf';
            $written[] = [
                'number' => $index + 1,
                'path' => $path,
                'bytes' => $pdf->writeTo($path),
                'oversize' => $file->oversize,
                'estimated' => $file->estimatedBytes,
            ];
        }

        return $written;
    }

    /**
     * Fundstelle je Buchung: Seiten im Paket, dazu die Namen der Office-Dateien.
     *
     * @param list<PortalPlannedFile> $pdfFiles
     * @param array<int, array{kind: string, path: string, pages: int, image: ?NormalizedImage}|null> $prepared
     * @param array<int, list<string>> $officeNames
     * @return array<int, string>
     */
    private function locations(array $pdfFiles, int $summaryPages, array $prepared, array $officeNames): array
    {
        $fileCount = \count($pdfFiles);
        $locations = [];
        foreach ($pdfFiles as $index => $file) {
            $page = $index === 0 ? $summaryPages + 1 : 1;
            foreach ($file->bookings as $booking) {
                $pages = 0;
                foreach ($booking->parts as $attachment) {
                    $pages += $prepared[(int) $attachment->id]['pages'] ?? 0;
                }
                if ($pages > 0) {
                    $ref = new PortalPageRef($index + 1, $page, $page + $pages - 1, $fileCount);
                    $locations[(int) $booking->finance->id] = $ref->label();
                    $page += $pages;
                }
            }
        }
        foreach ($officeNames as $financeId => $names) {
            $locations[$financeId] = isset($locations[$financeId])
                ? $locations[$financeId] . '; ' . implode('; ', $names)
                : implode('; ', $names);
        }

        return $locations;
    }

    /**
     * @param list<array{number: int, path: string, bytes: int, oversize: bool, estimated: int}> $written
     * @param list<array{name: string, path: string}> $officeEntries
     */
    private function zip(array $written, array $officeEntries): string
    {
        $zipPath = tempnam($this->tempDirectory, 'grant-portal-zip');
        if ($zipPath === false) {
            throw new \RuntimeException('Could not create temporary ZIP file.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::OVERWRITE) !== true) {
            @unlink($zipPath);
            throw new \RuntimeException('Could not open ZIP archive.');
        }
        $count = \count($written);
        foreach ($written as $file) {
            $name = $count === 1 ? 'Rechnungen.pdf' : sprintf('Rechnungen %d von %d.pdf', $file['number'], $count);
            $zip->addFile($file['path'], $name);
        }
        foreach ($officeEntries as $entry) {
            $zip->addFile($entry['path'], $entry['name']);
        }
        if (!$zip->close()) {
            @unlink($zipPath);
            throw new \RuntimeException('Could not write ZIP archive.');
        }

        return $zipPath;
    }

    /**
     * Die Teile eines verworfenen Bauversuchs. Sie liegen im Arbeitsverzeichnis, das erst
     * am Ende des Baus fällt - bis dahin trügen drei Versuche mit je sechs Teilen bis zu
     * 180 MB statt 60 MB. Der Neubau schreibt unter neuen Namen, diese hier liest niemand
     * mehr.
     *
     * @param list<array{number: int, path: string, bytes: int, oversize: bool, estimated: int}> $written
     */
    private static function discard(array $written): void
    {
        foreach ($written as $file) {
            @unlink($file['path']);
        }
    }

    /**
     * @param list<array{number: int, path: string, bytes: int, oversize: bool, estimated: int}> $written
     * @return list<array{number: int, path: string, bytes: int, oversize: bool, estimated: int}>
     */
    private static function unplannedOversize(array $written): array
    {
        return array_values(array_filter(
            $written,
            static fn (array $file): bool => !$file['oversize'] && $file['bytes'] > PortalLimits::MAX_FILE_BYTES
        ));
    }

    /**
     * Die Schätzung lag um den Faktor tatsächlich/geschätzt zu niedrig: so viel enger wird
     * geteilt, mit 5 % Reserve.
     *
     * @param non-empty-list<array{number: int, path: string, bytes: int, oversize: bool, estimated: int}> $tooLarge
     */
    private static function tighterSplit(array $tooLarge): int
    {
        $factor = min(array_map(
            static fn (array $file): float => max(1, $file['estimated']) / max(1, $file['bytes']),
            $tooLarge
        ));

        return max(1, (int) floor(PortalLimits::MAX_FILE_BYTES * $factor * 0.95));
    }

    private function skipped(Attachment $attachment, string $reason): void
    {
        // Ohne Dateiname: er stammt von der hochladenden Person.
        $this->logger->warning('Attachment skipped while building the grant portal package.', [
            'event' => 'grant.portal_package.skipped_attachment',
            'attachment_id' => (int) $attachment->id,
            'reason' => $reason,
        ]);
    }

    private static function partHint(Finance $finance, Attachment $attachment, string $problem): PortalHint
    {
        $number = (int) $finance->running_number;

        return new PortalHint(
            PortalHint::UNREADABLE,
            sprintf('Nr. %d: „%s“ %s und ist nicht im Paket.', $number, $attachment->original_name, $problem),
            $number
        );
    }

    private function createWorkDir(): string
    {
        $path = $this->tempDirectory . '/grant-portal-' . bin2hex(random_bytes(8));
        if (!mkdir($path, 0700)) {
            throw new \RuntimeException('Could not create the working directory.');
        }

        return $path;
    }

    private static function removeWorkDir(string $path): void
    {
        foreach (glob($path . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($path);
    }
}
