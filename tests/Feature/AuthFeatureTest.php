<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Logging\RequestContext;
use App\Models\Role;
use App\Models\User;
use App\Models\VoiceGroup;
use App\Services\SessionAuthService;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

class AuthFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    public function testSessionAuthServiceSetsFlagsFromRolesAndVoiceGroups(): void
    {
        $service = new SessionAuthService(new \App\Services\NameFormatterService(), new RequestContext());
        $user = new User();
        $user->id = 7;
        $user->first_name = 'Test';
        $user->last_name = 'User';

        $roles = new Collection([
            self::role([
                'hierarchy_level' => 60,
                'can_manage_users' => 0,
                'can_edit_users' => 1,
                'can_manage_own_voice_group' => 1,
                'can_manage_project_members' => 0,
                'can_read_finances' => 1,
                'can_manage_finances' => 1,
                'can_manage_master_data' => 0,
                'can_manage_sponsoring' => 1,
                'can_manage_song_library' => 0,
                'can_manage_newsletters' => 1,
                'can_manage_mail_queue' => 1,
                'can_manage_tasks' => 0,
            ]),
            self::role([
                'hierarchy_level' => 85,
                'can_manage_users' => 0,
                'can_edit_users' => 0,
                'can_manage_project_members' => 0,
                'can_read_finances' => 0,
                'can_manage_finances' => 0,
                'can_manage_master_data' => 1,
                'can_manage_sponsoring' => 0,
                'can_manage_song_library' => 1,
                'can_manage_newsletters' => 0,
                'can_manage_mail_queue' => 0,
                'can_manage_tasks' => 1,
            ]),
        ]);

        $voiceGroups = new Collection([
            self::voiceGroup(2),
            self::voiceGroup(5),
        ]);

        $user->setRelation('roles', $roles);
        $user->setRelation('voiceGroups', $voiceGroups);

        $service->setAuthenticatedUser($user);

        $this->assertSame(7, $_SESSION['user_id']);
        $this->assertSame('Test User', $_SESSION['user_name']);
        // Das Hierarchie-Level 85 vergibt bewusst keine Rechte mehr: gesetzt ist nur,
        // was in mindestens einer der beiden Rollen angehakt ist.
        $this->assertFalse($_SESSION['can_manage_users']);
        $this->assertFalse($_SESSION['can_manage_roles']);
        $this->assertFalse($_SESSION['can_manage_project_members']);
        $this->assertTrue($_SESSION['can_edit_users']);
        $this->assertTrue($_SESSION['can_manage_own_voice_group']);
        $this->assertTrue($_SESSION['can_manage_finances']);
        $this->assertTrue($_SESSION['can_manage_master_data']);
        $this->assertTrue($_SESSION['can_manage_sponsoring']);
        $this->assertTrue($_SESSION['can_manage_song_library']);
        $this->assertTrue($_SESSION['can_manage_newsletters']);
        $this->assertTrue($_SESSION['can_manage_mail_queue']);
        $this->assertTrue($_SESSION['can_manage_tasks']);
        $this->assertSame(85, $_SESSION['role_level']);
        $this->assertSame([2, 5], $_SESSION['voice_group_ids']);
    }

    public function testSessionAuthServiceSetsFinanceReadWhenRoleCanOnlyRead(): void
    {
        $service = new SessionAuthService(new \App\Services\NameFormatterService(), new RequestContext());
        $user = new User();
        $user->id = 9;
        $user->first_name = 'Read';
        $user->last_name = 'Only';

        $roles = new Collection([
            self::role([
                'hierarchy_level' => 10,
                'can_manage_users' => 0,
                'can_edit_users' => 0,
                'can_manage_project_members' => 0,
                'can_read_finances' => 1,
                'can_manage_finances' => 0,
                'can_manage_master_data' => 0,
                'can_manage_sponsoring' => 0,
                'can_manage_song_library' => 0,
                'can_manage_newsletters' => 0,
                'can_manage_mail_queue' => 0,
                'can_manage_tasks' => 0,
            ]),
        ]);

        $user->setRelation('roles', $roles);
        $user->setRelation('voiceGroups', new Collection());

        $service->setAuthenticatedUser($user);

        $this->assertTrue($_SESSION['can_read_finances']);
        $this->assertFalse($_SESSION['can_manage_finances']);
    }

    /**
     * Eine Rolle, wie die Beziehung sie trägt - ein echtes Modell und kein
     * stdClass. Der Unterschied fällt erst auf, wenn eine Regel an der Rolle
     * selbst steht (`Role::loadedHierarchyLevel()`): Ein Stub ohne diese Methode
     * lässt den Dienst abbrechen, obwohl im Betrieb nichts fehlt.
     *
     * @param array<string, mixed> $attributes
     */
    private static function role(array $attributes): Role
    {
        $role = new Role();
        $role->forceFill($attributes);

        return $role;
    }

    private static function voiceGroup(int $id): VoiceGroup
    {
        $voiceGroup = new VoiceGroup();
        $voiceGroup->forceFill(['id' => $id]);

        return $voiceGroup;
    }
}
