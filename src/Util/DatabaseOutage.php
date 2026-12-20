<?php

declare(strict_types=1);

namespace App\Util;

use Illuminate\Database\LostConnectionDetector;

/**
 * Hält den Beginn eines Datenbankausfalls über die einzelnen Worker-Läufe hinweg fest; jeder Lauf
 * ist ein eigener Prozess. Ein kurzer Ausfall (Neustart des db-Containers beim Deploy) wird von
 * den Warteschlangen-Befehlen nur als Warnung geloggt, ein anhaltender wieder als Fehler, damit
 * das Alerting anschlägt.
 */
final class DatabaseOutage
{
    /** So lange gilt ein Datenbankausfall als vorübergehend. */
    public const ERROR_AFTER_SECONDS = 300;

    public function __construct(private readonly string $markerPath)
    {
    }

    public static function causedBy(\Throwable $exception): bool
    {
        return (new LostConnectionDetector())->causedByLostConnection($exception);
    }

    /**
     * Sekunden seit Beginn des laufenden Ausfalls; beim ersten Fehlschlag wird der Beginn vermerkt.
     */
    public function seconds(): int
    {
        $startedAt = is_file($this->markerPath) ? (int) file_get_contents($this->markerPath) : 0;

        if ($startedAt <= 0) {
            $startedAt = time();
            @file_put_contents($this->markerPath, (string) $startedAt);
        }

        return max(0, time() - $startedAt);
    }

    public function isTransient(int $seconds): bool
    {
        return $seconds < self::ERROR_AFTER_SECONDS;
    }

    public function end(): void
    {
        if (is_file($this->markerPath)) {
            @unlink($this->markerPath);
        }
    }
}
