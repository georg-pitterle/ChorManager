<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Antworten von PHP-FPM sollen im Speicher von nginx Platz finden, nicht auf der Platte.
 *
 * Anlass: Log-Analyse 2026-12-11. Auf chorkuma schrieb nginx an einem Tag 287-mal
 * "an upstream response is buffered to a temporary file", bei /downloads und
 * /attachments/{id}/preview. Die Produktions-Konfiguration setzte keine FastCGI-Puffer,
 * es galten die nginx-Standardwerte (8 Puffer zu 4 KB bzw. 8 KB), und jede größere
 * Seite oder Vorschau ging über eine Temporärdatei. ddev arbeitet seit jeher mit
 * 16 Puffern zu 16 KB; dieselben Werte gelten jetzt auch in Produktion.
 *
 * Gelesen wird die Konfiguration, ohne Server - wie `ScannerTrafficDefinitionsTest`.
 */
final class FastCgiBufferSizeFeatureTest extends TestCase
{
    private const MIN_TOTAL_BUFFER_BYTES = 256 * 1024;
    private const MIN_HEADER_BUFFER_BYTES = 32 * 1024;

    private function bytes(string $size): int
    {
        $number = (int) $size;

        return match (strtolower(substr($size, -1))) {
            'k' => $number * 1024,
            'm' => $number * 1024 * 1024,
            default => $number,
        };
    }

    private function configuration(): string
    {
        $path = dirname(__DIR__, 2) . '/nginx.conf';
        $this->assertFileExists($path);

        // Kommentare nennen Werte, die nicht gelten - nur Anweisungen zählen.
        return (string) preg_replace('/#.*$/m', '', (string) file_get_contents($path));
    }

    public function testFastCgiBuffersHoldATypicalPageInMemory(): void
    {
        $this->assertMatchesRegularExpression(
            '/fastcgi_buffers\s+(\d+)\s+(\d+[kKmM]?)\s*;/',
            $this->configuration(),
            'nginx.conf setzt fastcgi_buffers nicht - es gelten die nginx-Standardwerte von 32 KB.'
        );
        preg_match('/fastcgi_buffers\s+(\d+)\s+(\d+[kKmM]?)\s*;/', $this->configuration(), $match);

        $this->assertGreaterThanOrEqual(self::MIN_TOTAL_BUFFER_BYTES, (int) $match[1] * $this->bytes($match[2]));
    }

    public function testFastCgiHeaderBufferIsLargeEnough(): void
    {
        $this->assertMatchesRegularExpression(
            '/fastcgi_buffer_size\s+(\d+[kKmM]?)\s*;/',
            $this->configuration(),
            'nginx.conf setzt fastcgi_buffer_size nicht.'
        );
        preg_match('/fastcgi_buffer_size\s+(\d+[kKmM]?)\s*;/', $this->configuration(), $match);

        $this->assertGreaterThanOrEqual(self::MIN_HEADER_BUFFER_BYTES, $this->bytes($match[1]));
    }
}
