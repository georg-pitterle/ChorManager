<?php

declare(strict_types=1);

namespace Tests\Unit\Util;

use App\Util\InputValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InputValidatorTest extends TestCase
{
    /** @param list<int> $expected */
    #[DataProvider('idListProvider')]
    public function testIdListKeepsOnlyIds(mixed $value, array $expected): void
    {
        $this->assertSame($expected, InputValidator::idList($value));
    }

    /** @return iterable<string, array{0: mixed, 1: list<int>}> */
    public static function idListProvider(): iterable
    {
        yield 'Auswahl' => [['3', '5'], [3, 5]];
        yield 'einzelner Wert' => ['3', [3]];
        yield 'nichts' => [null, []];
        yield 'Unsinn, Null und Negatives' => [['x', '0', '-2', '7', '7'], [7]];
        // (int) ['x'] wäre 1 und damit eine gültige Kennung.
        yield 'verschachtelt' => [['a' => ['x'], 'b' => '4'], [4]];
    }

    #[DataProvider('yearProvider')]
    public function testYearFallsBackToTheOfferedOne(mixed $value, int $expected): void
    {
        $this->assertSame($expected, InputValidator::year($value, 2026));
    }

    /** @return iterable<string, array{0: mixed, 1: int}> */
    public static function yearProvider(): iterable
    {
        yield 'gewählt' => ['2024', 2024];
        yield 'fehlt' => [null, 2026];
        yield 'zu groß' => ['99999999999999999999', 2026];
        yield 'kein Jahr' => ['x', 2026];
        yield 'Liste' => [['2024'], 2026];
    }
}
