<?php

declare(strict_types=1);

namespace Tests\Unit\Migrations;

use PHPUnit\Framework\TestCase;

/**
 * Jede öffentliche Zählabfrage einer Migration wird von mindestens einem Test
 * beim Namen genannt.
 *
 * Die Zählung vor einem destruktiven Schritt ist der eigentliche Schutz des
 * Abschnitts: Danach ist der Wert fort, und nachholen lässt sich das nicht,
 * weil Phinx den Lauf bereits in `phinxlog` verbucht hat. Sie ist deshalb nur
 * so viel wert, wie sie wirklich findet - eine Abfrage mit falschem Prädikat
 * zählt null und winkt den Verlust durch.
 *
 * Geprüft wurde das bisher nicht erzwungen. `DestructiveStepNeedsGuardTest`
 * findet, *dass* eine Zählung vor dem Schritt steht, nicht ob sie das Richtige
 * zählt; `DestructiveMigrationGuardTest` lässt die Abfragen gegen
 * Wegwerf-Tabellen laufen, sagt aber im eigenen Kommentar, dass dort früher
 * eine Zahl stand, die "mit jeder neuen Migration veraltete, ohne dass es
 * auffiel", und dass seither allein die Liste der `use`-Zeilen sagt, was
 * geprüft wird. Eine neue Migration mit Zählabfrage konnte also dazukommen,
 * ohne dass etwas meckert - auffallen würde das erst bei einem echten Rückbau,
 * also lange nach der Änderung und im unpassendsten Moment. Gefunden im
 * Review-Lauf 90 (db/migrations), so entschieden in der Nacharbeit dazu.
 *
 * Gleich beim ersten Lauf hat die Regel eine echte Lücke gefunden:
 * `20261113120000::BASELINE_ROLES_SQL` entscheidet, welche Rolle einem sonst
 * rollenlosen Konto nachgesetzt wird, und wurde von keinem Test genannt -
 * geprüft war nur `baselineRoleIdFor()` mit von Hand gefüllten Arrays.
 * `ArchivedElevatedRolesCleanupFeatureTest` führt die Abfrage seither aus.
 *
 * ## Was die Regel erfasst
 *
 * Eine Konstante gilt als Zählabfrage, wenn sie
 *
 * 1. `public const` ist,
 * 2. in `up()`, `down()` oder `change()` über `fetchRow()` oder `fetchAll()`
 *    gelesen wird - auch in `sprintf()` eingewickelt, und
 * 3. in derselben Methode eine `RuntimeException` geworfen wird.
 *
 * Alle drei Bedingungen zusammen sind mechanisch, ohne Rateanteil. Backfill-
 * und Reparatur-Konstanten wie `REPAIR_SQL`, `GRANT_SQL` oder `BACKFILL_SQL`
 * lösen sie nicht aus: Sie werden ausgeführt, nicht gelesen, und führen in
 * keine Exception.
 *
 * ## Warum nur `public const`
 *
 * Weil `/phinx-migration` genau das als Grund für die Sichtbarkeit nennt: Die
 * Abfrage steht als `public const` da, "damit DestructiveMigrationGuardTest
 * genau die Anweisung prüfen kann, die auch läuft". Eine öffentliche
 * Zählabfrage, die kein Test nennt, hat ihren einzigen Grund verloren, öffentlich
 * zu sein.
 *
 * Eine `private const` ist umgekehrt die Aussage, dass die Abfrage von außen
 * nichts zu suchen hat - und die drei, die es heute gibt
 * (`DUPLICATE_NAMES_SQL` in 20261123120000, 20261123130000 und 20261130120000),
 * stehen auch nicht vor einem Datenverlust: Sie zählen doppelte Namen, bevor
 * ein eindeutiger Index angelegt wird. Wäre ihr Prädikat falsch, verweigerte
 * MySQL den Index von selbst; die Zählung macht daraus nur eine Meldung, die
 * sagt, welche Namen zu bereinigen sind. Daten stehen dabei nie auf dem Spiel.
 *
 * Die Regel ist damit umgehbar, indem man eine Zählabfrage `private` schreibt.
 * Das ist hingenommen: Wer das tut, sagt damit, dass die Abfrage nicht von
 * außen geprüft werden soll, und `DestructiveStepNeedsGuardTest` verlangt die
 * Zählung vor dem destruktiven Schritt ohnehin weiter. Der Zweck hier ist, das
 * stille Vergessen zu verhindern, nicht den entschlossenen Umbau.
 */
final class MigrationGuardQueryIsTestedTest extends TestCase
{
    private const MIGRATION_DIR = __DIR__ . '/../../../db/migrations';

    private const TEST_DIR = __DIR__ . '/../..';

    public function testEveryPublicGuardQueryIsNamedByATest(): void
    {
        $guards = self::guardConstants();
        $named = self::constantNamesMentionedInTests();

        $missing = [];
        foreach ($guards as $guard) {
            if (!in_array($guard['constant'], $named, true)) {
                $missing[] = sprintf('%s::%s (%s())', $guard['file'], $guard['constant'], $guard['method']);
            }
        }

        $this->assertSame([], $missing, sprintf(
            "Diese Zählabfragen stehen vor einem Abbruch, werden aber von keinem Test genannt:\n%s\n\n"
            . 'Eine Zählung mit falschem Prädikat zählt null und winkt den Verlust durch - geprüft '
            . 'gehört die Anweisung, die auch läuft. Entweder die Abfrage in einem Test ausführen '
            . '(Muster: DestructiveMigrationGuardTest) oder, wenn sie nicht vor einem Datenverlust '
            . "steht, als `private const` kennzeichnen.\n",
            implode("\n", array_map(static fn (string $m): string => '  - ' . $m, $missing))
        ));
    }

    /**
     * Hält die Regel selbst am Leben: Findet die Suche gar keine Zählabfragen
     * mehr, wäre der Test oben still grün, ohne irgendetwas zu bewachen - genau
     * die Art Fäulnis, aus der er entstanden ist.
     */
    public function testTheSearchStillFindsGuardQueries(): void
    {
        $guards = self::guardConstants();

        $this->assertGreaterThan(
            15,
            count($guards),
            'Die Suche nach Zählabfragen findet fast nichts mehr - vermutlich hat sich die Schreibweise '
            . 'in den Migrationen geändert und das Muster greift nicht mehr.'
        );
    }

    /**
     * Die `public const`, die als Zählabfrage gelesen werden.
     *
     * @return list<array{file: string, constant: string, method: string}>
     */
    private static function guardConstants(): array
    {
        $found = [];

        foreach (glob(self::MIGRATION_DIR . '/*.php') ?: [] as $path) {
            $source = (string) file_get_contents($path);

            preg_match_all('/public const ([A-Z][A-Z0-9_]*)/', $source, $publicMatches);
            $public = $publicMatches[1];
            if ($public === []) {
                continue;
            }

            preg_match_all(
                '/function (up|down|change)\(\): void\s*\{(.*?)\n    \}/s',
                $source,
                $methods,
                PREG_SET_ORDER
            );

            foreach ($methods as $method) {
                [, $name, $body] = $method;
                if (!str_contains($body, 'RuntimeException')) {
                    continue;
                }

                preg_match_all(
                    '/fetch(?:Row|All)\(\s*(?:sprintf\(\s*)?self::([A-Z][A-Z0-9_]*)/',
                    $body,
                    $reads
                );

                foreach (array_unique($reads[1]) as $constant) {
                    if (!in_array($constant, $public, true)) {
                        continue;
                    }

                    $found[] = [
                        'file' => basename($path),
                        'constant' => $constant,
                        'method' => $name,
                    ];
                }
            }
        }

        return $found;
    }

    /**
     * Jeder Konstantenname, der irgendwo unter `tests/` vorkommt.
     *
     * @return list<string>
     */
    private static function constantNamesMentionedInTests(): array
    {
        $names = [];

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::TEST_DIR, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            // Der Wächter selbst zählt nicht mit: Er nennt keine Abfrage beim
            // Namen, und täte er es, würde er sich selbst durchwinken.
            if ($file->getFilename() === basename(__FILE__)) {
                continue;
            }

            preg_match_all('/::([A-Z][A-Z0-9_]*)\b/', (string) file_get_contents($file->getPathname()), $matches);
            foreach ($matches[1] as $name) {
                $names[$name] = true;
            }
        }

        return array_keys($names);
    }
}
