<?php

declare(strict_types=1);

namespace Tests\Unit\Util;

use App\Util\SessionRights;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SessionRightsTest extends TestCase
{
    public function testOneOfSeveralRightsIsEnough(): void
    {
        $rights = SessionRights::of(['can_manage_events' => 1, 'can_manage_polls' => false]);

        $this->assertTrue($rights->has('can_manage_events'));
        $this->assertFalse($rights->has('can_manage_polls'));
        $this->assertTrue($rights->hasAny(['can_manage_polls', 'can_manage_events']));
        $this->assertFalse($rights->hasAny(['can_manage_polls', 'can_manage_users']));
    }

    public function testAnEmptySessionHoldsNothing(): void
    {
        $rights = SessionRights::of([]);

        $this->assertFalse($rights->has('can_manage_users'));
        $this->assertSame(0, $rights->level());
        $this->assertSame([], $rights->voiceGroupIds());
    }

    /** Ein vertippter Name gälte sonst still als fehlendes Recht. */
    public function testAnUnknownRightIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('can_mange_events');

        SessionRights::of(['can_mange_events' => true])->has('can_mange_events');
    }

    public function testVoiceGroupIdsAreIntegers(): void
    {
        $this->assertSame([3, 5], SessionRights::of(['voice_group_ids' => [7 => '3', 9 => 5]])->voiceGroupIds());
    }
}
