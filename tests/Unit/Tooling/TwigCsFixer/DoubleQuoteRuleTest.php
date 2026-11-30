<?php

declare(strict_types=1);

namespace Tests\Unit\Tooling\TwigCsFixer;

use Tooling\TwigCsFixer\DoubleQuoteRule;
use TwigCsFixer\Test\AbstractRuleTestCase;

/**
 * Projektregel aus instructions/twig-style.md: Zeichenketten in Twig stehen in
 * doppelten Anführungszeichen. Ausnahme ist eine Zeichenkette, die selbst ein
 * doppeltes Anführungszeichen enthält - dort wäre die einfache Form lesbarer
 * als ein Escape. `#{` muss beim Umschreiben maskiert werden, sonst würde es in
 * der doppelten Form zur Interpolation.
 */
final class DoubleQuoteRuleTest extends AbstractRuleTestCase
{
    public function testSingleQuotedStringsAreRewritten(): void
    {
        $this->checkRule(new DoubleQuoteRule(), [
            'DoubleQuote.Error:1:4' => 'String should be declared with double quotes.',
            'DoubleQuote.Error:3:4' => 'String should be declared with double quotes.',
            'DoubleQuote.Error:5:4' => 'String should be declared with double quotes.',
            'DoubleQuote.Error:6:12' => 'String should be declared with double quotes.',
            'DoubleQuote.Error:6:39' => 'String should be declared with double quotes.',
        ]);
    }
}
