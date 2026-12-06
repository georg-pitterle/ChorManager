<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AppSetting;

/**
 * Die Text-Einstellungen einer Anfrage, einmal gelesen.
 *
 * Zwei Stellen brauchen sie bei fast jedem Seitenaufruf, und sie lasen sie
 * getrennt: Die AuthMiddleware holte `session_valid_after` mit einer eigenen
 * Abfrage, kurz darauf holte die Twig-Global `app_settings` die ganze Tabelle
 * noch einmal. Zwei Zugriffe auf `app_settings` je gerenderter Seite, wo einer
 * reicht - die Tabelle hat 24 Zeilen und rund 100 Byte Text, der Rundlauf zur
 * Datenbank kostet mehr als ihr Inhalt.
 *
 * Gehalten wird der Stand an der Instanz, nicht statisch. Der Container baut
 * diese Klasse je Anfrage genau einmal, der Wirkungsbereich ist damit die
 * Anfrage - und kein Zustand überlebt in den nächsten Test im selben
 * PHPUnit-Prozess, was bei statischen Feldern die bekannte Falle ist
 * (siehe `/test-runs`).
 *
 * **Ein Schnappschuss, kein Durchgriff.** Gelesen wird beim ersten Zugriff;
 * danach steht der Stand fest, bis `forget()` ihn verwirft. Wer in derselben
 * Anfrage schreibt und danach wieder liest, ruft deshalb `forget()`.
 *
 * **Nicht hierher gehören freshnesskritische Leser.** `AppSetting::text()`
 * bleibt ohne Zwischenspeicher, und das muss es: `OpportunisticRunGate`
 * entscheidet an seinem Merker, ob diese Anfrage die nebenbei erledigte Arbeit
 * übernimmt, und liest ihn erst hinter der Antwort - lange nachdem ein
 * Schnappschuss entstanden wäre. Aus einem Schnappschuss gelesen hielten sich
 * zwei gleichzeitige Anfragen beide für zuständig, und genau das verhindert der
 * Merker. Dasselbe gilt für jeden anderen Wert, den eine andere Anfrage
 * zwischenzeitlich ändern kann.
 *
 * So entschieden in der Nacharbeit zu Review-Lauf 96 (Antwort 3B).
 */
class AppSettingsProvider
{
    /** @var array<string, string>|null */
    private ?array $textSettings = null;

    /**
     * Alle Text-Einstellungen als `setting_key => setting_value`, ohne das Logo
     * (siehe `AppSetting::textSettings()`).
     *
     * Ein Fehlschlag wird nicht festgehalten: Steht die Datenbank kurz nicht
     * zur Verfügung, bleibt der Stand leer und der nächste Zugriff versucht es
     * erneut.
     *
     * @return array<string, string>
     */
    public function all(): array
    {
        return $this->textSettings ??= AppSetting::textSettings();
    }

    /**
     * Eine einzelne Einstellung - mit derselben Bedeutung wie
     * `AppSetting::text()`: Eine fehlende Zeile und ein leerer Wert ergeben
     * beide den Ersatzwert.
     */
    public function text(string $key, ?string $default = null): ?string
    {
        $value = $this->all()[$key] ?? '';

        return $value === '' ? $default : $value;
    }

    /**
     * Verwirft den Stand; der nächste Zugriff liest erneut.
     */
    public function forget(): void
    {
        $this->textSettings = null;
    }
}
