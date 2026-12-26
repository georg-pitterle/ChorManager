<?php

declare(strict_types=1);

namespace Tooling\PhpStanRules;

use Illuminate\Support\Collection;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

/**
 * `$collection->values()->all()` ergibt eine Liste.
 *
 * `values()` nummeriert neu, doch der Typ einer Collection kennt nur `int` als Schlüssel und
 * vergisst das. Ohne diese Regel meldete PHPStan jede solche Stelle, die `list<…>` zusagt.
 */
final class ValuesAreAList implements DynamicMethodReturnTypeExtension
{
    public function getClass(): string
    {
        return Collection::class;
    }

    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === 'all';
    }

    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): ?Type
    {
        $source = $methodCall->var;
        if (
            !$source instanceof MethodCall
            || !$source->name instanceof Identifier
            || $source->name->toLowerString() !== 'values'
        ) {
            return null;
        }

        $all = $methodReflection->getVariants()[0]->getReturnType();

        return TypeCombinator::intersect($all, new AccessoryArrayListType());
    }
}
