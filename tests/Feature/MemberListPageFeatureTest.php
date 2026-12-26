<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ProfileController;
use App\Controllers\UserController;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubVoice;
use App\Models\User;
use App\Models\VoiceGroup;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestContainer;

/**
 * Die Mitgliederliste zeigt die richtigen Personen und je Zeile nur die Knöpfe, die
 * auch durchgehen.
 *
 * `users/manage.twig` wurde an 110 Stellen als Text durchsucht, aber nie gerendert.
 */
final class MemberListPageFeatureTest extends TestCase
{
    use RendersRealPages;

    /**
     * @param array<string, mixed> $session
     * @param array<string, string> $query
     */
    private function renderList(array $session, array $query = []): \DOMXPath
    {
        return $this->page($this->controllerFor(UserController::class, $session)->index(
            $this->makeRequest('GET', '/users', [], $query),
            $this->makeResponse()
        ));
    }

    /** @return array<string, mixed> */
    private function manager(User $actor): array
    {
        return [
            'user_id' => (int) $actor->id,
            'can_manage_users' => true,
            'can_edit_users' => true,
            'role_level' => 100,
        ];
    }

    private function row(User $user): string
    {
        return '//table[@id="usersTable"]/tbody/tr[td[contains(@class, "user-cell-email")]'
            . '[normalize-space()="' . $user->email . '"]]';
    }

    public function testAManagerSeesActiveMembersWithVoiceAndRole(): void
    {
        $actor = $this->person('Verwalterin');
        $member = $this->person('Sängerin');
        $archived = $this->person('Ehemalige', ['is_active' => 0]);
        $group = VoiceGroup::create(['name' => 'Alt ' . bin2hex(random_bytes(3))]);
        $member->voiceGroups()->attach($group->id);
        $role = Role::create(['name' => 'Notenwart ' . bin2hex(random_bytes(3)), 'hierarchy_level' => 30]);
        $member->roles()->attach($role->id);

        $page = $this->renderList($this->manager($actor));

        $this->assertSame('Mitglieder', $this->textOf($page, '//h1'));
        $row = $this->row($member);
        $this->assertStringContainsString('Sängerin', $this->textOf($page, $row . '/td[@data-label="Name"]'));
        $this->assertStringContainsString($role->name, $this->textOf($page, $row . '/td[@data-label="Name"]'));
        $this->assertSame($group->name, $this->textOf($page, $row . '/td[@data-label="Stimme"]'));
        $this->assertSame(0, $this->matchCount($page, $this->row($archived)));
    }

    /** Wer einer Untergruppe angehört, steht mit ihr da, in der Liste wie im eigenen Profil. */
    public function testTheSubVoiceIsShownInTheListAndTheProfile(): void
    {
        $actor = $this->person('Verwalterin');
        $member = $this->person('Sängerin');
        $group = VoiceGroup::create(['name' => 'Alt ' . bin2hex(random_bytes(3))]);
        $subVoice = SubVoice::create(['name' => 'Tief ' . bin2hex(random_bytes(3)), 'voice_group_id' => $group->id]);
        $member->voiceGroups()->attach($group->id, ['sub_voice_id' => $subVoice->id]);

        $list = $this->renderList($this->manager($actor));
        $profile = $this->page($this->controllerFor(ProfileController::class, ['user_id' => (int) $member->id])->index(
            $this->makeRequest('GET', '/profile'),
            $this->makeResponse()
        ));

        $this->assertSame($subVoice->name, $this->textOf($list, $this->row($member) . '/td[@data-label="Stimme"]'));
        $this->assertSame(
            1,
            $this->matchCount($profile, '//small[normalize-space()="(' . $subVoice->name . ')"]')
        );
    }

    public function testTheOwnRowCannotBeArchivedOrInvited(): void
    {
        $actor = $this->person('Verwalterin');
        $member = $this->person('Sänger');

        $page = $this->renderList($this->manager($actor));

        $archive = '//button[normalize-space()="Archivieren"]';
        $this->assertSame(0, $this->matchCount($page, $this->row($member) . $archive . '[@disabled]'));
        $this->assertSame(1, $this->matchCount($page, $this->row($actor) . $archive . '[@disabled]'));

        $invite = '//button[contains(@class, "js-invite-btn")]';
        $this->assertSame(1, $this->matchCount($page, $this->row($member) . $invite));
        $this->assertSame(0, $this->matchCount($page, $this->row($actor) . $invite));
    }

    public function testAMemberOfHigherRankShowsAReasonInsteadOfButtons(): void
    {
        $actor = $this->person('Vorstand');
        $boss = $this->person('Obmann');
        $role = Role::create(['name' => 'Obleute ' . bin2hex(random_bytes(3)), 'hierarchy_level' => 90]);
        $boss->roles()->attach($role->id);

        $page = $this->renderList(['role_level' => 50] + $this->manager($actor));

        $cell = $this->row($boss) . '/td[@data-label="Aktionen"]';
        $this->assertSame('Für dieses Mitglied hast du keine Berechtigung.', $this->textOf($page, $cell));
        $this->assertSame(0, $this->matchCount($page, $cell . '//button'));
    }

    public function testAVoiceGroupRepresentativeSeesOnlyTheOwnGroup(): void
    {
        $actor = $this->person('Stimmführung');
        $own = $this->person('Eigene');
        $foreign = $this->person('Fremde');
        $ownGroup = VoiceGroup::create(['name' => 'Bass ' . bin2hex(random_bytes(3))]);
        $foreignGroup = VoiceGroup::create(['name' => 'Tenor ' . bin2hex(random_bytes(3))]);
        $own->voiceGroups()->attach($ownGroup->id);
        $foreign->voiceGroups()->attach($foreignGroup->id);

        $page = $this->renderList([
            'user_id' => (int) $actor->id,
            'can_manage_own_voice_group' => true,
            'role_level' => 40,
            'voice_group_ids' => [(int) $ownGroup->id],
        ]);

        $this->assertSame(1, $this->matchCount($page, $this->row($own)));
        $this->assertSame(0, $this->matchCount($page, $this->row($foreign)));
    }

    public function testTheArchiveListsOnlyArchivedMembersAndOffersRestoring(): void
    {
        $actor = $this->person('Verwalterin');
        $active = $this->person('Aktive');
        $archived = $this->person('Ehemalige', ['is_active' => 0]);

        $page = $this->renderList($this->manager($actor), ['archived' => '1']);

        $this->assertSame('Archivierte Mitglieder', $this->textOf($page, '//h1'));
        $this->assertSame(0, $this->matchCount($page, $this->row($active)));
        $this->assertSame(
            1,
            $this->matchCount($page, $this->row($archived) . '//form[@action="/users/restore/' . $archived->id . '"]')
        );
    }

    /** Fast alle sind einfache Mitglieder; ein Schlagwort bekommt nur, wer mehr ist. */
    public function testTheBasicRoleIsNotShownAndArchivingNeedsIt(): void
    {
        Role::query()->update(['hierarchy_level' => 60]);
        $basic = Role::create(['name' => 'Einfach ' . bin2hex(random_bytes(3)), 'hierarchy_level' => 0]);
        $extra = Role::create(['name' => 'Notenwart ' . bin2hex(random_bytes(3)), 'hierarchy_level' => 30]);
        $actor = $this->person('Verwalterin');
        $plain = $this->person('Einfache');
        $plain->roles()->attach($basic->id);
        $holder = $this->person('Notenwartin');
        $holder->roles()->attach([$basic->id, $extra->id]);

        $page = $this->renderList($this->manager($actor));

        $badge = '/td[@data-label="Name"]//span[contains(@class, "badge")]';
        $this->assertSame(0, $this->matchCount($page, $this->row($plain) . $badge));
        $this->assertSame($extra->name, $this->textOf($page, $this->row($holder) . $badge));
        $archive = '//form[@action="/users/deactivate/%d"]//button[@disabled]';
        $this->assertSame(0, $this->matchCount($page, $this->row($plain) . sprintf($archive, $plain->id)));
        $this->assertSame(1, $this->matchCount($page, $this->row($holder) . sprintf($archive, $holder->id)));
        $this->assertSame(
            'Erst alle Rollen bis auf die einfache Mitgliedschaft abnehmen.',
            $this->textOf($page, $this->row($holder) . '//span[contains(@class, "user-archive-hint")]')
        );
        // Dieselbe Antwort steuert die Sammelaktion.
        $this->assertSame(1, $this->matchCount($page, $this->row($plain) . '[@data-archivable="1"]'));
        $this->assertSame(1, $this->matchCount($page, $this->row($holder) . '[@data-archivable="0"]'));

        // Im Anlegen-Dialog ist nur die Grundrolle angekreuzt.
        $choice = '//div[@id="addUserModal"]//input[@name="roles[]"][@value="%d"]';
        $this->assertSame(1, $this->matchCount($page, sprintf($choice, $basic->id) . '[@checked]'));
        $this->assertSame(1, $this->matchCount($page, sprintf($choice, $extra->id) . '[not(@checked)]'));
    }

    /** Eine erneute Einladung entwertet den alten Link, deshalb wird vorher gefragt. */
    public function testRowsShowTheInvitationState(): void
    {
        $actor = $this->person('Verwalterin');
        $sentAt = Carbon::now()->subDays(2);
        $never = $this->person('Neue');
        $waiting = $this->person('Wartende');
        $waiting->forceFill(['invitation_sent_at' => $sentAt])->save();
        $using = $this->person('Aktive');
        $using->forceFill(['invitation_sent_at' => $sentAt, 'last_login_at' => Carbon::now()])->save();

        $page = $this->renderList($this->manager($actor));

        $expected = [
            [$never, '|not_sent|', '0', 0],
            [$waiting, '|sent|pending|', '0', 1],
            [$using, '|sent|', '1', 0],
        ];
        foreach ($expected as [$user, $invitation, $usesApp, $open]) {
            $row = $this->row($user);
            $this->assertSame($invitation, $this->textOf($page, $row . '/@data-invitation'));
            $this->assertSame($usesApp, $this->textOf($page, $row . '/@data-uses-app'));
            $this->assertSame($open, $this->matchCount($page, $row . '//span[.="Einladung offen"]'));
        }
        $confirm = '//button[contains(@class, "js-invite-btn")]/@data-invite-confirm';
        $this->assertSame('', $this->textOf($page, $this->row($never) . $confirm));
        $this->assertStringContainsString(
            'Der Link vom ' . $sentAt->format('d.m.Y') . ' verliert seine Gültigkeit.',
            $this->textOf($page, $this->row($waiting) . $confirm)
        );
        $this->assertSame(1, $this->matchCount($page, '//*[@data-invitation-filter="1"]'));
    }

    public function testTheProjectColumnSaysInOrOutOfTheRunningProject(): void
    {
        Project::query()->update(['end_date' => '2020-01-01']);
        $past = Project::create(['name' => 'Alt ' . bin2hex(random_bytes(3)), 'end_date' => '2020-01-01']);
        $actor = $this->person('Verwalterin');
        $in = $this->person('Dabei');
        $out = $this->person('Ausgestiegen');
        $out->projects()->attach($past->id);

        $column = '//th[@data-sort-key="project_count"]';
        $this->assertSame(0, $this->matchCount($this->renderList($this->manager($actor)), $column));

        $running = Project::create(['name' => 'Neu ' . bin2hex(random_bytes(3))]);
        $in->projects()->attach($running->id);
        $this->container = TestContainer::build();
        $page = $this->renderList(['can_manage_project_members' => true] + $this->manager($actor));

        $cell = '/td[@data-label="Laufendes Projekt"]';
        $this->assertSame(1, $this->matchCount($page, $column));
        $this->assertSame('dabei', $this->textOf($page, $this->row($in) . $cell));
        $this->assertSame('nicht dabei', $this->textOf($page, $this->row($out) . $cell));
        $this->assertSame('1', $this->textOf($page, $this->row($in) . '/@data-sort-project_count'));
        $this->assertSame('0', $this->textOf($page, $this->row($out) . '/@data-sort-project_count'));

        // Beim Anlegen steht nur das laufende Projekt zur Wahl, als einziges schon angekreuzt.
        $offered = '//div[@id="addUserModal"]//input[@name="projects[]"]';
        $this->assertSame(1, $this->matchCount($page, $offered));
        $this->assertSame((string) $running->id, $this->textOf($page, $offered . '[@checked]/@value'));
    }

    public function testInvitingIsOfferedOnlyToMemberManagers(): void
    {
        $actor = $this->person('Stimmführung');
        $group = VoiceGroup::create(['name' => 'Bass ' . bin2hex(random_bytes(3))]);
        $member = $this->person('Bassist');
        $member->voiceGroups()->attach($group->id);
        $invite = '//form[@action="/users/bulk-invite"] | //button[@value="save_and_invite"]'
            . ' | //button[contains(@class, "js-invite-btn")] | //*[@data-invitation-filter="1"]';
        $archive = '//form[@action="/users/bulk-deactivate"]';

        $page = $this->renderList($this->manager($actor));
        $this->assertGreaterThanOrEqual(4, $this->matchCount($page, $invite));
        $this->assertSame(1, $this->matchCount($page, $archive));

        $this->container = TestContainer::build();
        $page = $this->renderList([
            'user_id' => (int) $actor->id,
            'can_manage_own_voice_group' => true,
            'role_level' => 40,
            'voice_group_ids' => [(int) $group->id],
        ]);
        $this->assertSame(1, $this->matchCount($page, $this->row($member)));
        $this->assertSame(0, $this->matchCount($page, $invite));
        $this->assertSame(1, $this->matchCount($page, $archive));
        $this->assertSame('Speichern', $this->textOf($page, '//div[@id="addUserModal"]//button[@value="save"]'));
    }

    /** Ein Link auf /users?edit=ID öffnet den Dialog nur bei Personen, die man bearbeiten darf. */
    public function testTheEditLinkOpensOnlyEditableMembers(): void
    {
        $actor = $this->person('Vorstand');
        $member = $this->person('Sänger');
        $boss = $this->person('Obmann');
        $role = Role::create(['name' => 'Obleute ' . bin2hex(random_bytes(3)), 'hierarchy_level' => 90]);
        $boss->roles()->attach($role->id);
        $session = ['role_level' => 50] + $this->manager($actor);

        foreach ([[$member, (string) $member->id], [$boss, '']] as [$target, $opened]) {
            $this->container = TestContainer::build();
            $page = $this->renderList($session, ['edit' => (string) $target->id]);
            $this->assertSame($opened, $this->textOf($page, '//div[@id="editUserModal"]/@data-open-edit-user-id'));
        }
    }

    public function testTheArchiveStaysClosedWithoutMemberManagement(): void
    {
        $actor = $this->person('Stimmführung');
        $archived = $this->person('Ehemalige', ['is_active' => 0]);
        $group = VoiceGroup::create(['name' => 'Bass ' . bin2hex(random_bytes(3))]);
        $archived->voiceGroups()->attach($group->id);

        $page = $this->renderList([
            'user_id' => (int) $actor->id,
            'can_manage_own_voice_group' => true,
            'role_level' => 40,
            'voice_group_ids' => [(int) $group->id],
        ], ['archived' => '1']);

        $this->assertSame('Mitglieder', $this->textOf($page, '//h1'));
        $this->assertSame(0, $this->matchCount($page, $this->row($archived)));
    }

    /** Sonst wäre die Eingabe weg und die Meldung ohne ihr Formular. */
    public function testAFailedSaveLeadsBackToTheSameDialog(): void
    {
        $actor = $this->person('Verwalterin');
        $member = $this->person('Sänger');
        $other = $this->person('Andere');
        $role = Role::create(['name' => 'Einfach ' . bin2hex(random_bytes(3)), 'hierarchy_level' => 0]);
        $member->roles()->attach($role->id);
        $valid = [
            'first_name' => 'Neu',
            'last_name' => 'Name',
            'email' => $member->email,
            'roles' => [(string) $role->id],
        ];

        foreach ([['first_name' => ''], ['email' => 'keine-adresse'], ['email' => $other->email]] as $mistake) {
            $response = $this->controllerFor(UserController::class, $this->manager($actor))->update(
                $this->makeRequest('POST', '/users/' . $member->id, $mistake + $valid),
                $this->makeResponse(),
                ['id' => (string) $member->id]
            );

            $this->assertRedirect($response, '/users?edit=' . $member->id);
            $this->assertSame('Sänger', $member->fresh()?->last_name);
        }
    }
}
