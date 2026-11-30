<?php

declare(strict_types=1);

namespace Tooling\TwigCsFixer;

use TwigCsFixer\Rules\AbstractSpacingRule;
use TwigCsFixer\Token\Token;
use TwigCsFixer\Token\Tokens;

/**
 * Abstände um `=` (instructions/twig-style.md): ein Vorgabewert eines
 * Makro-Arguments steht ohne Leerzeichen (`match_id=null`), jede andere
 * Zuweisung mit je einem (`{% set x = y %}`).
 *
 * Der Tokenizer von Twig-CS-Fixer liefert beide als OPERATOR_TYPE; den Standard
 * hat .twig-cs-fixer.dist.php deshalb für `=` abgeschaltet. Unterschieden wird
 * hier am Token davor: steht dort der Name eines Makro-Arguments, ist es ein
 * Vorgabewert. Benannte Argumente in Aufrufen sind ein eigener Tokentyp und
 * gehören zu NamedArgumentSpacingRule.
 */
final class AssignmentSpacingRule extends AbstractSpacingRule
{
    protected function getSpaceBefore(int $tokenIndex, Tokens $tokens): ?int
    {
        return $this->expectedSpacing($tokenIndex, $tokens);
    }

    protected function getSpaceAfter(int $tokenIndex, Tokens $tokens): ?int
    {
        return $this->expectedSpacing($tokenIndex, $tokens);
    }

    private function expectedSpacing(int $tokenIndex, Tokens $tokens): ?int
    {
        if (!$tokens->get($tokenIndex)->isMatching(Token::OPERATOR_TYPE, '=')) {
            return null;
        }

        $previous = $tokens->findPrevious(Token::WHITESPACE_TOKENS, $tokenIndex - 1, exclude: true);
        if ($previous !== false && $tokens->get($previous)->isMatching(Token::MACRO_VAR_NAME_TYPE)) {
            return 0;
        }

        return 1;
    }
}
