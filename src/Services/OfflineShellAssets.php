<?php

declare(strict_types=1);

namespace App\Services;

use App\Util\AssetPath;

/**
 * Alles, was die Offline-Seite zum Anzeigen braucht: die Seite selbst, Styles, Skripte,
 * Schriften und die Beidateien von pdf.js.
 *
 * templates/offline.twig bindet genau styles() und scripts() ein. So kann keine Datei auf
 * der Seite stehen, die das Gerät nicht mitspeichert - mit Netz fiele das niemandem auf.
 */
final class OfflineShellAssets
{
    public const PAGE_PATH = '/offline';

    /** Bootstrap und Icons ohne Version, wie in layout.twig. */
    private const PLAIN_STYLES = [
        '/vendor/bootstrap/dist/css/bootstrap.min.css',
        '/vendor/bootstrap-icons/font/bootstrap-icons.css',
    ];

    private const VERSIONED_STYLES = ['/css/style.css', '/theme.css'];

    private const PLAIN_SCRIPTS = ['/vendor/bootstrap/dist/js/bootstrap.bundle.min.js'];

    /** In Ladereihenfolge: downloads.js kennt die Abspieler, offline-page.js kennt beide. */
    private const VERSIONED_SCRIPTS = [
        '/js/modal-history.js',
        '/js/attachment-preview.js',
        '/js/media-player.js',
        '/vendor/tone/Tone.js',
        '/vendor/tonejs-midi/Midi.js',
        '/js/midi-player.js',
        '/js/downloads.js',
        '/js/offline-store.js',
        '/js/offline-session.js',
        '/js/offline-page.js',
    ];

    private const EXTRAS = ['/manifest.webmanifest', '/favicon.ico', '/icons/icon-192.png'];

    private const ICON_STYLESHEET = '/vendor/bootstrap-icons/font/bootstrap-icons.css';
    private const PDFJS_BASE = '/vendor/pdfjs/';
    private const PDFJS_DIRECTORIES = ['standard_fonts', 'wasm', 'iccs'];

    public function __construct(
        private readonly AssetPath $assetPath,
        private readonly string $publicRoot,
        private readonly string $templatePath
    ) {
    }

    /**
     * @return list<string>
     */
    public function styles(): array
    {
        return [...self::PLAIN_STYLES, ...array_map($this->assetPath->versioned(...), self::VERSIONED_STYLES)];
    }

    /**
     * @return list<string>
     */
    public function scripts(): array
    {
        return [...self::PLAIN_SCRIPTS, ...array_map($this->assetPath->versioned(...), self::VERSIONED_SCRIPTS)];
    }

    /**
     * @return list<string>
     */
    public function urls(): array
    {
        return [
            self::PAGE_PATH,
            ...$this->styles(),
            ...$this->scripts(),
            ...self::EXTRAS,
            ...$this->iconFonts(),
            ...$this->pdfViewerFiles(),
        ];
    }

    /**
     * Neue Version, sobald sich eine Datei, die Vorlage oder das Erscheinungsbild ändert.
     *
     * Die Änderungszeiten gehen ausdrücklich ein und nicht nur über die Adressen: Die
     * Bibliotheken unter /vendor tragen keine Version. App-Name und Primärfarbe stehen in
     * der gespeicherten Seite und in theme.css.
     */
    public function version(string $appName, string $primaryColor): string
    {
        $parts = [$appName, $primaryColor, (string) @filemtime($this->templatePath)];
        foreach ($this->urls() as $url) {
            $file = $this->publicRoot . explode('?', $url, 2)[0];
            $parts[] = $url . '@' . (is_file($file) ? (string) filemtime($file) : '-');
        }

        return substr(hash('sha256', implode("\n", $parts)), 0, 16);
    }

    /**
     * Die Schriften, wie das Stylesheet sie anfordert - samt Prüfsumme in der Adresse.
     * Nur woff2: Jeder Browser mit Service Worker kann es, die woff-Fassung lädt keiner.
     *
     * @return list<string>
     */
    private function iconFonts(): array
    {
        $stylesheet = $this->publicRoot . self::ICON_STYLESHEET;
        if (!is_file($stylesheet)) {
            return [];
        }

        preg_match_all('~url\("\./(fonts/[^"]+\.woff2[^"]*)"\)~', (string) file_get_contents($stylesheet), $matches);

        return array_map(static fn (string $font): string => dirname(self::ICON_STYLESHEET) . '/' . $font, $matches[1]);
    }

    /**
     * pdf.js lädt Ersatzschriften und Bilddekoder erst, wenn ein Notenblatt sie braucht.
     * Ohne Netz ist es dafür zu spät.
     *
     * @return list<string>
     */
    private function pdfViewerFiles(): array
    {
        $urls = [self::PDFJS_BASE . 'pdf.min.mjs', self::PDFJS_BASE . 'pdf.worker.min.mjs'];
        foreach (self::PDFJS_DIRECTORIES as $directory) {
            foreach (glob($this->publicRoot . self::PDFJS_BASE . $directory . '/*') ?: [] as $file) {
                if (is_file($file) && !str_starts_with(basename($file), 'LICENSE')) {
                    $urls[] = self::PDFJS_BASE . $directory . '/' . basename($file);
                }
            }
        }

        return $urls;
    }
}
