<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RolePermissionCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Das Modul Konzertprogramme hängt an FEATURE_PROGRAMS und ist von Haus aus aus.
 *
 * Ist es aus, gibt es keine Route, keinen Menüeintrag, keinen Knopf am Termin und
 * kein Recht in der Rollenverwaltung - die Routen prüft ProgramRoutesFeatureTest.
 */
final class ProgramFeatureFlagTest extends TestCase
{
    public function testSettingsExposeProgramsFeatureFlagWithFalseDefault(): void
    {
        $content = file_get_contents(dirname(__DIR__) . '/../src/Settings.php');

        $this->assertIsString($content);
        $this->assertMatchesRegularExpression(
            "/'programs'\\s*=>\\s*EnvHelper::read\\('FEATURE_PROGRAMS', 'false'\\) === 'true'/",
            $content
        );
    }

    public function testEnvExamplesProdComposeAndReadmeDocumentFeaturePrograms(): void
    {
        $root = dirname(__DIR__, 2);

        $this->assertStringContainsString('FEATURE_PROGRAMS=', (string) file_get_contents($root . '/.env.example'));
        $this->assertStringContainsString('FEATURE_PROGRAMS=', (string) file_get_contents($root . '/dist/.env.example'));
        $this->assertStringContainsString(
            'FEATURE_PROGRAMS: ${FEATURE_PROGRAMS:-false}',
            (string) file_get_contents($root . '/dist/docker-compose.prod.yml')
        );
        $this->assertStringContainsString('`FEATURE_PROGRAMS=true`', (string) file_get_contents($root . '/README.md'));
    }

    public function testPermissionBelongsToTheProgramsModule(): void
    {
        $this->assertSame('programs', RolePermissionCatalog::moduleGates()['can_manage_programs'] ?? null);

        $template = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/roles/index.twig');
        $this->assertSame(2, substr_count($template, '{% if settings.modules.programs %}'));
    }
}
