<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\DevSeedService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Der Dev-Seed legt am Abendkonzert des neuesten Projekts ein Programm mit
 * Gastchor an: Projektlieder, zwei Lieder des Gastchors, ein gemeinsames Lied,
 * Rede, Pause und ein Umbau ohne Häkchen. Geprüft wird die Quelle; ein echter
 * Seed-Lauf gehört nicht in die Suite.
 */
final class ProgramSeedFeatureTest extends TestCase
{
    public function testTheSeedPlansAConcertWithAGuestChoir(): void
    {
        $seed = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Services/DevSeedService.php');

        $this->assertStringContainsString('$this->seedPrograms($projectEvents);', $seed);
        $this->assertStringContainsString("'Gastchor Vokalwerk'", $seed);
        $this->assertStringContainsString("'beide Chöre'", $seed);
        $this->assertSame(2, substr_count($seed, "'type' => ProgramItem::TYPE_EXTERNAL_SONG"));
        $this->assertMatchesRegularExpression(
            "/'type' => ProgramItem::TYPE_CHANGEOVER,[^\\]]*'show_in_booklet' => false/s",
            $seed
        );
        $this->assertStringContainsString("'duration_seconds' => 1200", $seed);
        foreach (['programs', 'program_items'] as $counter) {
            $this->assertStringContainsString("'" . $counter . "' => 0", $seed, $counter);
        }
    }

    public function testProgramManagersAreTheSameAsPollManagers(): void
    {
        $method = (new ReflectionClass(DevSeedService::class))->getMethod('roleDefinitions');
        $service = (new ReflectionClass(DevSeedService::class))->newInstanceWithoutConstructor();

        foreach ($method->invoke($service) as $definition) {
            $this->assertArrayHasKey('can_manage_programs', $definition, $definition['name']);
            $this->assertSame($definition['can_manage_polls'], $definition['can_manage_programs'], $definition['name']);
        }
    }
}
