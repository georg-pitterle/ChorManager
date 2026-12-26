<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\PollTextAnswer;
use App\Services\PollVoteException;
use PHPUnit\Framework\TestCase;

/**
 * Die Meldung zur zu langen Antwort nennt eine Zahl, und geprüft wird gegen
 * `PollTextAnswer::MAX_LENGTH`. Standen beide getrennt da, nannte die Meldung
 * nach einer Änderung der Grenze eine Zahl, die nicht mehr gilt - und niemand
 * merkt es, weil die Abweisung selbst weiter richtig ist.
 */
final class PollVoteExceptionNamesTheRealLimitTest extends TestCase
{
    public function testTheMessageNamesTheCheckedLimit(): void
    {
        $this->assertStringContainsString(
            (string) PollTextAnswer::MAX_LENGTH . ' Zeichen',
            (new PollVoteException(PollVoteException::ANSWER_TOO_LONG))->getMessage()
        );
    }
}
