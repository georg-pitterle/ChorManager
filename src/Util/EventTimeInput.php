<?php

declare(strict_types=1);

namespace App\Util;

use Carbon\CarbonImmutable;

/**
 * Liest Datum und Uhrzeit eines Termins aus dem Formular.
 *
 * Anlegen und Bearbeiten prüften dasselbe zweimal im Controller. Mit
 * mehrtägigen und ganztägigen Terminen wurden die Regeln mehr, deshalb stehen
 * sie hier an einer Stelle und ohne Datenbank prüfbar.
 */
final class EventTimeInput
{
    /**
     * Längste erlaubte Dauer in Kalendertagen. Eine Konzertreise passt hinein;
     * ein vertipptes Jahr im Enddatum (2207 statt 2027) nicht.
     */
    public const MAX_DAYS = 31;

    public static function parse(
        string $startDate,
        string $endDate,
        string $startTime,
        string $endTime,
        bool $allDay
    ): EventTimeWindow {
        $startDate = trim($startDate);
        $endDate = trim($endDate) === '' ? $startDate : trim($endDate);

        if ($startDate === '') {
            throw new InvalidEventTimeException(
                $allDay ? 'Datum ist ein Pflichtfeld.' : 'Datum, Startzeit und Endzeit sind Pflichtfelder.'
            );
        }
        if (!$allDay && (trim($startTime) === '' || trim($endTime) === '')) {
            throw new InvalidEventTimeException('Datum, Startzeit und Endzeit sind Pflichtfelder.');
        }

        $startDay = self::day($startDate);
        $endDay = self::day($endDate);

        if ($endDay->lessThan($startDay)) {
            throw new InvalidEventTimeException('Das Enddatum darf nicht vor dem Startdatum liegen.');
        }
        if ((int) $startDay->diffInDays($endDay) + 1 > self::MAX_DAYS) {
            throw new InvalidEventTimeException('Ein Termin darf höchstens ' . self::MAX_DAYS . ' Tage dauern.');
        }

        if ($allDay) {
            return new EventTimeWindow($startDay, $endDay->setTime(23, 59, 59), true);
        }

        $start = self::moment($startDate, $startTime);
        $end = self::moment($endDate, $endTime);
        if (!$end->greaterThan($start)) {
            throw new InvalidEventTimeException('Endzeit muss nach der Startzeit liegen.');
        }

        return new EventTimeWindow($start, $end, false);
    }

    private static function day(string $value): CarbonImmutable
    {
        return self::strict('Y-m-d', $value);
    }

    private static function moment(string $date, string $time): CarbonImmutable
    {
        return self::strict('Y-m-d H:i', $date . ' ' . trim($time));
    }

    /**
     * Liest nur, was genau im Format steht: `2027-02-30` würde sonst still zum
     * 2. März und `25:00` zum nächsten Morgen.
     */
    private static function strict(string $format, string $value): CarbonImmutable
    {
        $parsed = \DateTimeImmutable::createFromFormat('!' . $format, $value);
        if ($parsed === false || $parsed->format($format) !== $value) {
            throw new InvalidEventTimeException('Ungültiges Datum oder Zeitformat.');
        }

        return CarbonImmutable::instance($parsed);
    }
}
