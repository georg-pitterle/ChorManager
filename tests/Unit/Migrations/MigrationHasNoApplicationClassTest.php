<?php

declare(strict_types=1);

namespace Tests\Unit\Migrations;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Eine Migration hält ihre Werte selbst, sie liest sie nicht aus `src/`.
 *
 * Eine Migration ist eine Aussage über einen Zeitpunkt: Sie beschreibt den
 * Schritt vom Schema davor zum Schema danach, und dieser Schritt steht fest,
 * sobald sie einmal gelaufen ist. Eine Klasse aus `src/` ändert sich dagegen
 * weiter. Bindet eine Migration so eine Klasse ein, verschiebt sich
 * nachträglich, was sie tut - und zwar nur auf Installationen, die sie noch vor
 * sich haben.
 *
 * Gefunden im rotierenden Review-Lauf 104 an
 * 20261027120000_store_implied_role_permissions: Sie las
 * `Role::IMPLIED_PERMISSIONS` zur Laufzeit und baute daraus ihre
 * UPDATE-Anweisungen. Käme dort ein drittes Paar dazu, dessen Spalte erst eine
 * spätere Migration anlegt, liefe diese alte Migration auf einer frischen
 * Installation gegen eine Spalte, die es an ihrer Stelle der Kette noch nicht
 * gibt - `phinx migrate` bräche ab. Bestehende Installationen merkten nichts
 * davon, weil die Migration dort längst verbucht ist. Betroffen wären also
 * genau neue Installationen und die Testdatenbank.
 *
 * Alle übrigen 138 Migrationen frieren ihre Werte als eigene Konstante ein -
 * 20261210030000 schreibt die vier Takte wörtlich hin, statt
 * `EventSeries::FREQUENCIES` zu laden, und nennt die Modellkonstante nur im
 * Kommentar. Genau diese Linie hält der Test fest.
 *
 * Der Kommentar bleibt frei: Er darf und soll die Klasse nennen, von der die
 * Werte abgeschrieben sind. Geprüft wird deshalb der Code ohne Kommentare.
 */
final class MigrationHasNoApplicationClassTest extends TestCase
{
    private const MIGRATION_DIR = __DIR__ . '/../../../db/migrations';

    /**
     * @return array<string, array{0: string}>
     */
    public static function migrationFileProvider(): array
    {
        $files = glob(self::MIGRATION_DIR . '/*.php');
        self::assertNotFalse($files, 'Das Migrationsverzeichnis ist nicht lesbar.');
        self::assertNotEmpty($files, 'Es wurde keine Migration gefunden.');

        $cases = [];
        foreach ($files as $file) {
            $cases[basename($file)] = [$file];
        }

        return $cases;
    }

    #[DataProvider('migrationFileProvider')]
    public function testNoMigrationReferencesAClassFromSrc(string $file): void
    {
        $references = self::applicationReferencesIn(self::codeWithoutComments($file));

        $this->assertSame(
            [],
            $references,
            basename($file) . ' bindet ' . implode(', ', $references) . ' aus src/ ein. Eine Migration '
                . 'hält ihre Werte als eigene Konstante; die Klasse gehört in den Kommentar, nicht in den Code.'
        );
    }

    /**
     * Der Quelltext ohne Kommentare und Docblocks.
     *
     * Ohne diesen Schritt schlüge der Test an jeder Migration an, die ihre
     * Herkunft ordentlich dokumentiert - und das ist hier die Mehrheit.
     */
    private static function codeWithoutComments(string $file): string
    {
        $source = file_get_contents($file);
        self::assertNotFalse($source, $file . ' ist nicht lesbar.');

        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }

    /**
     * Jeder Name aus dem Namensraum `App`, gleich ob als `use`-Zeile oder
     * vollständig qualifiziert mitten im Code.
     *
     * @return list<string>
     */
    private static function applicationReferencesIn(string $code): array
    {
        preg_match_all('/\\\\?App\\\\[A-Za-z0-9_\\\\]+/', $code, $matches);

        return array_values(array_unique(array_map(
            static fn (string $name): string => ltrim($name, '\\'),
            $matches[0]
        )));
    }
}
