<?php

declare(strict_types=1);

namespace App\Util;

use DateTimeInterface;

/**
 * Die Zeitangabe eines Termins als Text - eintägig, mehrtägig, ganztägig.
 *
 * Rein rechnend und ohne Abhängigkeiten, damit auch das Termin-Modell sie
 * nutzen darf (`Event::$time_label`); Modelle rufen keine Dienste.
 * Die Wochentage stehen hier fest statt über die Locale des Servers: Ein
 * Container ohne deutsche Locale lieferte sonst stillschweigend "Thu".
 */
final class EventTimeLabel
{
    private const WEEKDAYS = [1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So'];

    public static function weekday(DateTimeInterface $date): string
    {
        return self::WEEKDAYS[(int) $date->format('N')];
    }

    /**
     * Die Zeitangabe nach dem Datum: "18:00–21:00 Uhr", "ganztägig",
     * "18:00 Uhr – So 14.03. 14:00 Uhr" oder "ganztägig bis So 14.03.".
     * Liegt das Ende in einem anderen Jahr, trägt es die Jahreszahl.
     */
    public static function time(DateTimeInterface $start, DateTimeInterface $end, bool $allDay): string
    {
        if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
            return $allDay ? 'ganztägig' : $start->format('H:i') . '–' . $end->format('H:i') . ' Uhr';
        }

        $endDay = self::weekday($end) . ' '
            . $end->format($start->format('Y') === $end->format('Y') ? 'd.m.' : 'd.m.Y');

        return $allDay
            ? 'ganztägig bis ' . $endDay
            : $start->format('H:i') . ' Uhr – ' . $endDay . ' ' . $end->format('H:i') . ' Uhr';
    }

    /**
     * Wochentag und Datum vor der Zeitangabe: "Sa 13.03.2027, 18:00–21:00 Uhr".
     */
    public static function when(DateTimeInterface $start, DateTimeInterface $end, bool $allDay): string
    {
        return self::weekday($start) . ' ' . $start->format('d.m.Y') . ', ' . self::time($start, $end, $allDay);
    }
}
