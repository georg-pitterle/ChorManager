<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AppSettingController;
use App\Controllers\AuthController;
use App\Controllers\RoleController;
use App\Models\AppSetting;
use App\Models\Role;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestContainer;

/**
 * Rollenseite und App-Einstellungen zeigen den gespeicherten Stand, und die Zahlen der
 * Mail-Warteschlange werden so gespeichert, wie sie eingetragen sind.
 *
 * Beide Seiten wurden nur als Text durchsucht, nie gerendert.
 */
final class AdministrationPagesFeatureTest extends TestCase
{
    use RendersRealPages;

    private const SESSION = ['user_id' => 1, 'can_manage_roles' => true, 'can_manage_users' => true];

    public function testARoleCanOnlyBeDeletedWhileNobodyHoldsIt(): void
    {
        $free = Role::create(['name' => 'Frei ' . bin2hex(random_bytes(3)), 'hierarchy_level' => 20]);
        $held = Role::create(['name' => 'Vergeben ' . bin2hex(random_bytes(3)), 'hierarchy_level' => 20]);
        // Auch ein archiviertes Mitglied hält die Rolle noch.
        $this->person('Ehemalige', ['is_active' => 0])->roles()->attach($held->id);

        $page = $this->page($this->controllerFor(RoleController::class, self::SESSION)->index(
            $this->makeRequest('GET', '/roles'),
            $this->makeResponse()
        ));

        foreach ([$free, $held] as $role) {
            $this->assertSame(1, $this->matchCount($page, '//*[@data-role-detail="' . $role->id . '"]'));
        }
        $this->assertSame(1, $this->matchCount($page, '//form[@action="/roles/' . $free->id . '/delete"]'));
        $this->assertSame(0, $this->matchCount($page, '//form[@action="/roles/' . $held->id . '/delete"]'));
    }

    /** @param array<string, bool> $modules */
    private function renderRoles(array $modules): \DOMXPath
    {
        $this->container = TestContainer::build();
        $settings = $this->container->get('settings');
        $settings['modules'] = $modules + array_fill_keys(array_keys($settings['modules']), true);
        $this->container->set('settings', $settings);

        return $this->page($this->controllerFor(RoleController::class, self::SESSION)->index(
            $this->makeRequest('GET', '/roles'),
            $this->makeResponse()
        ));
    }

    /** Ein Recht ohne Kästchen ließe sich nie vergeben und beim Speichern still verlieren. */
    public function testEveryPermissionCanBeSetInBothDialogs(): void
    {
        $full = Role::create(['name' => 'Alles ' . bin2hex(random_bytes(3)), 'hierarchy_level' => 20]
            + array_fill_keys(Role::PERMISSIONS, 1));
        $none = Role::create(['name' => 'Nichts ' . bin2hex(random_bytes(3)), 'hierarchy_level' => 20]);

        $page = $this->renderRoles([]);

        foreach (Role::PERMISSIONS as $permission) {
            $box = '//input[@type="checkbox"][@name="' . $permission . '"][@id="%s"]';
            $this->assertSame(1, $this->matchCount($page, sprintf($box, $permission)), 'Anlegen: ' . $permission);
            $this->assertSame(1, $this->matchCount($page, sprintf($box, 'edit_' . $permission)), 'Bearbeiten: ' . $permission);
        }

        // Der Bearbeiten-Dialog füllt sich aus den data-Attributen des Knopfs, eines je Recht.
        $granted = '//button[contains(@class, "edit-role-btn")][@data-id="%d"]'
            . '/@*[starts-with(name(), "data-")][name() != "data-id" and name() != "data-level"][.="1"]';
        $this->assertSame(count(Role::PERMISSIONS), $this->matchCount($page, sprintf($granted, $full->id)));
        $this->assertSame(0, $this->matchCount($page, sprintf($granted, $none->id)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function modulePermissions(): iterable
    {
        yield 'Notenarchiv' => ['sheet_archive', 'can_manage_sheet_archive'];
        yield 'Budget' => ['budget', 'can_manage_budget'];
        yield 'Aufgaben' => ['tasks', 'can_manage_tasks'];
        yield 'Newsletter' => ['newsletter', 'can_manage_newsletters'];
        yield 'Sponsoring' => ['sponsoring', 'can_manage_sponsoring'];
    }

    #[DataProvider('modulePermissions')]
    public function testThePermissionOfAMissingModuleIsNotOffered(string $module, string $permission): void
    {
        $page = $this->renderRoles([$module => false]);

        $this->assertSame(0, $this->matchCount($page, '//input[@type="checkbox"][@name="' . $permission . '"]'));
        $this->assertSame(2, $this->matchCount($page, '//input[@type="checkbox"][@name="can_manage_users"]'));
    }

    /** Nach dem Einrichten muss die erste Person alles verwalten können. */
    public function testTheFirstAdministratorHoldsTheManagementRights(): void
    {
        // Das Einrichten läuft nur ohne Mitglieder; die Transaktion nimmt das Löschen zurück.
        User::query()->delete();
        Role::where('name', 'Admin')->update(['name' => 'Früher ' . bin2hex(random_bytes(3))]);
        $email = 'setup.' . bin2hex(random_bytes(4)) . '@example.test';

        $response = $this->controllerFor(AuthController::class, [])->processSetup(
            $this->makeRequest('POST', '/setup', [
                'first_name' => 'Erste',
                'last_name' => 'Person',
                'email' => $email,
                'password' => 'Sehr-Sicher-2026!',
            ]),
            $this->makeResponse()
        );

        $this->assertRedirect($response, '/dashboard');
        $role = User::where('email', $email)->firstOrFail()->roles()->firstOrFail();
        $missing = array_filter(Role::PERMISSIONS, static fn (string $permission): bool => !$role->{$permission});
        // Beide gelten der eigenen Stimmgruppe und fehlen der Rolle seit ihrer Einführung.
        $this->assertSame(
            ['can_assign_own_voice_group_to_project', 'can_keep_voice_group_lists'],
            array_values($missing)
        );
    }

    /** Sonst sperrte ein Klick in der Rollenmaske alle aus der Mitgliederverwaltung aus. */
    public function testTheLastRoleWithMemberManagementKeepsTheRight(): void
    {
        Role::query()->update(['can_manage_users' => 0]);
        [$role, $second] = array_map(static fn (string $name): Role => Role::create([
            'name' => $name . ' ' . bin2hex(random_bytes(3)),
            'hierarchy_level' => 50,
            'can_manage_users' => 1,
        ]), ['Vorstand', 'Büro']);
        $this->person('Vorständin')->roles()->attach($role->id);
        $archived = $this->person('Ehemalige', ['is_active' => 0]);
        $archived->roles()->attach($second->id);
        $withdraw = fn () => $this->controllerFor(RoleController::class, ['role_level' => 100] + self::SESSION)->update(
            $this->makeRequest('POST', '/roles/' . $role->id, ['name' => $role->name, 'hierarchy_level' => '50']),
            $this->makeResponse(),
            ['id' => (string) $role->id]
        );

        // Ein archiviertes Mitglied mit dem Recht zählt nicht.
        $withdraw();
        $this->assertSame(1, (int) $role->fresh()?->can_manage_users);
        $this->assertStringContainsString('letzte Rolle', (string) ($_SESSION['error'] ?? ''));

        $archived->update(['is_active' => 1]);
        $withdraw();
        $this->assertSame(0, (int) $role->fresh()?->can_manage_users);
    }

    public function testTheSettingsPageShowsTheStoredValues(): void
    {
        AppSetting::putText(AppSetting::KEY_APP_NAME, 'Chor der Prüfung');
        AppSetting::putText(AppSetting::KEY_MAILQUEUE_TRIGGER_MODE, 'cron');
        AppSetting::putText(AppSetting::KEY_MAILQUEUE_BATCH_SIZE, '37');

        $page = $this->page($this->controllerFor(AppSettingController::class, self::SESSION)->index(
            $this->makeRequest('GET', '/settings'),
            $this->makeResponse()
        ));

        $this->assertSame(1, $this->matchCount($page, '//input[@name="app_name"][@value="Chor der Prüfung"]'));
        $this->assertSame(1, $this->matchCount($page, '//input[@name="mailqueue_batch_size"][@value="37"]'));
        $selected = '//select[@name="mailqueue_trigger_mode"]/option[@selected]';
        $this->assertSame(1, $this->matchCount($page, $selected));
        $this->assertSame(1, $this->matchCount($page, $selected . '[@value="cron"]'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function mailQueueNumbers(): iterable
    {
        yield 'gültig' => ['25', '25', '25'];
        yield 'null' => ['0', '10', '50'];
        yield 'negativ' => ['-3', '10', '50'];
        yield 'kein Zahlenwert' => ['viele', '10', '50'];
    }

    /** Unbrauchbare Zahlen fallen auf die Vorgabe zurück, gültige bleiben, wie sie sind. */
    #[DataProvider('mailQueueNumbers')]
    public function testMailQueueNumbersAreSaved(string $input, string $rateLimit, string $batchSize): void
    {
        $this->controllerFor(AppSettingController::class, self::SESSION)->save(
            $this->makeRequest('POST', '/settings', [
                'app_name' => 'Chor',
                'mailqueue_trigger_mode' => 'opportunistic',
                'mailqueue_opportunistic_rate_limit' => $input,
                'mailqueue_batch_size' => $input,
            ]),
            $this->makeResponse()
        );

        $this->assertSame($rateLimit, $this->stored(AppSetting::KEY_MAILQUEUE_OPPORTUNISTIC_RATE_LIMIT));
        $this->assertSame($batchSize, $this->stored(AppSetting::KEY_MAILQUEUE_BATCH_SIZE));
        $this->assertSame('opportunistic', $this->stored(AppSetting::KEY_MAILQUEUE_TRIGGER_MODE));
    }

    private function stored(string $key): ?string
    {
        return AppSetting::textSettings()[$key] ?? null;
    }

    /** Die Übersicht zählt, wer die Rolle heute ausübt; Archivierte stehen dort nicht. */
    public function testTheOverviewCountsOnlyActiveHolders(): void
    {
        Role::where('hierarchy_level', 7)->update(['hierarchy_level' => 8]);
        $role = Role::create(['name' => 'Notenwart ' . bin2hex(random_bytes(3)), 'hierarchy_level' => 7]);
        $this->person('Aktive')->roles()->attach($role->id);
        $this->person('Ehemalige', ['is_active' => 0])->roles()->attach($role->id);

        $page = $this->renderRoles([]);

        $count = '//*[contains(text(), "Level 7 ·")][contains(text(), "aktiv")]';
        $this->assertStringStartsWith('Level 7 · 1 aktiv', $this->textOf($page, $count));
    }

    /** Bootstrap mischt durchscheinende Flächen aus dem RGB-Wert, nicht aus dem Hexwert. */
    public function testTheThemeFollowsTheChosenColour(): void
    {
        AppSetting::putText(AppSetting::KEY_PRIMARY_COLOR, '#112233');

        $response = $this->controllerFor(AppSettingController::class, [])->themeCss(
            $this->makeRequest('GET', '/theme.css'),
            $this->makeResponse()
        );

        $css = (string) $response->getBody();
        foreach (['--theme-primary', '--bs-primary'] as $variable) {
            $this->assertStringContainsString($variable . ': #112233;', $css);
            $this->assertMatchesRegularExpression('/' . $variable . '-rgb: 17, ?34, ?51;/', $css);
        }
        $this->assertStringStartsWith('text/css', $response->getHeaderLine('Content-Type'));
    }
}
