<?php

declare(strict_types=1);

namespace App\Services\Files;

use Illuminate\Database\Capsule\Manager as DB;
use Psr\Log\LoggerInterface;

/**
 * Inkrementelle Dateisicherung für BackupService.
 *
 * Pool: `<backupDir>/files/<storage_path>`, dasselbe Pfadschema wie die Ablage.
 * Manifest: `<backupDir>/<backupId>.files.json` mit Treiber, Pfad, Größe und
 * sha256 jeder gesicherten Datei.
 *
 * Reihenfolge beim Sichern: erst alles Vorhandene in den Pool (prepare), dann
 * der Dump, dann Nachzügler (finalize). Das Manifest ist die Vereinigung beider
 * Stände - so fehlt keine Datei, auf die der Dump zeigt, auch wenn zwischen
 * den Schritten hochgeladen oder gelöscht wurde.
 */
final class FileBackupService implements FileBackupInterface
{
    /**
     * Herkunft je Pfad aus dem letzten currentEntries() - nur fürs Protokoll,
     * nie im Manifest.
     *
     * @var array<string, array<string, int|string>>
     */
    private array $origins = [];

    public function __construct(
        private readonly LocalFileStorage $storage,
        private readonly LoggerInterface $logger
    ) {
    }

    public function prepare(string $backupDir): array
    {
        // Vorlauf vor dem Dump: fehlende Dateien meldet erst finalize(), das sie
        // auch zählt - sonst stünde jede zweimal im Protokoll.
        return $this->copyAll($this->pool($backupDir), $this->currentEntries(), false)['entries'];
    }

    public function finalize(string $backupDir, string $backupId, array $prepared): ?array
    {
        // Während des Dumps gelöschte Anhänge: Ihre Zeile kann im Dump stehen,
        // also gehört die Datei in den Pool - gelöscht wird sie erst danach.
        $deferred = new DeferredFileDeletes($backupDir, $this->logger);
        $deferredPaths = $deferred->take();
        $current = $this->currentEntries();
        foreach ($deferredPaths as $deferredPath) {
            if (!isset($current[$deferredPath]) && $this->storage->exists($deferredPath)) {
                $current[$deferredPath] = [
                    'storage_driver' => $this->storage->name(),
                    'storage_path' => $deferredPath,
                    'size' => $this->storage->size($deferredPath),
                    'sha256' => $this->checksumOf($deferredPath),
                ];
                $this->origins[$deferredPath] = ['origin' => 'deferred_delete'];
            }
        }

        try {
            $result = $this->copyAll($this->pool($backupDir), $current);
            $entries = $prepared + $result['entries'];
            if ($entries === [] && $result['missing'] === 0) {
                return null;
            }

            ksort($entries);
            $manifest = [
                'version' => 1,
                'backup_id' => $backupId,
                'files' => array_values($entries),
            ];
            $path = $this->manifestPath($backupDir, $backupId);
            if (file_put_contents($path, (string) json_encode($manifest, JSON_PRETTY_PRINT)) === false) {
                throw new \RuntimeException('Could not write file manifest.');
            }
        } catch (\Throwable $exception) {
            // Ohne Manifest steckt die Datei in keinem Backup: wieder vormerken.
            $deferred->defer($deferredPaths);
            throw $exception;
        }

        foreach ($deferredPaths as $deferredPath) {
            $this->storage->delete($deferredPath);
        }

        return [
            'count' => count($entries),
            'bytes' => array_sum(array_column($entries, 'size')),
            'missing' => $result['missing'],
        ];
    }

    public function verify(string $backupDir, string $backupId): void
    {
        $pool = $this->pool($backupDir);
        foreach ($this->manifestEntries($backupDir, $backupId) as $entry) {
            $path = $entry['storage_path'];
            $local = $pool->exists($path) ? $pool->localPath($path) : null;
            if ($local === null || !hash_equals($entry['sha256'], (string) hash_file('sha256', $local))) {
                $this->logger->error('File backup is incomplete or damaged.', [
                    'event' => 'backup.files.verify_failed',
                    'backup_id' => $backupId,
                    'storage_path' => $path,
                ]);
                throw new \RuntimeException('File backup is incomplete or damaged: ' . $backupId);
            }
        }
    }

    public function restore(string $backupDir, string $backupId): int
    {
        $pool = $this->pool($backupDir);
        $restored = 0;
        foreach ($this->manifestEntries($backupDir, $backupId) as $entry) {
            $path = $entry['storage_path'];
            if ($this->storage->exists($path) && $this->storage->size($path) === $entry['size']) {
                continue;
            }
            $stream = $pool->readStream($path);
            try {
                $this->storage->writeAt($path, $stream);
            } finally {
                fclose($stream);
            }
            $restored++;
        }

        $this->logger->info('Stored files restored from backup.', [
            'event' => 'backup.files.restored',
            'backup_id' => $backupId,
            'count' => $restored,
        ]);

        return $restored;
    }

    public function forget(string $backupDir, string $backupId, ?array $onlyPaths = null): void
    {
        $manifest = $this->manifestPath($backupDir, $backupId);
        if (!is_file($manifest)) {
            return;
        }

        // Nur Kandidaten aus dem Manifest, das hier wegfällt - nicht "alles, was
        // gerade kein Manifest hat". Ein parallel laufendes Backup hat in
        // prepare() schon Dateien in den Pool gelegt, sein Manifest entsteht
        // aber erst nach dem Dump; ein Rundumschlag würde ihm die Dateien
        // unter den Füßen wegziehen.
        $candidates = $onlyPaths ?? array_column($this->readManifest($manifest), 'storage_path');
        unlink($manifest);

        $referenced = [];
        foreach (glob($backupDir . '/*.files.json') ?: [] as $other) {
            foreach ($this->readManifest($other) as $entry) {
                $referenced[$entry['storage_path']] = true;
            }
        }

        $pool = $this->pool($backupDir);
        $removed = 0;
        foreach (array_unique($candidates) as $path) {
            if (!isset($referenced[$path]) && $pool->exists($path)) {
                $pool->delete($path);
                $removed++;
            }
        }

        if ($removed > 0) {
            $this->logger->info('Unreferenced files removed from backup pool.', [
                'event' => 'backup.files.pool_collected',
                'count' => $removed,
            ]);
        }
    }

    public function packageContents(string $backupDir, string $backupId): ?array
    {
        $manifest = $this->manifestPath($backupDir, $backupId);
        if (!is_file($manifest)) {
            return null;
        }

        $pool = $this->pool($backupDir);
        $files = [];
        foreach ($this->readManifest($manifest) as $entry) {
            $local = $pool->exists($entry['storage_path']) ? $pool->localPath($entry['storage_path']) : null;
            if ($local === null) {
                throw new \RuntimeException('File backup is incomplete: ' . $backupId);
            }
            $files[$entry['storage_path']] = $local;
        }

        return ['manifest' => (string) file_get_contents($manifest), 'files' => $files];
    }

    public function importFiles(string $backupDir, string $backupId, string $manifestJson, \Closure $open): array
    {
        $manifestPath = $this->manifestPath($backupDir, $backupId);
        $parsed = $this->parseManifest($manifestJson, $backupId);
        if ($parsed['backup_id'] !== $backupId) {
            throw new \RuntimeException('File manifest belongs to another backup: ' . $backupId);
        }
        if (is_file($manifestPath)) {
            throw new \RuntimeException('File manifest already exists: ' . $backupId);
        }

        $pool = $this->pool($backupDir);
        // Nur was dieser Aufruf neu in den Pool legt, darf er beim Scheitern wieder
        // entfernen. Vorhandene Dateien gehören womöglich anderen Backups.
        $written = [];
        try {
            foreach ($parsed['entries'] as $entry) {
                $path = $entry['storage_path'];
                if ($pool->exists($path)) {
                    if (!hash_equals($entry['sha256'], (string) hash_file('sha256', (string) $pool->localPath($path)))) {
                        throw new \RuntimeException('Backup pool holds different content for: ' . $path);
                    }
                    continue;
                }

                $stream = $open($path);
                if (!is_resource($stream)) {
                    throw new \RuntimeException('Package file missing: ' . $path);
                }
                try {
                    $written[] = $path;
                    $pool->writeAt($path, $stream);
                } finally {
                    fclose($stream);
                }
                if (!hash_equals($entry['sha256'], (string) hash_file('sha256', (string) $pool->localPath($path)))) {
                    throw new \RuntimeException('Package file checksum mismatch: ' . $path);
                }
            }

            if (file_put_contents($manifestPath, $manifestJson) === false) {
                throw new \RuntimeException('Could not write file manifest.');
            }
        } catch (\Throwable $exception) {
            foreach ($written as $path) {
                $pool->delete($path);
            }
            if (is_file($manifestPath)) {
                unlink($manifestPath);
            }
            throw $exception;
        }

        $this->logger->info('Package files adopted into backup pool.', [
            'event' => 'backup.files.imported',
            'backup_id' => $backupId,
            'count' => count($written),
        ]);

        return $written;
    }

    /**
     * @param array<string, array{storage_driver: string, storage_path: string, size: int, sha256: string}> $entries
     * @return array{entries: array<string, array{storage_driver: string, storage_path: string, size: int,
     *                                            sha256: string}>, missing: int}
     */
    private function copyAll(LocalFileStorage $pool, array $entries, bool $reportMissing = true): array
    {
        $copied = [];
        $missing = 0;
        foreach ($entries as $key => $entry) {
            $path = $entry['storage_path'];
            if ($pool->exists($path) && $pool->size($path) === $entry['size']) {
                $copied[$key] = $entry;
                continue;
            }
            if (!$this->storage->exists($path)) {
                // Eine einzelne verlorene Datei darf nicht jedes weitere Backup
                // verhindern. Sie fehlt im Manifest - und weil ein Restore dann
                // still unvollständig wäre, steht sie als Fehler im Protokoll,
                // mit Herkunft und ID (nie einem Namen), und zählt in
                // `files_missing`, das die Backup-Übersicht anzeigt.
                $missing++;
                if ($reportMissing) {
                    $this->logger->error('Stored file missing during backup.', [
                        'event' => 'backup.files.missing',
                        'storage_path' => $path,
                        ...($this->origins[$path] ?? []),
                    ]);
                }
                continue;
            }

            $stream = $this->storage->readStream($path);
            try {
                $pool->writeAt($path, $stream);
            } finally {
                fclose($stream);
            }
            $copied[$key] = $entry;
        }

        return ['entries' => $copied, 'missing' => $missing];
    }

    /**
     * Alles, was auf der Platte liegt und zum Bestand gehört: Dateiversionen der
     * Dateiablage und Anhänge mit `storage_driver = local`. Beide teilen sich
     * den Speicher; jeder Pfad ist zufällig vergeben und kommt nur einmal vor.
     * Anhänge in der Datenbank (Altbestand) stecken im Dump und fehlen hier.
     *
     * @return array<string, array{storage_driver: string, storage_path: string, size: int, sha256: string}>
     */
    private function currentEntries(): array
    {
        $this->origins = [];
        $entries = [];

        $versions = DB::table('file_versions')
            ->where('storage_driver', $this->storage->name())
            ->selectRaw('storage_driver, storage_path, size, sha256, MIN(id) AS id')
            ->groupBy('storage_driver', 'storage_path', 'size', 'sha256')
            ->get();
        foreach ($versions as $row) {
            $this->addEntry($entries, $row, (int) $row->size, ['origin' => 'file_version', 'file_version_id' => (int) $row->id]);
        }

        $attachments = DB::table('attachments')
            ->where('storage_driver', $this->storage->name())
            ->select('id', 'storage_driver', 'storage_path', 'file_size', 'sha256')
            ->get();
        foreach ($attachments as $row) {
            // Über den Code entsteht keine Zeile ohne Prüfsumme. Kommt doch eine
            // vor, wird sie aus der Datei nachgerechnet, statt den Anhang still
            // auszulassen; fehlt die Datei, zählt copyAll() sie als fehlend.
            if ($row->sha256 === null) {
                $row->sha256 = $this->checksumOf((string) $row->storage_path);
            }
            $this->addEntry($entries, $row, (int) $row->file_size, ['origin' => 'attachment', 'attachment_id' => (int) $row->id]);
        }

        return $entries;
    }

    private function checksumOf(string $path): string
    {
        if (!LocalFileStorage::isValidPath($path) || !$this->storage->exists($path)) {
            return '';
        }
        $local = $this->storage->localPath($path);

        return $local === null ? '' : (string) hash_file('sha256', $local);
    }

    /**
     * @param array<string, array{storage_driver: string, storage_path: string, size: int, sha256: string}> $entries
     * @param array<string, int|string> $origin
     */
    private function addEntry(array &$entries, object $row, int $size, array $origin): void
    {
        $path = (string) $row->storage_path;
        if (!LocalFileStorage::isValidPath($path)) {
            return;
        }

        $entries[$path] = [
            'storage_driver' => (string) $row->storage_driver,
            'storage_path' => $path,
            'size' => $size,
            'sha256' => (string) $row->sha256,
        ];
        $this->origins[$path] = $origin;
    }

    /**
     * @return list<array{storage_driver: string, storage_path: string, size: int, sha256: string}>
     */
    private function manifestEntries(string $backupDir, string $backupId): array
    {
        $path = $this->manifestPath($backupDir, $backupId);

        return is_file($path) ? $this->readManifest($path) : [];
    }

    /**
     * @return list<array{storage_driver: string, storage_path: string, size: int, sha256: string}>
     */
    private function readManifest(string $path): array
    {
        return $this->parseManifest((string) file_get_contents($path), basename($path))['entries'];
    }

    /**
     * @return array{backup_id: ?string, entries: list<array{storage_driver: string, storage_path: string, size: int,
     *                                                        sha256: string}>}
     */
    private function parseManifest(string $json, string $label): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || !is_array($decoded['files'] ?? null)) {
            throw new \RuntimeException('File manifest is corrupt: ' . $label);
        }

        $entries = [];
        foreach ($decoded['files'] as $entry) {
            $storagePath = (string) ($entry['storage_path'] ?? '');
            if (!LocalFileStorage::isValidPath($storagePath)) {
                throw new \RuntimeException('File manifest contains an invalid path: ' . $label);
            }
            $entries[] = [
                'storage_driver' => (string) ($entry['storage_driver'] ?? LocalFileStorage::NAME),
                'storage_path' => $storagePath,
                'size' => (int) ($entry['size'] ?? 0),
                'sha256' => (string) ($entry['sha256'] ?? ''),
            ];
        }

        $backupId = $decoded['backup_id'] ?? null;

        return ['backup_id' => is_string($backupId) ? $backupId : null, 'entries' => $entries];
    }

    private function pool(string $backupDir): LocalFileStorage
    {
        return new LocalFileStorage(rtrim($backupDir, '/') . '/files');
    }

    private function manifestPath(string $backupDir, string $backupId): string
    {
        return rtrim($backupDir, '/') . '/' . $backupId . '.files.json';
    }
}
