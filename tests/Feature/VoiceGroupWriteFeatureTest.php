<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\VoiceGroupController;
use App\Models\SubVoice;
use App\Models\VoiceGroup;
use PHPUnit\Framework\TestCase;

/**
 * Eine Unterstimme gehört zu ihrer Stimmgruppe, und ihr Name ist nur innerhalb dieser
 * Gruppe eindeutig.
 */
final class VoiceGroupWriteFeatureTest extends TestCase
{
    use RendersRealPages;

    private function createSubVoice(VoiceGroup $group, string $name): void
    {
        $this->assertRedirect($this->controllerFor(VoiceGroupController::class, [])->createSubVoice(
            $this->makeRequest('POST', '/', ['name' => $name]),
            $this->makeResponse(),
            ['id' => (string) $group->id]
        ), '/voice-groups');
    }

    /** @return list<string> */
    private function subVoicesOf(VoiceGroup $group): array
    {
        return SubVoice::where('voice_group_id', $group->id)->orderBy('name')->pluck('name')->all();
    }

    /** Ohne die Prüfung wiese erst die Datenbank den Namen ab, mit einer nichtssagenden Meldung. */
    private function assertDuplicateIsExplained(): void
    {
        $this->assertStringContainsString(
            'Es gibt in dieser Stimmgruppe bereits eine Unterstimme mit diesem Namen.',
            (string) json_encode($_SESSION, JSON_UNESCAPED_UNICODE)
        );
    }

    public function testTheSameSubVoiceNameIsAllowedOncePerGroup(): void
    {
        [$first, $second] = array_map(
            static fn (string $name): VoiceGroup => VoiceGroup::create(['name' => $name . ' ' . bin2hex(random_bytes(3))]),
            ['Sopran', 'Tenor']
        );

        $this->createSubVoice($first, 'Eins');
        $this->createSubVoice($first, 'Eins');
        $this->assertDuplicateIsExplained();
        $this->createSubVoice($first, 'Zwei');
        $this->createSubVoice($second, 'Eins');

        $this->assertSame(['Eins', 'Zwei'], $this->subVoicesOf($first));
        $this->assertSame(['Eins'], $this->subVoicesOf($second));
    }

    public function testRenamingRespectsTheSameLimit(): void
    {
        $group = VoiceGroup::create(['name' => 'Alt ' . bin2hex(random_bytes(3))]);
        $this->createSubVoice($group, 'Eins');
        $this->createSubVoice($group, 'Zwei');
        $second = SubVoice::where('voice_group_id', $group->id)->where('name', 'Zwei')->firstOrFail();
        $rename = fn (string $name) => $this->controllerFor(VoiceGroupController::class, [])->updateSubVoice(
            $this->makeRequest('POST', '/', ['name' => $name]),
            $this->makeResponse(),
            ['id' => (string) $group->id, 'sub_id' => (string) $second->id]
        );

        $rename('Eins');
        $this->assertDuplicateIsExplained();
        $this->assertSame(['Eins', 'Zwei'], $this->subVoicesOf($group));

        $rename('Drei');
        $this->assertSame(['Drei', 'Eins'], $this->subVoicesOf($group));
    }
}
