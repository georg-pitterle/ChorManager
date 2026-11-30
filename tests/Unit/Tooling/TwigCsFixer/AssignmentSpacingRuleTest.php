<?php

declare(strict_types=1);

namespace Tests\Unit\Tooling\TwigCsFixer;

use Tooling\TwigCsFixer\AssignmentSpacingRule;
use TwigCsFixer\Test\AbstractRuleTestCase;

/**
 * Projektregel aus instructions/twig-style.md: Vorgabewerte von Makro-Argumenten
 * stehen ohne Leerzeichen um `=` (`match_id=null`), eine Zuweisung mit
 * `{% set %}` mit je einem (`{% set x = y %}`). Der Standard von Twig-CS-Fixer
 * unterscheidet die beiden nicht; die Prüfung von `=` ist dort deshalb
 * abgeschaltet und liegt allein bei dieser Regel.
 */
final class AssignmentSpacingRuleTest extends AbstractRuleTestCase
{
    public function testSetUsesOneSpaceAndMacroDefaultsNone(): void
    {
        $this->checkRule(new AssignmentSpacingRule(), [
            'AssignmentSpacing.After:2:9' => 'Expecting 1 whitespace after "="; found 0.',
            'AssignmentSpacing.Before:2:9' => 'Expecting 1 whitespace before "="; found 0.',
            'AssignmentSpacing.After:3:11' => 'Expecting 1 whitespace after "="; found 2.',
            'AssignmentSpacing.Before:3:11' => 'Expecting 1 whitespace before "="; found 2.',
            'AssignmentSpacing.After:4:37' => 'Expecting 0 whitespace after "="; found 1.',
            'AssignmentSpacing.Before:4:37' => 'Expecting 0 whitespace before "="; found 1.',
        ]);
    }
}
