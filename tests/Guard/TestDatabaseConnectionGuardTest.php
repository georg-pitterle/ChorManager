<?php

declare(strict_types=1);

namespace Tests\Guard;

use PHPUnit\Framework\TestCase;

/**
 * Eine Testklasse baut sich keine eigene Datenbankverbindung.
 *
 * Anlass war ein parallel sporadisch roter Lauf: Er brach mit "Lock wait timeout
 * exceeded" beim Schreiben ab, danach folgten Dutzende Fehler aus Transaktionen, die
 * der Abbruch offen gelassen hatte. Welche Klasse es traf, wechselte mit der
 * Verteilung der Dateien auf die vier Prozesse - jede neue Testdatei verschob sie, und
 * damit sah es nach einem Zufall aus.
 *
 * Der Grund: In einem Prozess standen zwei PDO-Verbindungen auf derselben
 * Testdatenbank nebeneinander - die von Tests\Unit\Bootstrap und die private einer
 * Testklasse, die sich ihre eigene Capsule baute. Hielt die eine noch eine offene
 * Transaktion, wartete die Fremdschlüssel-Prüfung der anderen auf deren Sperren und
 * lief nach 50 Sekunden in den Zeitfehler. Offen blieb die Transaktion, weil einzelne
 * Tests über einen eigenen Container die Verbindung neu einrichten: Das `rollBack()`
 * im tearDown greift danach auf die neue Verbindung, die alte behält ihre Sperren bis
 * zum Prozessende.
 *
 * 19 Feature-Testklassen hatten dieselben 29 Zeilen Verbindungsaufbau abgeschrieben.
 * Bootstrap liefert dasselbe, und mehr: Dessen Verbindungsoptionen setzen die
 * MySQL-Sitzung auf die App-Zeitzone, die Kopien standen auf der Systemzeitzone.
 *
 * Erlaubt bleibt DatabaseTimezoneFeatureTest: Dort ist die eigene Verbindung der
 * Prüfgegenstand - die Klasse misst, welche Zeitzone eine frisch aufgebaute Sitzung
 * mitbringt, und trennt sie danach wieder.
 */
final class TestDatabaseConnectionGuardTest extends TestCase
{
    /**
     * Die eine Klasse, deren eigene Verbindung Absicht ist, mit dem Grund daneben.
     *
     * @var array<string, string>
     */
    private const ALLOWED = [
        'tests/Feature/DatabaseTimezoneFeatureTest.php'
            => 'baut Prüfverbindungen auf, um ihre Zeitzone zu messen, und trennt sie wieder',
    ];

    public function testNoTestClassBuildsItsOwnDatabaseConnection(): void
    {
        $root = dirname(__DIR__, 2);
        $offenders = [];

        foreach (self::phpFilesIn($root . '/tests') as $path) {
            $relative = substr($path, strlen($root) + 1);
            if (array_key_exists($relative, self::ALLOWED)) {
                continue;
            }
            // Bootstrap selbst ist die eine Stelle, an der die Verbindung entsteht,
            // und dieser Wächter nennt das Muster, nach dem er sucht.
            if ($relative === 'tests/Unit/Bootstrap.php' || $path === __FILE__) {
                continue;
            }

            $source = (string) file_get_contents($path);
            if (!str_contains($source, 'new Capsule(')) {
                continue;
            }

            $offenders[] = $relative;
        }

        $this->assertSame(
            [],
            $offenders,
            'Diese Testklassen bauen sich eine zweite Verbindung auf dieselbe Testdatenbank. '
                . 'Richtig ist Tests\Unit\Bootstrap::setupTestDatabase() und '
                . 'Bootstrap::getCapsule(): ' . implode(', ', $offenders)
        );
    }

    /**
     * Die Ausnahmeliste nennt keine Datei, die es nicht mehr gibt - sonst bliebe sie
     * als Momentaufnahme stehen, so wie die Aufzählung in
     * UserColumnExposureFeatureTest es vor Lauf 116 war.
     */
    public function testTheExceptionListNamesOnlyFilesThatExist(): void
    {
        $root = dirname(__DIR__, 2);

        foreach (self::ALLOWED as $relative => $reason) {
            $this->assertFileExists($root . '/' . $relative, $reason);
            $this->assertStringContainsString(
                'new Capsule(',
                (string) file_get_contents($root . '/' . $relative),
                $relative . ' braucht die Ausnahme nicht mehr.'
            );
        }
    }

    /**
     * @return list<string>
     */
    private static function phpFilesIn(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
