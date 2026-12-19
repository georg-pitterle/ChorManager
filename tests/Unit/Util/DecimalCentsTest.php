<?php

declare(strict_types=1);

namespace Tests\Unit\Util;

use App\Util\DecimalCents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DecimalCentsTest extends TestCase
{
    /** @return array<string, array{string, int}> */
    public static function amounts(): array
    {
        return [
            'zehn Cent' => ['0.10', 10],
            'negativ' => ['-12.05', -1205],
            'groß' => ['1234567.89', 123456789],
            'ganze Zahl' => ['5', 500],
            'eine Stelle' => ['5.5', 550],
            'aufrunden' => ['0.005', 1],
            'abrunden' => ['0.004', 0],
            'ohne Ganzzahl' => ['.5', 50],
        ];
    }

    #[DataProvider('amounts')]
    public function testParse(string $amount, int $cents): void
    {
        $this->assertSame($cents, DecimalCents::parse($amount));
    }

    public function testFormatRoundTripsAndPadsAndKeepsSign(): void
    {
        $this->assertSame('0.05', DecimalCents::format(5));
        $this->assertSame('-12.05', DecimalCents::format(-1205));
        $this->assertSame('-0.50', DecimalCents::format(-50));
        $this->assertSame('1234567.89', DecimalCents::format(123456789));
        $this->assertSame('0.00', DecimalCents::format(0));
    }

    /** @return array<string, array{int, int, int}> */
    public static function shares(): array
    {
        return [
            'halber Cent auf' => [1, 50, 1],
            'glatt' => [720001, 50, 360001],
            'negativ halber Cent weg von null' => [-150, 50, -75],
            'negativ halber Cent klein' => [-1, 50, -1],
            'negativ abrunden Richtung null' => [-149, 33, -49],
            'hundert Prozent' => [-1234, 100, -1234],
            'null' => [0, 50, 0],
        ];
    }

    #[DataProvider('shares')]
    public function testShareRoundsCommerciallyHalfAwayFromZero(int $cents, int $percent, int $expected): void
    {
        $this->assertSame($expected, DecimalCents::share($cents, $percent));
    }

    public function testGarbageIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DecimalCents::parse('abc');
    }
}
