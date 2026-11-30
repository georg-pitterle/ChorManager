<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Attachment;
use App\Services\Files\DeferredFileDeletes;
use App\Services\Files\FileStorage;
use App\Services\Files\LocalFileStorage;
use App\Util\EnvHelper;

/**
 * Die eine Stelle, die weiß, wo der Inhalt eines Anhangs liegt.
 *
 * `local`: im Speicher der Dateiablage (FILES_STORAGE_PATH) unter dem Pfad aus
 * `attachments.storage_path`. So gehört der Anhang über den Datei-Pool zum
 * Backup und liegt dort nur einmal, egal wie viele Backups es gibt.
 * `database`: Altbestand in `attachments.file_content` - nur noch gelesen, bis
 * `bin/move_attachments_to_disk.php` ihn umzieht. Neue Anhänge landen nie dort.
 */
final class AttachmentStore
{
    public function __construct(
        private readonly FileStorage $disk,
        private readonly ?DeferredFileDeletes $deferred = null
    ) {
    }

    /**
     * Für Stellen, die ihre Dienste ohne Container bauen (`new ...Service()`).
     * Liest dieselben Verzeichnisse wie `settings['files']['storage_path']` und
     * `settings['backup']['dir']`.
     */
    public static function fromEnvironment(): self
    {
        $root = dirname(__DIR__, 2);

        return new self(
            new LocalFileStorage(EnvHelper::read('FILES_STORAGE_PATH', $root . '/var/files')),
            new DeferredFileDeletes(EnvHelper::read('BACKUP_DIR', $root . '/var/backups'))
        );
    }

    /**
     * Legt die Datei unter einem neuen Zufallspfad ab. Die Quelle bleibt liegen.
     *
     * @return array{storage_path: string, sha256: string, size: int}
     */
    public function store(string $sourcePath): array
    {
        $sha256 = hash_file('sha256', $sourcePath);
        $size = filesize($sourcePath);
        if ($sha256 === false || $size === false) {
            throw new \RuntimeException('Attachment source is not readable.');
        }

        return [
            'storage_path' => $this->disk->put($sourcePath),
            'sha256' => $sha256,
            'size' => $size,
        ];
    }

    public function size(Attachment $attachment): int
    {
        if ($this->isDatabase($attachment)) {
            return strlen((string) $attachment->file_content);
        }

        return $this->onDisk($attachment, fn (string $path): int => $this->disk->size($path));
    }

    /**
     * @return resource
     */
    public function readStream(Attachment $attachment)
    {
        if ($this->isDatabase($attachment)) {
            $stream = fopen('php://temp', 'w+b');
            if ($stream === false) {
                throw new \RuntimeException('Could not open temporary stream.');
            }
            fwrite($stream, (string) $attachment->file_content);
            rewind($stream);

            return $stream;
        }

        return $this->onDisk($attachment, fn (string $path) => $this->disk->readStream($path));
    }

    /**
     * Prüfsumme des gespeicherten Inhalts, ohne ihn ganz in den Speicher zu
     * laden - für die Gegenprobe nach dem Ablegen.
     */
    public function sha256(Attachment $attachment): string
    {
        if ($this->isDatabase($attachment)) {
            return hash('sha256', (string) $attachment->file_content);
        }

        return $this->onDisk($attachment, function (string $path): string {
            $local = $this->disk->localPath($path);
            if ($local !== null) {
                $hash = @hash_file('sha256', $local);
                if ($hash !== false) {
                    return $hash;
                }
            }

            $context = hash_init('sha256');
            $stream = $this->disk->readStream($path);
            try {
                hash_update_stream($context, $stream);
            } finally {
                fclose($stream);
            }

            return hash_final($context);
        });
    }

    /**
     * Führt einen Zugriff auf die Platte aus. Verschwindet die Datei zwischen
     * Prüfung und Zugriff (gleichzeitig gelöscht), ist das dieselbe Lage wie
     * eine fehlende Datei - und endet als AttachmentContentMissingException
     * (404) statt als allgemeiner Fehler (500).
     *
     * @template TResult
     * @param \Closure(string): TResult $access
     * @return TResult
     */
    private function onDisk(Attachment $attachment, \Closure $access): mixed
    {
        $path = $this->existingPath($attachment);
        try {
            return $access($path);
        } catch (\RuntimeException $exception) {
            if (!$this->disk->exists($path)) {
                throw new AttachmentContentMissingException((int) $attachment->id);
            }
            throw $exception;
        }
    }

    /**
     * Ganzer Inhalt als Zeichenkette - nur wo es nicht anders geht (Mail-Anhang).
     */
    public function read(Attachment $attachment): string
    {
        if ($this->isDatabase($attachment)) {
            return (string) $attachment->file_content;
        }

        return $this->onDisk($attachment, fn (string $path): string => $this->disk->read($path));
    }

    /**
     * Entfernt die Datei eines Anhangs auf der Platte. Idempotent; für
     * `database`-Zeilen gibt es nichts zu tun.
     */
    public function deleteFile(?string $driver, ?string $storagePath): void
    {
        if ($driver !== Attachment::DRIVER_LOCAL || $storagePath === null || $storagePath === '') {
            return;
        }

        $this->disk->delete($storagePath);
    }

    /**
     * Dateien gelöschter Anhänge entfernen. Läuft gerade ein Backup, kann ihre
     * Zeile schon im Dump stehen: Dann bleiben sie liegen und werden
     * vorgemerkt; das Backup nimmt sie in den Pool und löscht sie danach
     * (DeferredFileDeletes, FileBackupService::finalize()).
     *
     * @param list<array{0: string, 1: ?string}> $files je [storage_driver, storage_path]
     */
    public function deleteFiles(array $files): void
    {
        $paths = [];
        foreach ($files as [$driver, $path]) {
            if ($driver === Attachment::DRIVER_LOCAL && $path !== null && $path !== '') {
                $paths[] = $path;
            }
        }
        if ($paths === []) {
            return;
        }

        if ($this->deferred !== null && $this->deferred->backupRunning()) {
            $this->deferred->defer($paths);

            return;
        }

        foreach ($paths as $path) {
            $this->disk->delete($path);
        }
    }

    private function isDatabase(Attachment $attachment): bool
    {
        // Jede Zeile trägt die Spalte (Vorgabe `database`, auch nach dem
        // Restore eines alten Dumps). Fehlt sie im Modell, wurde es ohne sie
        // geladen - als Altbestand behandelt, ginge der Anhang leer hinaus.
        if (!array_key_exists('storage_driver', $attachment->getAttributes())) {
            throw new \LogicException('Attachment was loaded without storage_driver.');
        }
        $driver = (string) $attachment->storage_driver;
        if ($driver === Attachment::DRIVER_DATABASE) {
            return true;
        }
        if ($driver !== Attachment::DRIVER_LOCAL) {
            // Ein unbekannter Treiber ist ein Fehler, kein Altbestand - still
            // auf die Datenbank auszuweichen, meldete einen vorhandenen Anhang
            // als leer.
            throw new \RuntimeException('Unknown attachment storage driver: ' . $driver);
        }

        return false;
    }

    private function existingPath(Attachment $attachment): string
    {
        $path = (string) $attachment->storage_path;
        if (!LocalFileStorage::isValidPath($path) || !$this->disk->exists($path)) {
            throw new AttachmentContentMissingException((int) $attachment->id);
        }

        return $path;
    }
}
