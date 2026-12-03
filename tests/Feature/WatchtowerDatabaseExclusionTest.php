<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Hält fest, dass Watchtower die Datenbank nicht selbst aktualisiert.
 *
 * Am 2026-12-03 zog Watchtower um 02:15 ein neues mysql:9.7-Image und startete
 * die Datenbank der Live-Instanz samt App und nginx neu: rund drei Minuten
 * Ausfall, ohne Sicherung davor und kurz vor dem täglichen Backup. Ein
 * Datenbank-Update baut unter Umständen die Datendateien um und lässt sich
 * nur über ein Backup zurücknehmen; es gehört deshalb in ein bewusstes
 * Wartungsfenster. App und nginx sind zustandslos und dürfen weiter
 * automatisch nachziehen.
 */
final class WatchtowerDatabaseExclusionTest extends TestCase
{
    private const EXCLUDE_LABEL = 'com.centurylinklabs.watchtower.enable: "false"';

    private function service(string $name): string
    {
        $compose = file_get_contents(dirname(__DIR__, 2) . '/dist/docker-compose.prod.yml');
        $this->assertIsString($compose);

        $matched = preg_match('/^  ' . $name . ':\n((?:(?:    .*)?\n)+)/m', $compose, $match);
        $this->assertSame(1, $matched, "Service {$name} fehlt in dist/docker-compose.prod.yml");

        return $match[1];
    }

    public function testDatabaseIsExcludedFromWatchtower(): void
    {
        $this->assertStringContainsString(self::EXCLUDE_LABEL, $this->service('db'));
    }

    public function testStatelessServicesStayUnderWatchtower(): void
    {
        foreach (['app', 'web'] as $name) {
            $this->assertStringNotContainsString('watchtower.enable', $this->service($name), $name);
        }
    }
}
