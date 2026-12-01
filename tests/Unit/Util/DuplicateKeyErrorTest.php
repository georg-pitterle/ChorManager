<?php

declare(strict_types=1);

namespace Tests\Unit\Util;

use App\Util\DuplicateKeyError;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Der verletzte eindeutige Index, erkannt an einer Stelle.
 *
 * Die Prüfung stand in vier Fassungen im Code - dreimal `(string) getCode() ===
 * '23000'`, einmal `getCode() == 23000` -, und jede entschied darüber, ob die
 * Maske "Name existiert bereits" sagt oder "Fehler beim Anlegen". Eine Fassung
 * loser als die andere war dabei kein Vorteil, nur ein zweiter Lesefluss.
 */
final class DuplicateKeyErrorTest extends TestCase
{
    public function testRecognizesTheSqlStateAsPdoReportsIt(): void
    {
        // PDO trägt SQLSTATE als Zeichenkette in `code`, nicht als Zahl. Die
        // Eigenschaft ist geschützt, also setzt sie hier eine Unterklasse -
        // genau so, wie der Treiber sie selbst füllt.
        $exception = new class ('Duplicate entry') extends PDOException {
            public function __construct(string $message)
            {
                parent::__construct($message);
                $this->code = '23000';
            }
        };

        $this->assertTrue(DuplicateKeyError::matches($exception));
    }

    /**
     * Illuminates QueryException gibt den Code weiter, den der Treiber gesetzt
     * hat - geprüft wird deshalb der Wert, nicht die Klasse der Ausnahme.
     */
    public function testRecognizesANumericCode(): void
    {
        $this->assertTrue(DuplicateKeyError::matches(new RuntimeException('Duplicate entry', 23000)));
    }

    public function testRejectsAnyOtherCode(): void
    {
        $this->assertFalse(DuplicateKeyError::matches(new RuntimeException('Deadlock', 40001)));
        $this->assertFalse(DuplicateKeyError::matches(new RuntimeException('Gone wrong')));
    }

    /**
     * Keine Teiltreffer: `230001` ist ein anderer Zustand, und ein Vergleich
     * über `str_starts_with()` hätte ihn mitgenommen.
     */
    public function testRejectsACodeThatMerelyStartsTheSameWay(): void
    {
        $this->assertFalse(DuplicateKeyError::matches(new RuntimeException('Anderer Zustand', 230001)));
    }
}
