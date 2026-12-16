<?php

declare(strict_types=1);

namespace Tests\Unit\Util;

use App\Util\DurationFormat;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Dauer eines Lieds oder Programmpunkts: Eingabe als Minuten:Sekunden oder ganze
 * Minuten, Anzeige als m:ss, Gesamtdauer eines Programms als "1:32 h".
 */
final class DurationFormatTest extends TestCase
{
    public function testParsesMinutesAndSeconds(): void
    {
        $this->assertSame(210, DurationFormat::parse('3:30'));
        $this->assertSame(45, DurationFormat::parse(' 0:45 '));
    }

    public function testWholeMinutesAreMinutes(): void
    {
        $this->assertSame(240, DurationFormat::parse('4'));
    }

    public function testEmptyInputMeansNotGiven(): void
    {
        $this->assertNull(DurationFormat::parse(''));
        $this->assertNull(DurationFormat::parse('   '));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidInputs(): array
    {
        return [
            'Sekunden über 59' => ['3:75'],
            'negativ' => ['-1'],
            'Text' => ['abc'],
            'Dezimalkomma' => ['3,5'],
            'zehn Stunden' => ['600:00'],
        ];
    }

    #[DataProvider('invalidInputs')]
    public function testRejectsInvalidInput(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Dauer bitte als Minuten:Sekunden angeben, z. B. 3:30.');

        DurationFormat::parse($input);
    }

    public function testFormatsSeconds(): void
    {
        $this->assertSame('3:30', DurationFormat::format(210));
        $this->assertSame('62:00', DurationFormat::format(3720));
        $this->assertSame('0:05', DurationFormat::format(5));
        $this->assertSame('nicht angegeben', DurationFormat::format(null));
    }

    /** In der Ablaufliste darf eine Dauer nie wie eine Uhrzeit aussehen ("15:00"). */
    public function testLabelsCarryTheirUnit(): void
    {
        $this->assertSame('15 min', DurationFormat::label(900));
        $this->assertSame('3:30 min', DurationFormat::label(210));
        $this->assertSame('0:05 min', DurationFormat::label(5));
        $this->assertSame('nicht angegeben', DurationFormat::label(null));
    }

    public function testFormatsTotals(): void
    {
        $this->assertSame('1:32 h', DurationFormat::total(5520));
        $this->assertSame('30 min', DurationFormat::total(1800));
        $this->assertSame('1:00 h', DurationFormat::total(3600));
        $this->assertSame('0 min', DurationFormat::total(0));
    }

    public function testFormatAndParseRoundTrip(): void
    {
        $max = DurationFormat::MAX_SECONDS;

        $this->assertSame($max, DurationFormat::parse(DurationFormat::format($max)));
    }
}
