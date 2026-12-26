<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\DevSeedService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Jede Methode `seed…()` des Entwicklungs-Seeds wird auch aufgerufen.
 *
 * Ein ganzer Seed-Lauf ist für die Suite zu langsam. Bisher suchte je Feature ein eigener
 * Test nach Methodenname und Aufruf im Quelltext; diese eine Regel deckt alle ab, auch die
 * Features, die noch kommen.
 */
final class DevSeedCallsEverySeederTest extends TestCase
{
    public function testNoSeederIsLeftUncalled(): void
    {
        $class = new ReflectionClass(DevSeedService::class);
        $source = (string) file_get_contents((string) $class->getFileName());

        $seeders = [];
        $uncalled = [];
        foreach ($class->getMethods() as $method) {
            if (!str_starts_with($method->getName(), 'seed')) {
                continue;
            }
            $seeders[] = $method->getName();
            if ($method->isPrivate() && preg_match('/(?:->|::)' . $method->getName() . '\(/', $source) !== 1) {
                $uncalled[] = $method->getName();
            }
        }

        $this->assertGreaterThan(20, count($seeders), 'Die Suche findet die Seed-Methoden nicht mehr.');
        $this->assertSame([], $uncalled);
    }
}
