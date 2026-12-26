<?php

declare(strict_types=1);

namespace Tests\Unit\TestSuite;

use App\Models\Role;
use PHPUnit\Framework\TestCase;

/**
 * Rechte liest nur SessionRights aus der Sitzung.
 *
 * Direkte Zugriffe standen an 24 Stellen in den Controllern. Dort ist ein vertippter Name
 * still "kein Recht"; SessionRights bricht ab, und PHPStan meldet ihn vorher.
 */
final class RightsAreReadThroughSessionRightsTest extends TestCase
{
    /** SessionAuthService schreibt die Schlüssel, SessionRights liest sie. */
    private const ALLOWED = ['src/Services/SessionAuthService.php', 'src/Util/SessionRights.php'];

    public function testNoOtherClassReadsRightsFromTheSession(): void
    {
        $offenders = [];
        foreach ($this->files('src', 'php') as $path => $source) {
            if (in_array($path, self::ALLOWED, true)) {
                continue;
            }
            foreach (explode("\n", $source) as $index => $line) {
                // Fester Name oder das Recht als Variable, an $_SESSION wie an einem $session.
                $reads = preg_match(
                    '/\$(?:_SESSION|session|this->session)\[(?:[\'"](?:can_|role_level|voice_group_ids)|\$permission)/',
                    $line
                ) === 1;
                if ($reads && !str_starts_with(trim($line), '*')) {
                    $offenders[] = $path . ':' . ($index + 1);
                }
            }
        }

        $this->assertSame([], $offenders, 'Stattdessen SessionRights::current()->has(...) verwenden.');
    }

    /** Vorlagen lesen `session.can_…` über SessionView; dort fiele ein Tippfehler nie auf. */
    public function testTemplatesOnlyNameRightsThatExist(): void
    {
        $unknown = [];
        $found = 0;
        foreach ($this->files('templates', 'twig') as $path => $source) {
            preg_match_all('/\bsession\.(can_\w+)/', $source, $matches);
            $found += count($matches[1]);
            foreach (array_diff($matches[1], Role::PERMISSIONS) as $name) {
                $unknown[] = $path . ': ' . $name;
            }
        }

        $this->assertGreaterThan(0, $found, 'Die Suche findet nichts mehr und bewacht nichts.');
        $this->assertSame([], $unknown);
    }

    /** @return iterable<string, string> */
    private function files(string $directory, string $extension): iterable
    {
        $root = dirname(__DIR__, 3) . '/';
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . $directory, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if ($file->getExtension() === $extension) {
                yield substr($file->getPathname(), strlen($root)) => (string) file_get_contents($file->getPathname());
            }
        }
    }
}
