<?php

declare(strict_types=1);

namespace App\Util;

/**
 * Adresse einer Datei unter public/ mit ihrer Änderungszeit als Version.
 *
 * Hinter der Twig-Funktion `asset_path` und der Dateiliste der Offline-Oberfläche
 * (OfflineShellAssets): Der Cache des Geräts vergleicht Adressen wortgleich, beide
 * müssen deshalb dieselbe bilden.
 */
final class AssetPath
{
    public function __construct(private readonly string $publicRoot)
    {
    }

    /** Ohne passende Datei (etwa /theme.css, das eine Route ist) bleibt der Pfad ohne Version. */
    public function versioned(string $path): string
    {
        if ($path === '') {
            return $path;
        }

        $normalizedPath = str_starts_with($path, '/') ? $path : '/' . $path;
        $filePath = $this->publicRoot . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, ltrim($normalizedPath, '/'));

        if (!is_file($filePath)) {
            return $normalizedPath;
        }

        $separator = str_contains($normalizedPath, '?') ? '&' : '?';

        return $normalizedPath . $separator . 'v=' . (string) filemtime($filePath);
    }
}
