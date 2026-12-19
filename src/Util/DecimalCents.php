<?php

declare(strict_types=1);

namespace App\Util;

/**
 * Exakte Umrechnung zwischen Dezimal-Strings ("-12.05") und ganzen Cent, ohne Gleitkomma.
 * Mehr als zwei Nachkommastellen werden kaufmännisch gerundet (ab 5 auf).
 */
final class DecimalCents
{
    public static function parse(string $amount): int
    {
        if (preg_match('/^\s*([+-]?)(\d*)(?:\.(\d*))?\s*$/', $amount, $m) !== 1 || ($m[2] === '' && ($m[3] ?? '') === '')) {
            throw new \InvalidArgumentException('Kein Dezimalbetrag: ' . $amount);
        }
        $fraction = str_pad($m[3] ?? '', 3, '0');
        $cents = (int) ($m[2] === '' ? '0' : $m[2]) * 100 + (int) substr($fraction, 0, 2);
        if ((int) $fraction[2] >= 5) {
            $cents++;
        }

        return $m[1] === '-' ? -$cents : $cents;
    }

    /**
     * Prozentanteil in ganzen Cent, kaufmännisch gerundet: ab einem halben Cent weg von null
     * (auch bei negativen Beträgen, -1,50 € zu 50 % ergibt -0,75 €).
     */
    public static function share(int $cents, int $percent): int
    {
        $rounded = intdiv(abs($cents) * abs($percent) + 50, 100);

        return ($cents < 0) !== ($percent < 0) ? -$rounded : $rounded;
    }

    public static function format(int $cents): string
    {
        $abs = abs($cents);

        return ($cents < 0 ? '-' : '') . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
