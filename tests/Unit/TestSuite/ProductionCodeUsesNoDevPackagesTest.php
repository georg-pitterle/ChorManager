<?php

declare(strict_types=1);

namespace Tests\Unit\TestSuite;

use PHPUnit\Framework\TestCase;

/**
 * Das Produktions-Image installiert ohne die Entwicklungspakete. Hier sind sie da, und
 * Larastan bringt halbe Laravel-Teile mit (illuminate/http, illuminate/session): Ein
 * Import daraus liefe in jedem Test und bräche erst in Produktion ab.
 */
final class ProductionCodeUsesNoDevPackagesTest extends TestCase
{
    public function testImportsInSrcComeFromProductionPackages(): void
    {
        $root = dirname(__DIR__, 3);
        $lock = json_decode((string) file_get_contents($root . '/composer.lock'), true);
        $prefixes = $this->prefixes($lock['packages'], true) + $this->prefixes($lock['packages-dev'], false);
        // Der längste Präfix entscheidet, zu welchem Paket ein Import gehört.
        uksort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $violations = [];
        $checked = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $root . '/src',
            \FilesystemIterator::SKIP_DOTS
        ));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            // Importe und voll ausgeschriebene Namen im Code.
            preg_match_all('/(?:^use (?:function )?|(?<![\w\\\\])\\\\)([A-Z]\w*(?:\\\\\w+)+)/m', $source, $matches);
            foreach (array_unique($matches[1]) as $class) {
                foreach ($prefixes as $prefix => $isProduction) {
                    if (!str_starts_with($class . '\\', $prefix)) {
                        continue;
                    }
                    $checked++;
                    if (!$isProduction) {
                        $violations[] = substr($file->getPathname(), strlen($root) + 1) . ': ' . $class;
                    }
                    break;
                }
            }
        }

        $this->assertGreaterThan(100, $checked, 'Die Suche findet keine Importe mehr und bewacht nichts.');
        $this->assertSame([], $violations, 'Diese Klassen fehlen im Produktions-Image (composer install --no-dev).');
    }

    /**
     * @param list<array<string, mixed>> $packages
     * @return array<string, bool>
     */
    private function prefixes(array $packages, bool $isProduction): array
    {
        $prefixes = [];
        foreach ($packages as $package) {
            foreach (array_keys($package['autoload']['psr-4'] ?? []) as $prefix) {
                if ($prefix !== '') {
                    $prefixes[$prefix] = $isProduction;
                }
            }
        }

        return $prefixes;
    }
}
