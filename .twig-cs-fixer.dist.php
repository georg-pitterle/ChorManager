<?php

declare(strict_types=1);

use Tooling\TwigCsFixer\AssignmentSpacingRule;
use Tooling\TwigCsFixer\DoubleQuoteRule;
use TwigCsFixer\Config\Config;
use TwigCsFixer\File\Finder;
use TwigCsFixer\Rules\Literal\SingleQuoteRule;
use TwigCsFixer\Rules\Operator\OperatorSpacingRule;
use TwigCsFixer\Ruleset\Ruleset;
use TwigCsFixer\Standard\TwigCsFixer;

// Einziger Twig-Prüfer des Projekts: `composer twigcs` prüft, `composer twigcbf`
// korrigiert. Projektregeln stehen in instructions/twig-style.md; die beiden
// eigenen Regeln unter tools/TwigCsFixer/ decken ab, was der Standard nicht kann.
$ruleset = new Ruleset();
$ruleset->addStandard(new TwigCsFixer());

// Projektstandard sind doppelte Anführungszeichen: SingleQuoteRule raus,
// DoubleQuoteRule rein.
$ruleset->removeRule(SingleQuoteRule::class);
$ruleset->addRule(new DoubleQuoteRule());

// Der Standard kann einen Makro-Vorgabewert (`match_id=null`) nicht von einer
// Zuweisung (`{% set x = y %}`) unterscheiden. Er prüft `=` deshalb gar nicht;
// beide Fälle übernimmt AssignmentSpacingRule.
$ruleset->overrideRule(new OperatorSpacingRule(
    beforeOverride: ['=' => null],
    afterOverride: ['=' => null],
));
$ruleset->addRule(new AssignmentSpacingRule());

return (new Config('ChorManager Twig'))
    ->setRuleset($ruleset)
    ->setFinder((new Finder())->in(__DIR__ . '/templates'));
