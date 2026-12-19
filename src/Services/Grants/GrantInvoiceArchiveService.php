<?php

declare(strict_types=1);

namespace App\Services\Grants;

use App\Models\Attachment;
use App\Models\Finance;
use App\Util\DecimalCents;

/**
 * Packt die Rechnungen einer Förderübersicht oder Projektabrechnung in ein ZIP.
 *
 * Aufbau: ein Ordner je Postenzeile (`01 Chorleiterhonorar/`, nummeriert nach der Reihenfolge
 * der Ansicht), darin `<laufende Nummer>_<ursprünglicher Dateiname>`; gleiche Namen bekommen
 * `_2`, `_3` vor der Endung. Dazu `Aufstellung.csv` mit einer Zeile je Buchung, auch für
 * Buchungen ohne Anhang. Die Datei-Inhalte laufen über Temp-Dateien statt durch den Speicher.
 */
final class GrantInvoiceArchiveService
{
    public const CSV_NAME = 'Aufstellung.csv';
    private const BOM = "\xEF\xBB\xBF";
    private const MISSING_SUFFIX = ' (Datei fehlt)';

    public function __construct(
        private readonly GrantAttachmentFiles $files
    ) {
    }

    /**
     * Baut das ZIP in eine Temp-Datei und gibt deren Pfad zurück. Löschen muss der Aufrufer,
     * sobald die Datei ausgeliefert ist.
     *
     * @param list<GrantOverviewRow|GrantSettlementRow> $rows Postenzeilen in der Reihenfolge der Ansicht
     * @param bool $withShare Spalten „Anteil“ und „angerechnet“ (laufende Kosten, nicht bei Projekten)
     */
    public function build(array $rows, bool $withShare): string
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'grant-zip');
        if ($zipPath === false) {
            throw new \RuntimeException('Could not create temporary ZIP file.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::OVERWRITE) !== true) {
            @unlink($zipPath);
            throw new \RuntimeException('Could not open ZIP archive.');
        }

        $csv = fopen('php://temp', 'w+b');
        if ($csv === false) {
            @unlink($zipPath);
            throw new \RuntimeException('Could not open temporary CSV stream.');
        }
        /** @var list<string> $tempFiles */
        $tempFiles = [];
        $open = true;

        try {
            fwrite($csv, self::BOM);
            $this->writeCsvLine($csv, $withShare
                ? ['Posten', 'Laufende Nummer', 'Rechnungsdatum', 'Beschreibung', 'Betrag', 'Anteil', 'angerechnet', 'Dateien']
                : ['Posten', 'Laufende Nummer', 'Rechnungsdatum', 'Beschreibung', 'Betrag', 'Dateien']);

            foreach (array_values($rows) as $index => $row) {
                $itemName = (string) $row->item->name;
                $folder = sprintf('%02d %s', $index + 1, GrantAttachmentFiles::safeName($itemName, 'Posten'));
                $percent = $row instanceof GrantOverviewRow ? $row->sharePercent : 100;
                /** @var array<string, true> $usedNames */
                $usedNames = [];

                $finances = array_values($row->finances);
                $amounts = array_map(
                    static fn (Finance $finance): int => DecimalCents::parse((string) $finance->amount),
                    $finances
                );
                $credited = $row instanceof GrantOverviewRow
                    ? self::distribute($amounts, $percent, DecimalCents::parse($row->credited), $finances)
                    : $amounts;

                foreach ($finances as $position => $finance) {
                    $entries = [];
                    foreach ($this->attachmentsOf($finance) as $metadata) {
                        $fileName = GrantAttachmentFiles::safeName((string) $metadata->original_name, 'Datei');
                        $baseName = $finance->running_number . '_' . $fileName;
                        $entry = $folder . '/' . GrantAttachmentFiles::uniqueName($usedNames, $baseName);
                        $source = $this->files->copyToTemp($metadata, $tempFiles, 'grant.archive.attachment_missing');
                        if ($source === null) {
                            $entries[] = $entry . self::MISSING_SUFFIX;
                            continue;
                        }
                        $zip->addFile($source, $entry);
                        $entries[] = $entry;
                    }

                    $cents = $amounts[$position];
                    $line = [
                        self::textCell($itemName),
                        (string) $finance->running_number,
                        $finance->invoice_date?->format('d.m.Y') ?? '',
                        self::textCell((string) $finance->description),
                        self::germanAmount($cents),
                    ];
                    if ($withShare) {
                        $line[] = (string) $percent;
                        $line[] = self::germanAmount($credited[$position]);
                    }
                    $line[] = implode(', ', $entries);
                    $this->writeCsvLine($csv, $line);
                }
            }

            rewind($csv);
            $zip->addFromString(self::CSV_NAME, (string) stream_get_contents($csv));
            $closed = $zip->close();
            $open = false;
            if (!$closed) {
                throw new \RuntimeException('Could not write ZIP archive.');
            }
        } catch (\Throwable $exception) {
            if ($open) {
                // Verwerfen statt schreiben: ohne unchangeAll() schriebe close() das halbe Archiv.
                $zip->unchangeAll();
                @$zip->close();
            }
            @unlink($zipPath);
            throw $exception;
        } finally {
            fclose($csv);
            foreach ($tempFiles as $tempFile) {
                @unlink($tempFile);
            }
        }

        return $zipPath;
    }

    /**
     * Anhänge der Buchung in Hochlade-Reihenfolge (nur Metadaten).
     *
     * @return list<Attachment>
     */
    private function attachmentsOf(Finance $finance): array
    {
        return $finance->attachments->sortBy('id')->values()->all();
    }

    /**
     * Verteilt den angerechneten Betrag der Postenzeile (dort einmal kaufmännisch gerundet) so
     * auf ihre Buchungen, dass die Summe der CSV-Zeilen genau der Zeile der Übersicht entspricht:
     * jede Buchung bekommt ihren abgerundeten Anteil, die fehlenden Cent gehen an die größten
     * Reste (bei Gleichstand an die kleinere laufende Nummer).
     *
     * @param list<int> $amounts Beträge der Buchungen in Cent
     * @param list<Finance> $finances dieselben Buchungen, für die Reihenfolge bei Gleichstand
     * @return list<int>
     */
    private static function distribute(array $amounts, int $percent, int $target, array $finances): array
    {
        $result = [];
        $remainders = [];
        foreach ($amounts as $position => $cents) {
            $scaled = $cents * $percent;
            $floor = intdiv($scaled, 100);
            if ($scaled % 100 < 0) {
                $floor--;
            }
            $result[$position] = $floor;
            $remainders[$position] = $scaled - $floor * 100;
        }

        $order = array_keys($amounts);
        usort($order, static fn (int $a, int $b): int => [$remainders[$b], (int) $finances[$a]->running_number, $a]
            <=> [$remainders[$a], (int) $finances[$b]->running_number, $b]);
        $missing = $target - array_sum($result);
        for ($i = 0; $i < $missing && $i < count($order); $i++) {
            $result[$order[$i]]++;
        }

        return $result;
    }

    /**
     * Freitext darf in der Tabellenkalkulation keine Formel starten (CSV-Injection): ein
     * führendes `=`, `+`, `-`, `@`, Tabulator oder Wagenrücklauf bekommt ein Hochkomma davor.
     */
    private static function textCell(string $value): string
    {
        $start = ltrim($value, ' ');

        return $start !== '' && str_contains("=+-@\t\r", $start[0]) ? "'" . $value : $value;
    }

    private static function germanAmount(int $cents): string
    {
        return str_replace('.', ',', DecimalCents::format($cents));
    }

    /**
     * @param resource $stream
     * @param list<string> $fields
     */
    private function writeCsvLine($stream, array $fields): void
    {
        fputcsv($stream, $fields, ';', '"', '');
    }
}
