<?php

declare(strict_types=1);

namespace Tooling\TwigCsFixer;

use TwigCsFixer\Rules\AbstractFixableRule;
use TwigCsFixer\Token\Token;
use TwigCsFixer\Token\Tokens;

/**
 * Zeichenketten in Twig stehen in doppelten Anführungszeichen
 * (instructions/twig-style.md).
 *
 * Twig-CS-Fixer bringt nur das Gegenstück mit (SingleQuoteRule). Eine
 * Zeichenkette, die selbst ein doppeltes Anführungszeichen enthält, bleibt
 * einfach gequotet: dort wäre ein Escape schlechter lesbar als die Ausnahme.
 */
final class DoubleQuoteRule extends AbstractFixableRule
{
    protected function process(int $tokenIndex, Tokens $tokens): void
    {
        $token = $tokens->get($tokenIndex);
        if (!$token->isMatching(Token::STRING_TYPE)) {
            return;
        }

        $value = $token->getValue();
        if (!str_starts_with($value, '\'')) {
            return;
        }

        $content = substr($value, 1, -1);
        if (str_contains($content, '"')) {
            return;
        }

        $fixer = $this->addFixableError('String should be declared with double quotes.', $token);
        if ($fixer === null) {
            return;
        }

        // In der doppelten Form ist `\'` überflüssig, und `#{` würde zur
        // Interpolation - es muss als `\#{` stehen bleiben.
        $content = str_replace(['\\\'', '#{'], ['\'', '\\#{'], $content);
        $fixer->replaceToken($tokenIndex, '"' . $content . '"');
    }
}
