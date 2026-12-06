<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Scanner-Wellen dürfen den PHP-FPM-Pool nicht füllen.
 *
 * Anlass: Log-Analyse 2026-12-06. Auf prod meldete PHP-FPM viermal "server reached
 * pm.max_children setting (5)", jedes Mal genau während einer Welle automatisierter
 * Abfragen (`/.htpasswd*`, `/.env*`, `/.git/config`, `/phpinfo.php`; gut 2600
 * 404-Antworten an einem Tag). Jede dieser Abfragen lief bis in PHP - über
 * `try_files ... /index.php` oder über die Regel für `\.php$` -, und fünf Prozesse
 * waren schnell belegt. Echte Anfragen warteten dann in der Schlange.
 *
 * Zwei Riegel: nginx beantwortet Punktdateien und jedes PHP-Skript außer
 * `index.php` selbst mit 404, und der Pool bekommt mehr als den Standard von fünf
 * Prozessen.
 *
 * Die Tests lesen die Konfiguration, statt Server zu starten - wie
 * `EsModuleMimeTypeFeatureTest`.
 */
final class ScannerTrafficDefinitionsTest extends TestCase
{
    private const MIN_FPM_CHILDREN = 10;

    private function read(string $relativePath): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relativePath;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * Liefert den Rumpf eines location-Blocks bis zur passenden schließenden Klammer,
     * auch wenn darin if-Blöcke stehen.
     */
    private function locationBody(string $configuration, string $headerPattern): ?string
    {
        if (preg_match('/location\s+' . $headerPattern . '\s*\{/', $configuration, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $start = $match[0][1] + strlen($match[0][0]);
        $depth = 1;
        $length = strlen($configuration);
        for ($i = $start; $i < $length; $i++) {
            if ($configuration[$i] === '{') {
                $depth++;
            } elseif ($configuration[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($configuration, $start, $i - $start);
                }
            }
        }

        return null;
    }

    public function testOnlyTheFrontControllerIsHandedToPhp(): void
    {
        $configuration = $this->read('nginx.conf');

        $this->assertSame(
            1,
            substr_count($configuration, 'fastcgi_pass'),
            'nginx.conf reicht an mehr als einer Stelle an PHP-FPM weiter.'
        );

        $frontController = $this->locationBody($configuration, '=\s*\/index\.php');
        $this->assertNotNull($frontController, 'Es fehlt "location = /index.php".');
        $this->assertStringContainsString(
            'fastcgi_pass',
            $frontController,
            'Nur /index.php darf an PHP-FPM gehen - sonst landet jede erfundene .php-Abfrage im Pool.'
        );
    }

    public function testOtherPhpScriptsAreAnsweredWithNotFoundByNginx(): void
    {
        $otherScripts = $this->locationBody($this->read('nginx.conf'), '~\s*\\\\\.php\$');

        $this->assertNotNull($otherScripts, 'Es fehlt eine Regel für übrige .php-Pfade.');
        $this->assertMatchesRegularExpression('/return\s+404\s*;/', $otherScripts);
        $this->assertStringNotContainsString('fastcgi_pass', $otherScripts);
    }

    public function testDotFilesExceptWellKnownAreAnsweredWithNotFoundByNginx(): void
    {
        $dotFiles = $this->locationBody($this->read('nginx.conf'), '~\s*\/\\\\\.\(\?!well-known\/\)');

        $this->assertNotNull(
            $dotFiles,
            'Es fehlt eine Regel, die Punktdateien (außer /.well-known/) vor PHP abweist.'
        );
        $this->assertMatchesRegularExpression('/return\s+404\s*;/', $dotFiles);
    }

    public function testThePhpFpmPoolIsLargerThanTheImageDefault(): void
    {
        // Kommentarzeilen nennen den alten Standardwert - nur Anweisungen zählen.
        $dockerfile = (string) preg_replace('/^\s*#.*$/m', '', $this->read('Dockerfile'));

        $this->assertMatchesRegularExpression(
            '/pm\.max_children\s*=\s*(\d+)/',
            $dockerfile,
            'Das Dockerfile setzt pm.max_children nicht - es gilt der Standard von fünf.'
        );
        preg_match('/pm\.max_children\s*=\s*(\d+)/', $dockerfile, $match);
        $this->assertGreaterThanOrEqual(self::MIN_FPM_CHILDREN, (int) $match[1]);
    }
}
