<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\NewsletterController;
use App\Models\VoiceGroup;
use PHPUnit\Framework\TestCase;

/**
 * Die Empfängerzahl neben dem Newsletter-Formular zählt die gewählte Zielgruppe, jede
 * Person einmal, und weist eine unvollständige Zeile mit Begründung ab.
 *
 * Die Aktion lief in keinem Test: Ein Fehler 500 an dieser Stelle fiel nicht auf.
 */
final class NewsletterRecipientPreviewFeatureTest extends TestCase
{
    use RendersRealPages;

    /**
     * @param list<array<string, mixed>> $audience
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function preview(array $audience): array
    {
        $response = $this->controllerFor(NewsletterController::class, [
            'user_id' => 1,
            'can_manage_newsletters' => true,
        ])->resolveRecipientsPreview(
            $this->makeRequest('POST', '/newsletters/resolve-recipients', ['audience' => $audience]),
            $this->makeResponse()
        );

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    public function testEveryRecipientIsCountedOnce(): void
    {
        $group = VoiceGroup::create(['name' => 'Alt ' . bin2hex(random_bytes(3))]);
        $first = $this->person('Erste');
        $second = $this->person('Zweite');
        $this->person('Unbeteiligt');
        foreach ([$first, $second] as $user) {
            $user->voiceGroups()->attach($group->id);
        }

        [$status, $payload] = $this->preview([
            ['conditions' => ['voice_group' => [(string) $group->id]]],
            ['conditions' => ['user' => [(string) $first->id]]],
        ]);

        $this->assertSame(200, $status);
        $this->assertSame(['count' => 2], $payload);
    }

    public function testAnEmptyRowIsRejectedWithAReason(): void
    {
        [$status, $payload] = $this->preview([['conditions' => []]]);

        $this->assertSame(422, $status);
        $this->assertNotSame('', $payload['errors'][0] ?? '');
        $this->assertArrayNotHasKey('count', $payload);
    }
}
