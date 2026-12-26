<?php

declare(strict_types=1);

namespace App\Util;

use App\Models\AppSetting;
use Carbon\Carbon;
use Closure;

/**
 * Die Wartezeit für Arbeit, die nebenbei im Anfrageweg erledigt wird.
 *
 * Drei Middlewares hängen daran - Mailwarteschlange, Anmelde-Erinnerung,
 * Benachrichtigungs-Erinnerung - und schrieben dieselben vier Schritte je einmal
 * aus: Betriebsart prüfen, letzten Lauf lesen, Wartezeit vergleichen, Merker
 * schreiben. Drei Abschriften derselben Regel heißen drei Stellen, an denen eine
 * Korrektur vergessen werden kann; hier steht sie einmal.
 */
final class OpportunisticRunGate
{
    /**
     * Meldet, ob dieser Aufruf die Arbeit übernehmen darf, und verbucht sie
     * gleich mit.
     *
     * Der Merker wird bewusst **vor** der Arbeit gesetzt und nicht danach:
     * Bricht der Lauf ab, wartet die nächste Anfrage die volle Wartezeit, statt
     * es sofort wieder zu versuchen und jede folgende Anfrage mit demselben
     * Fehler zu belasten.
     *
     * Fehler werden nicht abgefangen - eine nicht erreichbare Datenbank gehört
     * in die Behandlung der aufrufenden Middleware, die allein weiß, ob sie den
     * Ausfall als erwartbares Rauschen oder als Fehler protokolliert.
     *
     * Betriebsart und Merker kommen in **einer** Abfrage, und `$extraKeys`
     * nimmt mit, was die aufrufende Arbeit sonst noch braucht. Vorher las jede
     * Angabe für sich: Weil drei Middlewares global hängen, standen nach jeder
     * Antwort sieben SELECTs auf `app_settings` - drei davon auf dieselbe Zeile
     * `mailqueue_trigger_mode`. Jetzt ist es eine Abfrage je Arbeit
     * (OpportunisticRunGateQueryCountFeatureTest misst das).
     *
     * Der Mindestabstand darf eine Funktion sein, weil er bei der
     * Mailwarteschlange selbst in den Einstellungen steht: Dort folgt er der
     * eingestellten Obergrenze an Läufen pro Minute, und die kommt aus genau
     * dieser Abfrage. Als feste Zahl wäre sie vorher einzeln zu lesen gewesen -
     * also wieder eine Abfrage mehr, und damit das, was hier wegfällt. Die
     * beiden Erinnerungen geben ihre Stunde weiterhin als Zahl.
     *
     * @param string $markerKey Schlüssel in `app_settings`, unter dem der
     *        Zeitpunkt des letzten Laufs steht.
     * @param int|(Closure(array<string, string>): int) $minimumInterval
     *        Mindestabstand zweier Läufe in Sekunden - fest oder aus den
     *        gelesenen Werten bestimmt.
     * @param list<string> $extraKeys Weitere Schlüssel, die derselbe Aufruf
     *        braucht; sie kommen in `$readValues` zurück.
     * @param array<string, string>|null $readValues Die gelesenen Werte; leerer und
     *        fehlender Eintrag fehlen darin (siehe `AppSetting::texts()`).
     * @param-out array<string, string> $readValues
     */
    public static function tryClaim(
        string $markerKey,
        int|Closure $minimumInterval,
        array $extraKeys = [],
        ?array &$readValues = null
    ): bool {
        $readValues = AppSetting::texts([
            AppSetting::KEY_MAILQUEUE_TRIGGER_MODE,
            $markerKey,
            ...$extraKeys,
        ]);

        $mode = MailQueueTriggerMode::fromRaw($readValues[AppSetting::KEY_MAILQUEUE_TRIGGER_MODE] ?? null);
        if (!MailQueueTriggerMode::allows($mode)) {
            return false;
        }

        $minimumIntervalSeconds = $minimumInterval instanceof Closure
            ? $minimumInterval($readValues)
            : $minimumInterval;

        if (!self::isDue($readValues[$markerKey] ?? null, $minimumIntervalSeconds)) {
            return false;
        }

        AppSetting::putText($markerKey, Carbon::now()->format('Y-m-d H:i:s'));

        return true;
    }

    /**
     * Ein fehlender oder leerer Merker bedeutet "noch nie gelaufen". Leer kann er
     * über die Oberfläche nicht werden, über einen direkten Datenbankzugriff
     * schon - und als unlesbare Zeitangabe gelesen bliebe die Arbeit dauerhaft
     * und lautlos stehen.
     *
     * Der Wert kommt übergeben statt selbst gelesen: Er steckt in derselben
     * Abfrage wie die Betriebsart.
     */
    private static function isDue(?string $lastRunRaw, int $minimumIntervalSeconds): bool
    {
        if ($lastRunRaw === null || trim($lastRunRaw) === '') {
            return true;
        }

        return !Carbon::parse($lastRunRaw)
            ->addSeconds($minimumIntervalSeconds)
            ->isFuture();
    }
}
