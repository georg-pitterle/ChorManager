<?php

declare(strict_types=1);

namespace Tests\Unit\TestSuite;

use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Wächter gegen einen Rückfall: `Collection::map()` bekommt in `src/` nie einen
 * Funktionsnamen als Zeichenkette, sondern immer eine Closure mit einem Parameter.
 *
 * Anlass: `Collection::map()` ruft den Rückruf mit Wert **und** Schlüssel auf. Bei
 * `->map('intval')` ist der Schlüssel damit die Zahlenbasis - aus der zweiten Id einer
 * Liste wird `intval($id, 1)`, aus der dritten `intval($id, 2)`. Mit Zeichenketten aus
 * dem Treiber ergibt das lautlos falsche Kennungen, ohne Fehler und ohne Hinweis;
 * `->map('trim')` reicht den Schlüssel genauso als Zeichenliste weiter. Dass es bisher
 * gutging, lag allein daran, dass der MySQL-Treiber hier echte Integer liefert und
 * `intval()` die Basis bei Nicht-Zeichenketten ignoriert. Die Warnung stand seit Lauf 74
 * in `ProjectQuery::getUserVoiceGroupIds()`, während acht Stellen in `src/` genau das
 * taten - geprüft hat es niemand. Entschieden in der Antwort auf Lauf 109.
 *
 * Nur `src/`: In Tests fällt eine verdrehte Kennung sofort als roter Lauf auf, im Betrieb
 * landet sie in der Datenbank oder in einer Rechteprüfung.
 *
 * Der Wächter liest nur Dateien und braucht selbst keine Datenbank.
 */
final class CollectionMapNeverTakesAFunctionNameTest extends TestCase
{
    /**
     * @return list<string> Pfade relativ zum Projektverzeichnis.
     */
    private function scannedFiles(): array
    {
        $root = dirname(__DIR__, 3);
        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/src')
        );

        foreach ($iterator as $file) {
            $path = str_replace(DIRECTORY_SEPARATOR, '/', (string) $file);

            if (!str_ends_with($path, '.php')) {
                continue;
            }

            $files[] = ltrim(str_replace(str_replace(DIRECTORY_SEPARATOR, '/', $root), '', $path), '/');
        }

        sort($files);

        return $files;
    }

    /**
     * Ohne Kommentare, denn ProjectQuery::getUserVoiceGroupIds() erklärt die Falle und
     * nennt dabei das verbotene Muster selbst. Ein Wächter, der die Erklärung seiner
     * eigenen Regel anzeigt, wäre nicht zu befolgen.
     */
    private function withoutComments(string $content): string
    {
        $code = '';

        foreach (token_get_all($content) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }

    public function testNoProductionCodePassesAFunctionNameToMap(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];

        foreach ($this->scannedFiles() as $path) {
            $code = $this->withoutComments((string) file_get_contents($root . '/' . $path));

            if (preg_match('/->map\(\s*[\'"][A-Za-z_][A-Za-z0-9_\\\\]*[\'"]\s*\)/', $code) === 1) {
                $offenders[] = $path;
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "Diese Dateien geben Collection::map() einen Funktionsnamen statt einer Closure"
                . " mit einem Parameter:\n" . implode("\n", $offenders)
        );
    }

    /**
     * Die Gegenprobe zur Regel: Sie belegt, dass der Rückruf wirklich den Schlüssel als
     * zweites Argument bekommt. Ohne sie stünde oben eine Behauptung, die niemand mehr
     * nachvollziehen kann, sobald sich das Verhalten von Illuminate ändert.
     */
    public function testMapHandsTheKeyToTheCallbackAsSecondArgument(): void
    {
        $ids = new Collection(['10', '11', '12']);

        // Schlüssel 1 wird zur Basis 1, Schlüssel 2 zur Basis 2 - "11" und "12" kommen
        // deshalb als 0 und 1 zurück statt als 11 und 12.
        self::assertSame([10, 0, 1], $ids->map('intval')->all());

        // Mit einer Closure, die nur den Wert nimmt, stimmt es.
        self::assertSame([10, 11, 12], $ids->map(static fn ($id): int => (int) $id)->all());
    }

    public function testTheGuardActuallyScansTheSourceTree(): void
    {
        $files = $this->scannedFiles();

        // Ohne diese Gegenprobe bliebe der Wächter auch dann grün, wenn er nach einer
        // Umbenennung gar keine Datei mehr fände.
        $this->assertGreaterThan(200, count($files), 'Der Wächter findet src/ nicht mehr.');
        $this->assertContains('src/Queries/ProjectQuery.php', $files);
    }
}
