<?php

declare(strict_types=1);

namespace App\Util;

use InvalidArgumentException;

/**
 * Dauer eines Lieds oder Programmpunkts.
 *
 * Gespeichert wird in Sekunden. Eingegeben wird als Minuten:Sekunden ("3:30")
 * oder als ganze Minuten ("4"); eine leere Eingabe heißt "nicht angegeben".
 */
final class DurationFormat
{
    /** Knapp unter zehn Stunden - mehr dauert kein Programmpunkt. */
    public const MAX_SECONDS = 35999;

    public const NOT_GIVEN = 'nicht angegeben';

    public const INVALID_MESSAGE = 'Dauer bitte als Minuten:Sekunden angeben, z. B. 3:30.';

    public static function parse(string $input): ?int
    {
        $value = trim($input);
        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d{1,3})(?::([0-5]\d))?$/', $value, $matches) !== 1) {
            throw new InvalidArgumentException(self::INVALID_MESSAGE);
        }

        $seconds = (int) $matches[1] * 60 + (int) ($matches[2] ?? 0);
        if ($seconds > self::MAX_SECONDS) {
            throw new InvalidArgumentException(self::INVALID_MESSAGE);
        }

        return $seconds;
    }

    public static function format(?int $seconds): string
    {
        if ($seconds === null) {
            return self::NOT_GIVEN;
        }

        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /**
     * Dauer zum Lesen, immer mit Einheit: "15 min", "3:30 min". Ohne Einheit läse
     * sich "15:00" neben einer Beginnzeit wie eine Uhrzeit.
     */
    public static function label(?int $seconds): string
    {
        if ($seconds === null) {
            return self::NOT_GIVEN;
        }

        return ($seconds % 60 === 0 ? (string) intdiv($seconds, 60) : self::format($seconds)) . ' min';
    }

    /** Gesamtdauer: unter einer Stunde in Minuten, sonst als Stunden:Minuten. */
    public static function total(int $seconds): string
    {
        $minutes = intdiv($seconds + 30, 60);
        if ($minutes < 60) {
            return $minutes . ' min';
        }

        return sprintf('%d:%02d h', intdiv($minutes, 60), $minutes % 60);
    }
}
