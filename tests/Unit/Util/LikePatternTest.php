<?php

declare(strict_types=1);

namespace Tests\Unit\Util;

use App\Util\LikePattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Wie ein Suchbegriff zu einem LIKE-Muster wird.
 *
 * Im Suchfeld sind "%" und "_" gesuchte Zeichen und keine Muster: Unmaskiert traf
 * die Suche nach "100%" auch "1000", und ein "_" stand für ein beliebiges Zeichen -
 * die Trefferliste war breiter als die Eingabe. Die Maskierung stand dreimal
 * wortgleich da (SongQuery::forIndex(), FileSearchService::search(),
 * MailQueueAdminService), jede mit einem Kommentar, der auf die beiden anderen
 * verwies. Solange die Abschriften übereinstimmten, blieb jeder Test grün; der
 * Fehler entsteht erst bei der nächsten Änderung, die eine davon vergisst.
 */
final class LikePatternTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function terms(): array
    {
        return [
            'gewöhnlicher Begriff' => ['Advent', '%Advent%'],
            'Prozentzeichen bleibt ein Zeichen' => ['100%', '%100\\%%'],
            'Unterstrich bleibt ein Zeichen' => ['mein_lied', '%mein\\_lied%'],
            'Rückstrich wird selbst maskiert' => ['a\\b', '%a\\\\b%'],
            'leerer Begriff trifft alles' => ['', '%%'],
        ];
    }

    #[DataProvider('terms')]
    public function testTheTermBecomesAContainsPattern(string $term, string $expected): void
    {
        self::assertSame($expected, LikePattern::contains($term));
    }

    /**
     * Der Wächter zur Regel: Wer ein LIKE-Muster baut, ruft die eine Stelle auf.
     *
     * Gesucht wird nach `addcslashes` im Quelltext - die Funktion ist im Projekt
     * allein für diesen Zweck da. Eine neue vierte Abschrift fällt damit auf,
     * statt erst dann, wenn sie sich von den übrigen unterscheidet.
     */
    public function testNoSourceBuildsItsOwnPattern(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];

        $directory = new \RecursiveDirectoryIterator($root . '/src');
        foreach (new \RecursiveIteratorIterator($directory) as $file) {
            /** @var \SplFileInfo $file */
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relativePath = substr((string) $file->getPathname(), strlen($root) + 1);
            if ($relativePath === 'src/Util/LikePattern.php') {
                continue;
            }

            if (str_contains((string) file_get_contents((string) $file->getPathname()), 'addcslashes')) {
                $offenders[] = $relativePath;
            }
        }

        sort($offenders);

        self::assertSame([], $offenders, 'Stattdessen LikePattern::contains() aufrufen.');
    }
}
