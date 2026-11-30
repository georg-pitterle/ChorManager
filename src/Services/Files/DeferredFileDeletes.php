<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Services\BackupLock;

/**
 * Vorgemerkte Löschungen gespeicherter Dateien, solange ein Backup läuft.
 *
 * Ein Backup kopiert die Dateien vor dem Dump in den Pool (prepare) und danach
 * noch einmal alle, deren Zeile es dann noch gibt (finalize). Wird eine
 * Anhang-Zeile dazwischen gelöscht, kann sie schon im Dump stehen - ihre Datei
 * aber fehlte im Pool, und ein Restore brächte eine Zeile ohne Datei zurück.
 * Deshalb bleibt die Datei liegen und steht in dieser Liste; finalize() nimmt
 * sie mit in den Pool und löscht sie erst danach.
 *
 * Die Liste liegt im Backup-Verzeichnis neben der Sperrdatei. Ob ein Backup
 * läuft, verrät die Sperre selbst: Lässt sie sich nicht gemeinsam nehmen, hält
 * ein anderer Vorgang sie exklusiv.
 */
final class DeferredFileDeletes
{
    public const LIST_FILE = '.deferred-file-deletes';

    public function __construct(private readonly string $backupDir)
    {
    }

    public function backupRunning(): bool
    {
        $lockFile = $this->backupDir . '/' . BackupLock::LOCK_FILE;
        if (!is_file($lockFile)) {
            return false;
        }
        $handle = @fopen($lockFile, 'r');
        if ($handle === false) {
            return false;
        }
        try {
            if (!flock($handle, LOCK_SH | LOCK_NB)) {
                return true;
            }
            flock($handle, LOCK_UN);

            return false;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param list<string> $storagePaths
     */
    public function defer(array $storagePaths): void
    {
        $lines = '';
        foreach ($storagePaths as $path) {
            if (LocalFileStorage::isValidPath($path)) {
                $lines .= $path . "\n";
            }
        }
        if ($lines === '') {
            return;
        }

        $this->withList('ab', static function ($handle) use ($lines): void {
            if (fwrite($handle, $lines) !== strlen($lines)) {
                throw new \RuntimeException('Could not record deferred file deletes.');
            }
        });
    }

    /**
     * Liefert alle vorgemerkten Pfade und leert die Liste.
     *
     * @return list<string>
     */
    public function take(): array
    {
        if (!is_file($this->listFile())) {
            return [];
        }

        $paths = [];
        $this->withList('c+b', static function ($handle) use (&$paths): void {
            $content = stream_get_contents($handle);
            ftruncate($handle, 0);
            foreach (explode("\n", (string) $content) as $line) {
                $line = trim($line);
                if ($line !== '' && LocalFileStorage::isValidPath($line)) {
                    $paths[$line] = true;
                }
            }
        });

        return array_keys($paths);
    }

    /**
     * @param \Closure(resource): void $work
     */
    private function withList(string $mode, \Closure $work): void
    {
        if (!is_dir($this->backupDir)) {
            mkdir($this->backupDir, 0750, true);
        }
        $handle = fopen($this->listFile(), $mode);
        if ($handle === false) {
            throw new \RuntimeException('Could not open the deferred file delete list.');
        }
        try {
            flock($handle, LOCK_EX);
            $work($handle);
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }

    private function listFile(): string
    {
        return $this->backupDir . '/' . self::LIST_FILE;
    }
}
