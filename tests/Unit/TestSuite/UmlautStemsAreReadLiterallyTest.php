<?php

declare(strict_types=1);

namespace Tests\Unit\TestSuite;

use PHPUnit\Framework\TestCase;

/**
 * Die Wortstämme der Umlaut-Regel stehen in einer einzigen Datei, gelesen von zwei
 * Stellen: dem Hook `.claude/hooks/check-german-umlauts.sh` vor dem Schreiben und
 * `bin/check_german_umlauts_repo.php` über den Bestand.
 *
 * Das PHP-Skript sucht wörtlich (`preg_quote`). Der Hook tat das bis Review-Lauf 120
 * nicht: Er suchte mit `grep -niE`, also als regulärer Ausdruck. Solange in der Liste
 * nur Buchstaben stehen, antworten beide gleich - ein Sonderzeichen in einem Stamm
 * hätte die beiden Netze still auseinanderlaufen lassen, und zwar in die schlechtere
 * Richtung: Der Hook, der vor dem Schreiben greift, hätte anders gesucht als die
 * Prüfung, die den Bestand grün meldet.
 *
 * Dieser Wächter hält beide Hälften der Vereinbarung fest: Der Hook sucht mit `-F`,
 * und die Liste enthält nichts, dessen Bedeutung von dieser Wahl abhinge.
 */
final class UmlautStemsAreReadLiterallyTest extends TestCase
{
    /** Zeichen, die als regulärer Ausdruck etwas anderes bedeuten als wörtlich. */
    private const REGEX_METACHARACTERS = '.\\+*?[^]$(){}=!<>|:-#/';

    public function testNoStemDependsOnBeingReadAsARegex(): void
    {
        $violations = [];
        foreach ($this->stems() as $lineNumber => $stem) {
            $found = array_values(array_unique(array_filter(
                str_split(self::REGEX_METACHARACTERS),
                static fn (string $character): bool => str_contains($stem, $character)
            )));

            if ($found !== []) {
                $violations[] = sprintf('Zeile %d ("%s"): %s', $lineNumber, $stem, implode(' ', $found));
            }
        }

        self::assertSame([], $violations, implode("\n", array_merge(
            ['Ein Wortstamm enthält Sonderzeichen eines regulären Ausdrucks.'],
            $violations,
            ['Gesucht wird auf beiden Seiten wörtlich - siehe bin/check_german_umlauts_repo.php.']
        )));
    }

    public function testTheHookSearchesTheListAsFixedStrings(): void
    {
        $hook = (string) file_get_contents($this->root() . '/.claude/hooks/check-german-umlauts.sh');

        self::assertStringContainsString(
            'grep -niF -f "$PATTERN_FILE"',
            $hook,
            'Der Hook muss die Wortstämme wörtlich suchen (-F), wie bin/check_german_umlauts_repo.php.'
        );
    }

    /**
     * Die Stämme mit ihrer Zeilennummer, damit ein Befund auffindbar ist.
     *
     * @return array<int, string>
     */
    private function stems(): array
    {
        $lines = (array) file(
            $this->root() . '/.claude/hooks/check-german-umlauts.patterns',
            FILE_IGNORE_NEW_LINES
        );

        $stems = [];
        foreach ($lines as $index => $line) {
            $stem = trim((string) $line);
            if ($stem !== '') {
                $stems[$index + 1] = $stem;
            }
        }

        self::assertNotSame([], $stems, 'Die Liste der Wortstämme ist leer.');

        return $stems;
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
