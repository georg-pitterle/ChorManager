<?php

declare(strict_types=1);

namespace App\Util;

use App\Models\AppSetting;

/**
 * Die Betriebsart des Mailversands - gelesen aus `mailqueue_trigger_mode`.
 *
 * Drei Middlewares hängen daran (Warteschlange, Anmelde-Erinnerung,
 * Benachrichtigungs-Erinnerung) und lasen den Wert vorher jede für sich. Dabei
 * behandelte nur die Warteschlange einen leeren Eintrag wie einen fehlenden; die
 * beiden Erinnerungen lasen ihn als unbekannte Betriebsart und stellten ihre
 * Arbeit dauerhaft und lautlos ein. Über die Oberfläche kann der Wert nicht leer
 * werden - `AppSettingController` normalisiert ihn -, über einen direkten
 * Datenbankzugriff schon.
 */
final class MailQueueTriggerMode
{
    public const CRON = 'cron';
    public const HYBRID = 'hybrid';
    public const OPPORTUNISTIC = 'opportunistic';

    /**
     * Die eingestellte Betriebsart; ein fehlender oder leerer Eintrag bedeutet
     * `hybrid` - dieselbe Vorgabe, die auch die Einstellungsmaske anzeigt.
     */
    public static function current(): string
    {
        return self::fromRaw(AppSetting::text(AppSetting::KEY_MAILQUEUE_TRIGGER_MODE, self::HYBRID));
    }

    /**
     * Die Betriebsart aus einem Wert, der schon gelesen wurde.
     *
     * Gebraucht von `OpportunisticRunGate`: Die Wartezeit-Prüfung holt
     * Betriebsart und Merker in einer Abfrage, hat den Rohwert danach also
     * bereits in der Hand und darf ihn nicht ein zweites Mal holen. Die Regel
     * für den fehlenden und den leeren Eintrag bleibt dieselbe und bleibt an
     * dieser einen Stelle - sie ist schon einmal auseinandergelaufen, siehe den
     * Kommentar an der Klasse.
     */
    public static function fromRaw(?string $raw): string
    {
        $mode = trim((string) $raw);

        return $mode === '' ? self::HYBRID : $mode;
    }

    /**
     * Darf bei dieser Betriebsart im Anfrageweg nebenbei gearbeitet werden? Bei
     * reinem Cron-Betrieb nicht - dort erledigen die Kommandos in `bin/` die
     * Arbeit.
     */
    public static function allows(string $mode): bool
    {
        return in_array($mode, [self::HYBRID, self::OPPORTUNISTIC], true);
    }

    /**
     * Dasselbe für die eingestellte Betriebsart, also mit eigener Abfrage. Wer
     * den Wert schon gelesen hat, nimmt `allows(fromRaw(...))`.
     */
    public static function allowsOpportunisticWork(): bool
    {
        return self::allows(self::current());
    }
}
