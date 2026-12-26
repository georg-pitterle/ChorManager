<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\EvaluationController;
use App\Controllers\ProjectController;
use App\Controllers\SongLibraryController;
use App\Models\Project;
use App\Models\Song;
use App\Models\VoiceGroup;
use PHPUnit\Framework\TestCase;

/**
 * Projektmitglieder, Besetzung und Liedliste zeigen, was gespeichert ist, und bieten nur
 * an, was die Person darf.
 *
 * Die beiden Projektseiten wurden nur als Text durchsucht; die Stimmgruppen-Vertretung
 * auf der Mitgliederseite lief in keinem Test.
 */
final class ProjectCastPagesFeatureTest extends TestCase
{
    use RendersRealPages;

    private Project $project;
    private VoiceGroup $alto;
    private VoiceGroup $bass;

    private function buildCast(): void
    {
        $this->project = Project::create(['name' => 'Besetzung ' . bin2hex(random_bytes(4))]);
        $this->alto = VoiceGroup::create(['name' => 'Alt ' . bin2hex(random_bytes(3))]);
        $this->bass = VoiceGroup::create(['name' => 'Bass ' . bin2hex(random_bytes(3))]);
    }

    /** @param array<string, mixed> $session */
    private function renderMembers(array $session): \DOMXPath
    {
        return $this->page($this->controllerFor(ProjectController::class, $session)->showMembers(
            $this->makeRequest('GET', '/projects/' . $this->project->id . '/members'),
            $this->makeResponse(),
            ['id' => (string) $this->project->id]
        ));
    }

    public function testARepresentativeAddsAndRemovesOnlyTheOwnVoiceGroup(): void
    {
        $this->buildCast();
        $actor = $this->person('Vertretung');
        $ownMember = $this->person('Altistin');
        $foreignMember = $this->person('Bassist');
        $ownCandidate = $this->person('Neue Altistin');
        $foreignCandidate = $this->person('Neuer Bassist');
        foreach ([$actor, $ownMember, $ownCandidate] as $user) {
            $user->voiceGroups()->attach($this->alto->id);
        }
        foreach ([$foreignMember, $foreignCandidate] as $user) {
            $user->voiceGroups()->attach($this->bass->id);
        }
        $this->project->users()->attach([$actor->id, $ownMember->id, $foreignMember->id]);

        $page = $this->renderMembers([
            'user_id' => (int) $actor->id,
            'can_assign_own_voice_group_to_project' => true,
            'voice_group_ids' => [(int) $this->alto->id],
        ]);

        $candidate = '//select[@name="user_id"]//option[@value="%d"]';
        $this->assertSame(1, $this->matchCount($page, sprintf($candidate, $ownCandidate->id)));
        $this->assertSame(0, $this->matchCount($page, sprintf($candidate, $foreignCandidate->id)));

        $remove = '//form[@action="/projects/' . $this->project->id . '/members/%d/remove"]';
        $this->assertSame(1, $this->matchCount($page, sprintf($remove, $ownMember->id)));
        $this->assertSame(0, $this->matchCount($page, sprintf($remove, $foreignMember->id)));
        $this->assertStringContainsString('Bassist', $this->textOf($page, '//table[@id="projectMembersTable"]'));
    }

    public function testAManagerSeesEveryCandidate(): void
    {
        $this->buildCast();
        $actor = $this->person('Verwaltung');
        $candidate = $this->person('Bassist');
        $candidate->voiceGroups()->attach($this->bass->id);

        $page = $this->renderMembers(['user_id' => (int) $actor->id, 'can_manage_project_members' => true]);

        $this->assertSame(1, $this->matchCount($page, '//select[@name="user_id"]//option[@value="' . $candidate->id . '"]'));
    }

    public function testTheCastIsCountedPerVoiceGroup(): void
    {
        $this->buildCast();
        $actor = $this->person('Erste Altistin');
        $second = $this->person('Zweite Altistin', ['is_active' => 0]);
        $bassist = $this->person('Bassist');
        $actor->voiceGroups()->attach($this->alto->id);
        $second->voiceGroups()->attach($this->alto->id);
        $bassist->voiceGroups()->attach($this->bass->id);
        $this->project->users()->attach([$actor->id, $second->id, $bassist->id]);

        $page = $this->page($this->controllerFor(EvaluationController::class, [
            'user_id' => (int) $actor->id,
        ])->projectMembers(
            $this->makeRequest('GET', '/evaluations/project-members', [], [
                'project_id' => (string) $this->project->id,
            ]),
            $this->makeResponse()
        ));

        $this->assertStringStartsWith(
            '3 Mitglieder , davon 1 archiviert',
            $this->textOf($page, '//div[@class="cast-summary"]/p')
        );
        $column = '//section[contains(@class, "cast-column")][header/h2[normalize-space()="%s"]]';
        $alto = sprintf($column, $this->alto->name);
        $this->assertSame('2', $this->textOf($page, $alto . '/header/span'));
        $this->assertSame(2, $this->matchCount($page, $alto . '//li'));
        $this->assertSame('1', $this->textOf($page, sprintf($column, $this->bass->name) . '/header/span'));
        $this->assertSame(0, $this->matchCount($page, '//a[normalize-space()="Mitglieder verwalten"]'));
    }

    public function testTheSongListFollowsTheSearch(): void
    {
        $actor = $this->person('Notenwart');
        $suffix = bin2hex(random_bytes(4));
        $match = Song::create(['title' => 'Abendlied ' . $suffix, 'created_by_user_id' => $actor->id]);
        $other = Song::create(['title' => 'Morgenlied ' . $suffix, 'created_by_user_id' => $actor->id]);

        $page = $this->page($this->controllerFor(SongLibraryController::class, [
            'user_id' => (int) $actor->id,
            'can_manage_song_library' => true,
        ])->index(
            $this->makeRequest('GET', '/song-library', [], ['search' => 'Abendlied ' . $suffix]),
            $this->makeResponse()
        ));

        $link = '//a[starts-with(@href, "/song-library/%d")]';
        $this->assertGreaterThan(0, $this->matchCount($page, sprintf($link, $match->id)));
        $this->assertSame(0, $this->matchCount($page, sprintf($link, $other->id)));
    }

    public function testTheCastOfAForeignProjectIsRefused(): void
    {
        $foreign = Project::create(['name' => 'Fremd ' . bin2hex(random_bytes(3))]);

        $response = $this->controllerFor(EvaluationController::class, [
            'user_id' => (int) $this->person('Mitglied')->id,
        ])->projectMembers(
            $this->makeRequest('GET', '/evaluations/project-members', [], ['project_id' => (string) $foreign->id]),
            $this->makeResponse()
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringNotContainsString($foreign->name, (string) $response->getBody());
    }
}
