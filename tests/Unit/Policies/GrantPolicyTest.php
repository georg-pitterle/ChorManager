<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Policies\GrantPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Wer einen Beleg einer Förderung zuordnen (markieren) darf.
 */
final class GrantPolicyTest extends TestCase
{
    /**
     * @return array<string, array{array<string, bool>, bool}>
     */
    public static function sessions(): array
    {
        return [
            'Finanzen verwalten' => [['can_manage_finances' => true], true],
            'Finanzen lesen und Förderungen' => [['can_read_finances' => true, 'can_manage_grants' => true], true],
            'nur Förderungen' => [['can_manage_grants' => true], false],
            'nur Finanzen lesen' => [['can_read_finances' => true], false],
            'nichts' => [[], false],
        ];
    }

    /**
     * @param array<string, bool> $session
     */
    #[DataProvider('sessions')]
    public function testCanAssignItem(array $session, bool $expected): void
    {
        $this->assertSame($expected, (new GrantPolicy($session))->canAssignItem());
    }
}
