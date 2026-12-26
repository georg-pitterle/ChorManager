<?php

declare(strict_types=1);

namespace App\Logging;

use App\Models\AppSetting;
use Monolog\Level;

/**
 * Liest das Log-Level und den SQL-Schalter aus den Anwendungseinstellungen.
 *
 * Der Lesezugriff steckt bewusst in einer Closure, die erst beim ersten Bedarf
 * aufgerufen wird: Der Logger wird dadurch nicht von der Datenbank abhängig und
 * bleibt funktionsfähig, wenn diese gerade nicht erreichbar ist.
 */
final class LogLevelResolver
{
    /** @var array<string, string>|null */
    private ?array $cache = null;

    /**
     * @param \Closure(): array<string, string> $reader
     */
    public function __construct(
        private readonly \Closure $reader,
        private readonly string $fallbackLevel = 'INFO'
    ) {
    }

    public function level(): Level
    {
        $name = $this->settings()[AppSetting::KEY_LOG_LEVEL] ?? $this->fallbackLevel;

        return self::toLevel($name) ?? self::toLevel($this->fallbackLevel) ?? Level::Info;
    }

    public function isDbWriteLoggingEnabled(): bool
    {
        return ($this->settings()[AppSetting::KEY_LOG_DB_WRITES] ?? '0') === '1';
    }

    public function reset(): void
    {
        $this->cache = null;
    }

    /**
     * @return array<string, string>
     */
    private function settings(): array
    {
        if ($this->cache === null) {
            try {
                $this->cache = ($this->reader)();
            } catch (\Throwable) {
                // Ohne Einstellungen greift der Rückfallwert. Ein Fehler beim Lesen
                // darf das Logging nie zum Erliegen bringen.
                $this->cache = [];
            }
        }

        return $this->cache;
    }

    public static function toLevel(string $name): ?Level
    {
        $name = strtoupper(trim($name));
        foreach (Level::cases() as $level) {
            if ($level->getName() === $name) {
                return $level;
            }
        }

        return null;
    }
}
