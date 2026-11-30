<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Files\FileStorage;

/**
 * Ein Speicher, der jede abgelegte Datei verfälscht - für den Fall, dass die
 * Platte etwas anderes zurückgibt, als geschrieben wurde. Alles andere reicht
 * er an den echten Speicher durch.
 */
final class CorruptingFileStorage implements FileStorage
{
    public function __construct(private readonly FileStorage $inner)
    {
    }

    public function name(): string
    {
        return $this->inner->name();
    }

    public function put(string $sourcePath): string
    {
        $path = $this->inner->put($sourcePath);
        $local = $this->inner->localPath($path);
        if ($local !== null) {
            file_put_contents($local, 'verfälscht');
        }

        return $path;
    }

    public function writeAt(string $storagePath, $stream): void
    {
        $this->inner->writeAt($storagePath, $stream);
    }

    public function read(string $storagePath): string
    {
        return $this->inner->read($storagePath);
    }

    public function readStream(string $storagePath)
    {
        return $this->inner->readStream($storagePath);
    }

    public function readRange(string $storagePath, int $start, int $length): string
    {
        return $this->inner->readRange($storagePath, $start, $length);
    }

    public function size(string $storagePath): int
    {
        return $this->inner->size($storagePath);
    }

    public function exists(string $storagePath): bool
    {
        return $this->inner->exists($storagePath);
    }

    public function localPath(string $storagePath): ?string
    {
        return $this->inner->localPath($storagePath);
    }

    public function delete(string $storagePath): void
    {
        $this->inner->delete($storagePath);
    }
}
