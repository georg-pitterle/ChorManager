<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Services\BackupLock;
use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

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
 *
 * Im Zweifel gilt: Backup läuft. Die beiden Richtungen kosten nicht dasselbe -
 * eine zu Unrecht liegengebliebene Datei kostet Platz und findet der
 * Aufräumlauf (`purge_file_trash.php --orphans`), eine zu Unrecht gelöschte ist
 * weg, und bemerkt wird das erst bei einem Restore, der die Zeile ohne ihre
 * Datei zurückbringt.
 */
final class DeferredFileDeletes
{
    public const LIST_FILE = '.deferred-file-deletes';

    /** @var Closure(string): (resource|false) */
    private Closure $lockOpener;

    /**
     * `$lockOpener` ist auswechselbar, damit die eine Antwort, die sich sonst
     * nicht herbeiführen lässt, prüfbar bleibt: eine vorhandene, aber nicht
     * lesbare Sperrdatei. Dieselbe Richtung wie die auswechselbare Uhr in
     * RateLimiterService.
     *
     * @param (Closure(string): (resource|false))|null $lockOpener
     */
    public function __construct(
        private readonly string $backupDir,
        private readonly LoggerInterface $logger = new NullLogger(),
        ?Closure $lockOpener = null
    ) {
        $this->lockOpener = $lockOpener ?? static fn (string $lockFile) => @fopen($lockFile, 'r');
    }

    public function backupRunning(): bool
    {
        $lockFile = $this->backupDir . '/' . BackupLock::LOCK_FILE;
        if (!is_file($lockFile)) {
            return false;
        }
        $handle = ($this->lockOpener)($lockFile);
        if ($handle === false) {
            // Die Sperre ist da, sagt aber nichts: Nicht lesbar heißt nicht
            // "kein Backup". Wer hier auf "läuft nicht" ausweicht, löscht die
            // Datei genau in der Lage, für die es diese Liste gibt - und zwar
            // still. Darum gilt sie als belegt, mit einer Zeile im Protokoll:
            // Ein unlesbares Backup-Verzeichnis ist nichts, was dauerhaft so
            // bleiben darf.
            $this->logger->warning('Backup lock file is present but unreadable.', [
                'event' => 'backup.lock.unreadable',
                'backup_dir' => $this->backupDir,
            ]);

            return true;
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

        // Vormerken ist nach Kräften, nicht um jeden Preis: Gelöscht wird nach
        // dem Commit der Zeile (EntityAttachmentService über den
        // Transaktionsmanager, FileBackupService::finalize() im Fehlerfall).
        // Eine Ausnahme von hier käme also, wenn die Löschung schon
        // geschrieben ist - sie machte aus einer stillen Lücke eine
        // Fehlerseite und verdeckte in finalize() die eigentliche Ursache. Die
        // Datei bleibt in beiden Fällen liegen; das ist die Richtung, die
        // zählt, und der Aufräumlauf findet sie.
        try {
            $this->withList('ab', static function ($handle) use ($lines): void {
                if (fwrite($handle, $lines) !== strlen($lines)) {
                    throw new \RuntimeException('Could not record deferred file deletes.');
                }
            });
        } catch (\RuntimeException $exception) {
            $this->logger->error('Could not record deferred file deletes.', [
                'event' => 'backup.files.defer_failed',
                'backup_dir' => $this->backupDir,
                'count' => substr_count($lines, "\n"),
                'exception' => $exception,
            ]);
        }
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
     * Scheitert etwas davon, wirft die Methode - der Aufrufer entscheidet dann,
     * ob das ein Fehler ist (take() im Backup) oder eine Protokollzeile
     * (defer()). Die PHP-Warnung ist dabei unterdrückt: Behandelt ist der
     * Fehlschlag auf jedem der beiden Wege, und eine zweite Meldung daneben
     * sagt nichts mehr.
     *
     * @param \Closure(resource): void $work
     */
    private function withList(string $mode, \Closure $work): void
    {
        if (!is_dir($this->backupDir)) {
            @mkdir($this->backupDir, 0750, true);
        }
        $handle = @fopen($this->listFile(), $mode);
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
