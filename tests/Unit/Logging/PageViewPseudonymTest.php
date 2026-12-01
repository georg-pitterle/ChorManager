<?php

declare(strict_types=1);

namespace Tests\Unit\Logging;

use App\Logging\PageViewPseudonym;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Regel: Die Kennung im Seitenaufruf-Protokoll bleibt innerhalb eines Monats je Person
 * gleich, wechselt mit dem Monat und lässt sich ohne das Geheimnis nicht auf die
 * Benutzer-ID zurückführen.
 *
 * Grund: Die Seitenaufrufe liegen 25 Monate in Loki. Aktive Personen pro Tag, Woche
 * und Monat sollen zählbar sein, ein Jahresprofil einer einzelnen Person nicht.
 */
final class PageViewPseudonymTest extends TestCase
{
    public function testSameUserInSameMonthGetsSameId(): void
    {
        $pseudonym = new PageViewPseudonym('geheim');

        self::assertSame(
            $pseudonym->forUser(7, new DateTimeImmutable('2026-12-01 08:00')),
            $pseudonym->forUser(7, new DateTimeImmutable('2026-12-31 23:59'))
        );
    }

    public function testIdChangesWithTheMonth(): void
    {
        $pseudonym = new PageViewPseudonym('geheim');

        self::assertNotSame(
            $pseudonym->forUser(7, new DateTimeImmutable('2026-12-31 23:59')),
            $pseudonym->forUser(7, new DateTimeImmutable('2027-01-01 00:00'))
        );
    }

    public function testDifferentUsersGetDifferentIds(): void
    {
        $pseudonym = new PageViewPseudonym('geheim');
        $at = new DateTimeImmutable('2026-12-01');

        self::assertNotSame($pseudonym->forUser(7, $at), $pseudonym->forUser(8, $at));
    }

    public function testIdDependsOnTheSecret(): void
    {
        $at = new DateTimeImmutable('2026-12-01');

        self::assertNotSame(
            (new PageViewPseudonym('geheim'))->forUser(7, $at),
            (new PageViewPseudonym('anderes'))->forUser(7, $at)
        );
    }

    public function testWithoutSecretNoIdIsIssued(): void
    {
        // Ohne Geheimnis wäre die Kennung bei wenigen hundert Benutzer-IDs durch
        // bloßes Durchprobieren umkehrbar - dann lieber gar keine.
        self::assertNull((new PageViewPseudonym(''))->forUser(7, new DateTimeImmutable('2026-12-01')));
    }

    public function testIdIsShortHex(): void
    {
        $id = (new PageViewPseudonym('geheim'))->forUser(7, new DateTimeImmutable('2026-12-01'));

        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) $id);
    }
}
