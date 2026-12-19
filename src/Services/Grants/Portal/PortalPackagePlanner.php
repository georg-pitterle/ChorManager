<?php

declare(strict_types=1);

namespace App\Services\Grants\Portal;

use App\Models\Attachment;
use App\Models\Finance;
use App\Services\Grants\GrantOverviewRow;
use App\Services\Grants\GrantSettlementRow;

/**
 * Plant das Paket fürs Förderportal allein aus den Metadaten der Anhänge, ohne eine Datei zu
 * öffnen: deshalb taugt der Plan auch für die Vorab-Prüfung beim Aufbau der Seite.
 *
 * Die Buchungen kommen in der Reihenfolge der Ansicht der Reihe nach ins Sammel-PDF; ist ein
 * Teil voll, beginnt der nächste. Eine Buchung wird nie geteilt. PDFs zählen mit ihrer Größe,
 * Bilder mit der Schätzung nach dem Verkleinern; Office-Belege werden eigene Dateien.
 */
final class PortalPackagePlanner
{
    public function __construct(private readonly PortalImageNormalizer $images)
    {
    }

    /** @param list<GrantOverviewRow|GrantSettlementRow> $rows Postenzeilen in der Reihenfolge der Ansicht */
    public function plan(array $rows, int $splitBytes = PortalLimits::SPLIT_BYTES): PortalPackagePlan
    {
        $pdfFiles = [];
        $officeFiles = [];
        $hints = [];
        $withoutAttachment = [];

        $current = [];
        $currentBytes = PortalLimits::SUMMARY_ESTIMATE_BYTES;
        $close = static function (bool $oversize = false) use (&$pdfFiles, &$current, &$currentBytes): void {
            $pdfFiles[] = PortalPlannedFile::pdf($current, $currentBytes, $oversize);
            $current = [];
            $currentBytes = 0;
        };

        foreach ($rows as $row) {
            foreach ($row->finances as $finance) {
                $parts = [];
                $estimate = 0;
                $attachments = $this->attachmentsOf($finance);
                if ($attachments === []) {
                    $withoutAttachment[] = (int) $finance->running_number;
                }
                foreach ($attachments as $attachment) {
                    $mimeType = (string) $attachment->mime_type;
                    $bytes = (int) $attachment->file_size;
                    if ($mimeType === PortalLimits::PDF_MIME_TYPE) {
                        $parts[] = $attachment;
                        $estimate += $bytes;
                    } elseif ($this->images->canRead($mimeType)) {
                        $parts[] = $attachment;
                        $estimate += min($bytes, PortalLimits::IMAGE_ESTIMATE_CAP);
                    } elseif (\in_array($mimeType, PortalLimits::OFFICE_MIME_TYPES, true)) {
                        $officeFiles[] = PortalPlannedFile::office($finance, $attachment);
                        // Geht unverändert mit; verkleinern lässt sie sich hier nicht.
                        if ($bytes > PortalLimits::MAX_FILE_BYTES) {
                            $hints[] = self::hint(PortalHint::OVERSIZE_FILE, $finance, sprintf(
                                '„%s“ hat %s und passt nicht ins Portal (höchstens %s je Datei).',
                                $attachment->original_name,
                                self::megabytes($bytes),
                                self::megabytes(PortalLimits::MAX_FILE_BYTES)
                            ));
                        }
                    } else {
                        $hints[] = self::hint(PortalHint::UNSUPPORTED_FORMAT, $finance, sprintf(
                            '„%s“ hat ein Format, das das Portal nicht annimmt; die Datei fehlt im Paket.',
                            $attachment->original_name
                        ));
                    }
                }
                if ($parts === []) {
                    continue;
                }

                $booking = new PortalBooking($row->item, $finance, $parts, $estimate);
                if ($estimate > PortalLimits::MAX_FILE_BYTES) {
                    $hints[] = self::hint(PortalHint::OVERSIZE_BOOKING, $finance, sprintf(
                        'hat %s und passt nicht ins Portal (höchstens %s je Datei).',
                        self::megabytes($estimate),
                        self::megabytes(PortalLimits::MAX_FILE_BYTES)
                    ));
                    // Eigene Datei. Auch die Aufstellung bleibt allein: Teilte sie sich Teil 1
                    // mit der Riesen-Buchung, ließe sich gerade sie nicht hochladen.
                    if ($current !== [] || $pdfFiles === []) {
                        $close();
                    }
                    $current[] = $booking;
                    $currentBytes += $estimate;
                    $close(true);
                    continue;
                }
                if ($current !== [] && $currentBytes + $estimate > $splitBytes) {
                    $close();
                }
                $current[] = $booking;
                $currentBytes += $estimate;
            }
        }
        if ($current !== [] || $pdfFiles === []) {
            $close();
        }

        if ($withoutAttachment !== []) {
            $hints[] = self::withoutAttachmentHint($withoutAttachment);
        }

        $files = [...$pdfFiles, ...$officeFiles];
        if (\count($files) > PortalLimits::MAX_FILES) {
            $message = sprintf(
                'Das Paket hat %d Dateien (%d PDF-%s, %d Office-%s) – das Portal nimmt laut Rückmeldung höchstens %d je Antrag.',
                \count($files),
                \count($pdfFiles),
                \count($pdfFiles) === 1 ? 'Datei' : 'Teile',
                \count($officeFiles),
                \count($officeFiles) === 1 ? 'Beleg' : 'Belege',
                PortalLimits::MAX_FILES
            );
            if ($officeFiles !== []) {
                $message .= ' Office-Belege lassen sich nicht einfügen: als PDF speichern und neu anhängen,'
                    . ' dann stehen sie im Sammel-PDF.';
            }
            if (\count($pdfFiles) > 1) {
                $message .= ' Die Belege füllen mehrere Teile zu je 10 MB: große Belege verkleinern,'
                    . ' etwa Scans mit geringerer Auflösung.';
            }
            array_unshift($hints, new PortalHint(PortalHint::TOO_MANY_FILES, $message));
        }

        return new PortalPackagePlan($files, $hints);
    }

    public static function megabytes(int $bytes): string
    {
        return number_format($bytes / (1024 * 1024), 1, ',', '.') . ' MB';
    }

    /** @return list<Attachment> Anhänge in Hochlade-Reihenfolge */
    private function attachmentsOf(Finance $finance): array
    {
        return $finance->attachments->sortBy('id')->values()->all();
    }

    private static function hint(string $code, Finance $finance, string $text): PortalHint
    {
        $number = (int) $finance->running_number;

        return new PortalHint($code, sprintf('Nr. %d %s', $number, $text), $number);
    }

    /**
     * Ein Hinweis für alle Buchungen ohne Beleg: einzeln aufgezählt wären es bei laufenden
     * Kosten schnell Dutzende Zeilen.
     *
     * @param non-empty-list<int> $numbers laufende Nummern
     */
    private static function withoutAttachmentHint(array $numbers): PortalHint
    {
        if (\count($numbers) === 1) {
            return new PortalHint(PortalHint::NO_ATTACHMENT, sprintf('Nr. %d hat keinen Beleg.', $numbers[0]), $numbers[0]);
        }
        sort($numbers);

        return new PortalHint(
            PortalHint::NO_ATTACHMENT,
            sprintf('%d Buchungen ohne Beleg: Nr. %s.', \count($numbers), implode(', ', $numbers))
        );
    }
}
