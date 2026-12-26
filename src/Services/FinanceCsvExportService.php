<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Finance;
use Carbon\Carbon;

/**
 * Exportiert das Kassabuch eines Geschäftsjahres als CSV.
 *
 * Format wie beim Import: UTF-8 mit BOM und Semikolon als Trennzeichen, damit
 * Excel die Datei im deutschsprachigen Raum ohne Nachfrage korrekt öffnet.
 * Beträge mit Dezimalkomma, Datumsangaben als TT.MM.JJJJ.
 */
class FinanceCsvExportService
{
    public const DELIMITER = ';';

    /**
     * Kein Fluchtzeichen - geschrieben wird genau nach RFC 4180, wo allein das
     * verdoppelte Anführungszeichen zählt.
     *
     * PHPs Vorgabe ist der Rückwärtsschrägstrich, und der ist hier dieselbe
     * Eigenmächtigkeit wie auf der Lesesseite, die Lauf 71 aus
     * `BankStatementImportService` entfernt hat - nur in die andere Richtung:
     * Steht in einer Zelle ein Rückwärtsschrägstrich vor einem
     * Anführungszeichen (`Spende \" Verein`), schreibt `fputcsv()` das
     * Anführungszeichen unverdoppelt in die Datei. Ein Leser nach RFC 4180 -
     * seit Lauf 71 auch der eigene Import - hält es für das Ende des Feldes
     * und liest den Rest der Zelle als Nachspann.
     */
    private const ESCAPE = '';

    private const BOM = "\xEF\xBB\xBF";

    private const HEADER = [
        'Lfd. Nr.',
        'Rechnungsdatum',
        'Zahldatum',
        'Beschreibung',
        'Gruppe',
        'Art',
        'Betrag',
        'Konto',
        'Zahlungsart',
        'Storno zu',
        'Anhänge',
    ];

    /**
     * @param iterable<Finance> $finances
     */
    public function build(iterable $finances): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return self::BOM;
        }

        fputcsv($handle, self::HEADER, self::DELIMITER, '"', self::ESCAPE);

        foreach ($finances as $finance) {
            fputcsv($handle, $this->row($finance), self::DELIMITER, '"', self::ESCAPE);
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return self::BOM . $csv;
    }

    public function fileName(Carbon $start, Carbon $end): string
    {
        return sprintf('Kassabuch_%s_%s.csv', $start->format('Y-m-d'), $end->format('Y-m-d'));
    }

    /**
     * @return list<string>
     */
    private function row(Finance $finance): array
    {
        return [
            (string) $finance->running_number,
            $finance->invoice_date?->format('d.m.Y') ?? '',
            $finance->payment_date?->format('d.m.Y') ?? '',
            self::neutralizeFormula((string) $finance->description),
            self::neutralizeFormula(implode('; ', $finance->groupNames())),
            $finance->type === Finance::TYPE_INCOME ? 'Eingang' : 'Ausgang',
            $this->money((string) $finance->amount, $finance->type === Finance::TYPE_EXPENSE),
            self::neutralizeFormula((string) ($finance->financeAccount->name ?? '')),
            $finance->payment_method === Finance::PAYMENT_METHOD_CASH ? 'Bar' : 'Überweisung',
            $finance->reversalOf?->running_number === null
                ? ''
                : (string) $finance->reversalOf->running_number,
            (string) self::attachmentCount($finance),
        ];
    }

    /**
     * Zahl der Belege einer Buchung.
     *
     * Bevorzugt `withCount('attachments')`: `attachments.file_content` ist ein
     * BLOB, und die Beziehung zu laden holte für eine reine Zahl jeden Beleg des
     * Geschäftsjahres im Volltext. Ist nicht mitgezählt worden, wird gezählt -
     * einmal je Buchung, aber ohne den Inhalt anzufassen.
     */
    private static function attachmentCount(Finance $finance): int
    {
        $attributes = $finance->getAttributes();
        if (array_key_exists('attachments_count', $attributes)) {
            return (int) $attributes['attachments_count'];
        }

        return $finance->relationLoaded('attachments')
            ? $finance->attachments->count()
            : $finance->attachments()->count();
    }

    /**
     * Entschärft CSV-Formel-Injection: Tabellenkalkulationen werten eine Zelle als
     * Formel aus, sobald sie mit `=`, `+`, `-` oder `@` beginnt. Der Verwendungszweck
     * eines Bankauszugs ist Fremdtext, also kann dort `=HYPERLINK(...)` stehen. Das
     * vorangestellte Hochkomma macht die Zelle wieder zu Text, ohne den Inhalt zu
     * verändern. Nur Textspalten laufen hier durch - die Betragsspalte braucht ihr
     * führendes Minus, damit sie summierbar bleibt.
     */
    private static function neutralizeFormula(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        // Führende Steuerzeichen zählen mit: Excel überliest Tabulator und
        // Zeilenumbruch und wertet das erste sichtbare Zeichen aus.
        $firstVisible = ltrim($value, " \t\r\n");
        if ($firstVisible === '' || !in_array($firstVisible[0], ['=', '+', '-', '@'], true)) {
            return $value;
        }

        return "'" . $value;
    }

    /**
     * Betrag mit Dezimalkomma; Ausgänge tragen ein Minus, damit sich die Spalte
     * in einer Tabellenkalkulation direkt aufsummieren lässt.
     */
    private function money(string $amount, bool $isExpense): string
    {
        $value = (float) $amount;

        return number_format($isExpense ? -$value : $value, 2, ',', '');
    }
}
