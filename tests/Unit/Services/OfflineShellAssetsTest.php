<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\OfflineShellAssets;
use App\Util\AssetPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Was die Offline-Seite braucht, steht vollständig in der Liste, und jede Änderung daran
 * ergibt eine neue Version.
 *
 * Fehlt eine Datei, merkt das niemand am Schreibtisch: Mit Netz lädt der Browser sie
 * einfach nach. Bleibt die Version gleich, behält das Gerät die alte Oberfläche.
 */
final class OfflineShellAssetsTest extends TestCase
{
    private string $publicRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->publicRoot = sys_get_temp_dir() . '/offline-shell-' . bin2hex(random_bytes(4));
        mkdir($this->publicRoot . '/js', 0777, true);
        mkdir($this->publicRoot . '/vendor/pdfjs/wasm', 0777, true);
        touch($this->publicRoot . '/js/downloads.js', 1000);
        touch($this->publicRoot . '/vendor/pdfjs/wasm/qcms_bg.wasm', 1000);
        touch($this->publicRoot . '/offline.twig', 1000);
    }

    protected function tearDown(): void
    {
        unlink($this->publicRoot . '/js/downloads.js');
        unlink($this->publicRoot . '/vendor/pdfjs/wasm/qcms_bg.wasm');
        unlink($this->publicRoot . '/offline.twig');
        rmdir($this->publicRoot . '/js');
        rmdir($this->publicRoot . '/vendor/pdfjs/wasm');
        rmdir($this->publicRoot . '/vendor/pdfjs');
        rmdir($this->publicRoot . '/vendor');
        rmdir($this->publicRoot);
        parent::tearDown();
    }

    private function versionFor(string $appName = 'Chor', string $color = '#112233'): string
    {
        clearstatcache();

        return $this->assets($this->publicRoot, $this->publicRoot . '/offline.twig')->version($appName, $color);
    }

    private function assets(string $publicRoot, string $template): OfflineShellAssets
    {
        return new OfflineShellAssets(new AssetPath($publicRoot), $publicRoot, $template);
    }

    public function testShellContainsPdfViewerFilesAndIconFont(): void
    {
        $root = dirname(__DIR__, 3) . '/public';
        $urls = $this->assets($root, dirname(__DIR__, 3) . '/templates/offline.twig')->urls();

        $this->assertContains('/offline', $urls);
        $this->assertContains('/vendor/pdfjs/pdf.min.mjs', $urls);
        $this->assertContains('/vendor/pdfjs/pdf.worker.min.mjs', $urls);
        foreach (['standard_fonts', 'wasm', 'iccs'] as $directory) {
            foreach (glob($root . '/vendor/pdfjs/' . $directory . '/*') ?: [] as $file) {
                if (!str_starts_with(basename($file), 'LICENSE')) {
                    $this->assertContains('/vendor/pdfjs/' . $directory . '/' . basename($file), $urls);
                }
            }
        }

        // Genau die Adresse aus dem Stylesheet, samt Prüfsumme: Der Cache vergleicht
        // auch den Teil hinter dem Fragezeichen.
        $css = (string) file_get_contents($root . '/vendor/bootstrap-icons/font/bootstrap-icons.css');
        $this->assertSame(1, preg_match('/url\("\.(\/fonts\/[^"]+\.woff2\?[^"]+)"\)/', $css, $match));
        $this->assertContains('/vendor/bootstrap-icons/font' . $match[1], $urls);
        $this->assertSame(array_unique($urls), $urls);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function changedFiles(): array
    {
        return [
            'eigenes Skript' => ['/js/downloads.js'],
            'Bibliothek ohne Version in der Adresse' => ['/vendor/pdfjs/wasm/qcms_bg.wasm'],
            'Vorlage der Seite' => ['/offline.twig'],
        ];
    }

    #[DataProvider('changedFiles')]
    public function testVersionChangesWithAFile(string $file): void
    {
        $before = $this->versionFor();
        $this->assertSame($before, $this->versionFor());

        touch($this->publicRoot . $file, 2000);

        $this->assertNotSame($before, $this->versionFor());
    }

    public function testVersionChangesWithAppearance(): void
    {
        $before = $this->versionFor();

        $this->assertNotSame($before, $this->versionFor(appName: 'Anderer Chor'));
        $this->assertNotSame($before, $this->versionFor(color: '#445566'));
    }
}
