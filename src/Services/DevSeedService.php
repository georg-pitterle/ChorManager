<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\FileFavorite;
use App\Models\FileFolder;
use App\Models\FileFolderShare;
use App\Models\FilePublicLink;
use App\Models\FileShare;
use App\Services\Audience\AudienceFilterService;
use App\Services\NewsletterRecipientService;
use App\Persistence\GrantPersistence;
use App\Persistence\NewsletterTemplatePersistence;
use App\Queries\GrantQuery;
use App\Services\Files\FileActor;
use App\Services\Files\FileFolderService;
use App\Services\Files\FileService;
use App\Models\StoredFile;
use App\Services\Files\LocalFileStorage;
use Slim\Psr7\UploadedFile;
use App\Models\AppSetting;
use App\Models\Activity;
use App\Models\Attendance;
use App\Models\AudienceFilterCondition;
use App\Models\BudgetCategory;
use App\Models\BudgetItem;
use App\Models\CalendarSubscriptionToken;
use App\Models\Comment;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\EventSeries;
use App\Models\EventType;
use App\Models\Finance;
use App\Models\FinanceAccount;
use App\Models\FinanceGroup;
use App\Models\FinanceRevision;
use App\Models\GrantItem;
use App\Models\GrantProject;
use App\Models\Attachment;
use App\Models\MailDeliveryEvent;
use App\Models\MailQueue;
use App\Models\Newsletter;
use App\Models\NewsletterTemplate;
use App\Models\NewsletterArchive;
use App\Models\NewsletterRecipient;
use App\Models\NewsletterRecipientSource;
use App\Models\Category;
use App\Models\PasswordReset;
use App\Models\Project;
use App\Models\PushSubscription;
use App\Models\PushQueueEntry;
use App\Models\Program;
use App\Models\ProgramItem;
use App\Models\ProjectSongAssignment;
use App\Models\RememberLogin;
use App\Models\Role;
use App\Models\OidcAccessToken;
use App\Models\OidcAuthCode;
use App\Models\OidcClient;
use App\Models\OidcSigningKey;
use App\Models\WebdavAccessToken;
use App\Services\BackupService;
use App\Services\CalendarSubscriptionService;
use App\Services\WebdavAccessService;
use App\Services\VoiceGroupListRows;
use App\Services\PollAudienceService;
use App\Services\Oidc\AccessTokenService;
use App\Services\Oidc\OidcSigningKeyService;
use App\Services\SecretBoxCryptoService;
use App\Services\Oidc\AuthorizationCodeService;
use App\Services\Oidc\OidcClientService;
use App\Services\FinanceJournalService;
use App\Models\Setting;
use App\Models\VoiceGroupList;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\PollTextAnswer;
use App\Models\PollVote;
use App\Models\VoiceGroupListColumn;
use App\Models\VoiceGroupListEntry;
use App\Models\Song;
use App\Models\SongResource;
use App\Models\Sponsor;
use App\Models\SponsorCategory;
use App\Models\SponsorPackage;
use App\Models\SponsorPackageBenefit;
use App\Models\SponsorPackageDeliverable;
use App\Models\SponsoringContact;
use App\Models\Sponsorship;
use App\Models\SponsorshipBenefit;
use App\Models\SponsorshipDeliverable;
use App\Models\SheetArchive;
use App\Models\SheetArchiveLineItem;
use App\Models\SubVoice;
use App\Models\Task;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\UserNotificationSetting;
use App\Util\MailQueueTriggerMode;
use App\Util\NotificationChannel;
use App\Util\NotificationType;
use App\Models\UserMailAccount;
use App\Models\VoiceGroup;
use App\Util\PasswordHasher;
use App\Util\SponsorshipStatus;
use Carbon\Carbon;
use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use RuntimeException;

/**
 * DevSeedService must cover all persisted production modules.
 * Feature work is incomplete when new tables or relations are missing from the seed run.
 * For every new persisted feature, update imports, counts, resetSeedData(), seed methods, and the run() flow.
 */
class DevSeedService
{
    /** Anlass, der im laufenden Geschäftsjahr eine eigene Budget-Kategorie hat. */
    private const SEED_TRIP_GROUP = 'Chorreise Wien';

    /** Kostenart-Gruppe => Posten der Förderübersicht. Einnahmen-Gruppen und „Konzert“ bleiben ohne Posten. */
    private const GRANT_GROUP_ITEMS = [
        'Notenmaterial' => 'Notenkauf',
        'Raummiete' => 'Raummiete Proben',
        'Technik' => 'Technik-Equipment',
        'Reise' => 'Fahrtkosten',
        'Sonstiges' => 'Sonstiges',
    ];

    /**
     * Posten der Ausgaben in der gemischten Gruppe „Konzert“, nach dem Anfang der Beschreibung.
     * Druckkosten (Plakate, Programmhefte) zählen als Werbung. Verpflegung ist meist nicht
     * förderfähig und bleibt bewusst ohne Posten – so zeigt die Übersicht den Hinweis mit einer
     * Ausgabe, die man wirklich nicht zuordnet.
     */
    private const GRANT_CONCERT_ITEMS = ['Druckkosten' => 'Werbung', 'Verpflegung' => null];

    private const GRANT_TRIP_NAME = 'Konzertreise Südtirol';
    private const GRANT_TRIP_GROUP = 'Konzertreise Südtirol 2027';

    /** Kostenplan der Konzertreise: Posten, Betrag, Anmerkung. Summe 5.350 €. */
    private const GRANT_TRIP_PLAN = [
        ['Fahrtkosten', 1800.00, 'Reisebus Innsbruck–Bozen und zurück'],
        ['Nächtigung', 1500.00, 'Gästehaus, 30 Personen, zwei Nächte'],
        ['Honorare Mitwirkende', 900.00, 'Solisten und Begleitung'],
        ['Raummiete Konzert', 450.00, null],
        ['Werbung', 300.00, 'Plakate und Flyer'],
        ['Gebühren (AKM)', 150.00, null],
        ['Sonstiges', 250.00, 'Verpflegung und Kleinteile'],
    ];

    /**
     * Ausgaben der Konzertreise mit der Projektgruppe. Die Gruppe trägt keinen Posten, darum
     * haben die Buchungen einen eigenen; eine bleibt ohne Posten und zeigt den Hinweis.
     * `days_ago` rechnet vom heutigen Tag zurück (die Reise liegt in der Zukunft, es sind Anzahlungen).
     */
    private const GRANT_TRIP_EXPENSES = [
        ['description' => 'Anzahlung Reisebus Südtirol', 'amount' => 900.00, 'item' => 'Fahrtkosten', 'days_ago' => 70],
        ['description' => 'Anzahlung Gästehaus Bozen', 'amount' => 750.00, 'item' => 'Nächtigung', 'days_ago' => 55],
        ['description' => 'Saalmiete Kulturhaus Brixen', 'amount' => 450.00, 'item' => 'Raummiete Konzert', 'days_ago' => 40],
        ['description' => 'Plakate und Flyer Südtirol', 'amount' => 186.40, 'item' => 'Werbung', 'days_ago' => 25],
        ['description' => 'Verpflegung Probenwochenende Südtirol', 'amount' => 124.00, 'item' => null, 'days_ago' => 12],
    ];

    /**
     * Laufende Kosten im ersten Halbjahr des laufenden Jahres: Beschreibung, Gruppe, Betrag,
     * Monat-Tag und optional ein eigener Posten am Beleg.
     */
    private const GRANT_RUNNING_COSTS = [
        ['Chorsätze Frühjahrsprogramm', 'Notenmaterial', 386.50, '02-12'],
        ['Kopierlizenz Chorsätze', 'Notenmaterial', 129.00, '05-20'],
        ['Raummiete Probenraum Januar', 'Raummiete', 420.00, '01-31'],
        ['Raummiete Probenraum März', 'Raummiete', 420.00, '03-31'],
        ['Raummiete Probenraum Mai', 'Raummiete', 420.00, '05-31'],
        ['Mikrofonkabel und Stative', 'Technik', 214.90, '03-18'],
        ['Fahrtkosten Auftritt Hall', 'Reise', 160.00, '04-22'],
        ['Büromaterial Chorarchiv', 'Sonstiges', 48.30, '05-05'],
        // Gruppe „Konzert“ hat keinen Posten; diese beiden tragen ihn selbst am Beleg.
        ['Saalmiete Frühjahrskonzert', 'Konzert', 380.00, '04-26', 'Raummiete Konzert'],
        ['AKM-Gebühr Frühjahrskonzert', 'Konzert', 96.40, '05-12', 'Gebühren (AKM)'],
    ];

    /**
     * Beleg der laufenden Kosten, wo er vom PDF abweicht: ein großes Handyfoto (wird im Paket
     * fürs Förderportal verkleinert), ein Office-Beleg (geht als eigene Datei mit) und eine
     * Buchung ohne Beleg (steht als Hinweis in der Vorab-Prüfung).
     *
     * @var array<string, 'photo'|'office'|null>
     */
    private const GRANT_RUNNING_COST_RECEIPTS = [
        'Mikrofonkabel und Stative' => 'photo',
        'Kopierlizenz Chorsätze' => 'office',
        'Büromaterial Chorarchiv' => null,
    ];

    /**
     * Die Kurzform, in der die Freigaben hier geschrieben werden, und die
     * Zielgruppen-Kategorie, die daraus wird. Stand als anonyme Zuordnung
     * mitten im Ausdruck und schrieb die vier Kategorien als Zeichenketten aus;
     * benannt sind sie an `AudienceFilterCondition`, und von dort kommen sie
     * jetzt.
     *
     * @var array<string, string>
     */
    private const SHARE_CONDITION_CATEGORIES = [
        'role' => AudienceFilterCondition::CATEGORY_ROLE,
        'voice_group' => AudienceFilterCondition::CATEGORY_VOICE_GROUP,
        'user' => AudienceFilterCondition::CATEGORY_USER,
        'project_members' => AudienceFilterCondition::CATEGORY_PROJECT,
    ];

    private const MODE_APPEND = 'append';
    private const MODE_RESET = 'reset-and-seed';
    private const DEFAULT_SEED_PASSWORD = 'seed';

    /**
     * Fester PKCE-Verifier für den Dev-Stand. Er steht im Seed-Bericht, damit
     * sich der Tausch am Token-Endpunkt von Hand nachspielen lässt - im Betrieb
     * würfelt ihn der Client je Anmeldung neu.
     */
    private const DEV_SEED_CODE_VERIFIER = 'dev-seed-code-verifier-0123456789abcdef';

    /**
     * Feste Tokens der öffentlichen Datei-Links, damit sich /s/<token> im
     * Dev-Stand ohne Nachschlagen öffnen lässt. Der zweite Link hat das
     * Passwort "seed". In der Datenbank steht wie im Betrieb nur der Hash.
     */
    private const DEV_SEED_PUBLIC_LINK_TOKEN = 'devSeedPublicLinkOpen00000000000';
    private const DEV_SEED_PROTECTED_LINK_TOKEN = 'devSeedPublicLinkPassword0000000';
    private const ACTIVE_USER_TARGET = 80;

    public function __construct(
        private readonly BackupService $backupService,
        private readonly FileService $fileService,
        private readonly FileFolderService $fileFolderService,
        private readonly LocalFileStorage $fileStorage
    ) {
    }

    /** @var array<string,int> */
    private const TARGET_VOICE_DISTRIBUTION = [
        'Sopran' => 25,
        'Alt' => 25,
        'Bass' => 15,
        'Tenor' => 15,
    ];

    /** @var string[] */
    private const CREDENTIAL_ROLES = [
        'Admin',
        'Vorstand',
        'Kassier',
        'Chorleitung',
        'Stimmvertretung',
        'Ersatzvertretung',
        'Mitglied',
    ];

    private array $report = [];

    public function run(string $mode = self::MODE_APPEND, int $years = 3, int $seed = 20260321): array
    {
        $this->assertDevMode();
        $this->assertMode($mode);

        $startedAt = microtime(true);
        mt_srand($seed);

        $this->report = [
            'mode' => $mode,
            'seed' => $seed,
            'years' => $years,
            'credentials_exposed_for_dev' => true,
            'credentials_by_role' => [],
            'warnings' => [],
            'counts' => [
                'roles' => 0,
                'voice_groups' => 0,
                'sub_voices' => 0,
                'users' => 0,
                'users_with_last_login' => 0,
                'users_with_invitation_sent' => 0,
                'user_roles' => 0,
                'user_voice_groups' => 0,
                'user_mail_accounts' => 0,
                'projects' => 0,
                'project_users' => 0,
                'project_users_archived' => 0,
                'songs' => 0,
                'song_attachments' => 0,
                'song_audio_attachments' => 0,
                'song_midi_attachments' => 0,
                'song_link_resources' => 0,
                'sheet_archives' => 0,
                'sheet_archive_line_items' => 0,
                'repertoire_categories' => 0,
                'song_category_assignments' => 0,
                'project_song_assignments' => 0,
                'tasks' => 0,
                'task_assignees' => 0,
                'task_activities' => 0,
                'task_comments' => 0,
                'event_notes' => 0,
                'task_attachments' => 0,
                'event_types' => 0,
                'event_series' => 0,
                'events' => 0,
                'audience_filters_events' => 0,
                'attendance' => 0,
                'attendance_archived' => 0,
                'event_registrations' => 0,
                'finance_accounts' => 0,
                'finance_revisions' => 0,
                'finances' => 0,
                'finances_open' => 0,
                'finances_imported' => 0,
                'finance_attachments' => 0,
                'finance_groups' => 0,
                'finance_group_assignments' => 0,
                'grant_items' => 0,
                'finance_group_grant_items' => 0,
                'finance_grant_items' => 0,
                'grant_projects' => 0,
                'grant_project_plan_items' => 0,
                'grant_project_attachments' => 0,
                'budget_categories' => 0,
                'budget_items' => 0,
                'password_resets' => 0,
                'remember_logins' => 0,
                'settings' => 0,
                'app_settings' => 0,
                'user_notification_settings' => 0,
                'user_notifications' => 0,
                'push_subscriptions' => 0,
                'push_queue' => 0,
                'sponsor_packages' => 0,
                'sponsor_package_benefits' => 0,
                'sponsors' => 0,
                'sponsor_categories' => 0,
                'sponsor_package_deliverables' => 0,
                'sponsorship_deliverables' => 0,
                'voice_group_lists' => 0,
                'voice_group_list_columns' => 0,
                'voice_group_list_entries' => 0,
                'polls' => 0,
                'poll_options' => 0,
                'poll_participants' => 0,
                'poll_votes' => 0,
                'poll_text_answers' => 0,
                'programs' => 0,
                'program_items' => 0,
                'project_logo_deadlines' => 0,
                'sponsorships' => 0,
                'sponsorship_benefits' => 0,
                'sponsoring_contacts' => 0,
                'sponsor_attachments' => 0,
                'sponsor_logo_attachments' => 0,
                'newsletter_templates' => 0,
                'newsletter_template_recipient_sources' => 0,
                'newsletters' => 0,
                'newsletter_recipient_sources' => 0,
                'audience_filters_newsletters' => 0,
                'audience_filters_newsletter_templates' => 0,
                'newsletter_recipients' => 0,
                'newsletter_archive' => 0,
                'newsletter_attachments' => 0,
                'mail_queue' => 0,
                'mail_delivery_events' => 0,
                'calendar_subscription_tokens' => 0,
                'webdav_access_tokens' => 0,
                'oidc_signing_keys' => 0,
                'oidc_clients' => 0,
                'oidc_auth_codes' => 0,
                'oidc_access_tokens' => 0,
                'file_folders' => 0,
                'files' => 0,
                'file_versions' => 0,
                'file_folder_shares' => 0,
                'file_favorites' => 0,
                'file_shares' => 0,
                'file_public_links' => 0,
                'audience_filters' => 0,
                'audience_filter_conditions' => 0,
                'files_trashed' => 0,
                'backups' => 0,
            ],
        ];

        if ($mode === self::MODE_RESET) {
            $this->resetSeedData();
        }

        Capsule::connection()->transaction(function () use ($years) {

            $roles = $this->seedRoles();
            $voiceData = $this->seedVoiceGroups();
            $eventTypes = $this->seedEventTypes();
            $this->seedSettings();

            $users = $this->seedUsers($roles, $voiceData);
            $this->buildCredentialsByRoleReport($users['credentials_candidates']);

            $this->seedCalendarSubscriptionTokens($users['active']);
            $this->seedWebdavAccessTokens($users['active']);
            // Nach den Benutzern: Die Codes und Token hängen über einen
            // Fremdschlüssel an users.
            $this->seedOidcClients($users['active']);
            $this->seedNotificationSettings($users['active']);

            $projects = $this->seedProjects($years);
            $projectMembers = $this->seedProjectMembers($projects, $users['active'], $users['archived']);
            $this->seedVoiceGroupLists($voiceData, $projects);
            $categories = $this->seedCategories();
            $songs = $this->seedSongs($users['active']);
            $this->seedSongCategoryAssignments($songs, $categories);
            $this->seedProjectSongAssignments($songs, $projects);
            $this->seedSongAttachments($songs, 48);
            $this->seedSongAudioAttachments($songs, 12);
            $this->seedSongMidiAttachments($songs, 6);
            $this->seedSongLinkResources($songs, 24);
            $this->seedSheetArchives($songs);
            $tasks = $this->seedTasks($projects, $users['active']);
            $this->seedTaskActivities($tasks, $users['active']);
            $this->seedTaskComments($tasks, $users['active']);
            $this->seedTaskAttachments($tasks, 40);

            $projectEvents = $this->seedProjectEvents($projects, $eventTypes);
            $this->seedGlobalEvents($projects, $eventTypes, 12);
            $this->seedAllDayAndMultiDayEvents($eventTypes, new DateTimeImmutable('today'));
            $this->seedEventAudience($projectEvents, $roles, $voiceData);
            $this->seedPrograms($projectEvents);
            $this->configureEventRegistrations($projectEvents);
            $this->seedEventNotes($users['active']);
            $this->seedPolls($voiceData, $users['active']);

            $this->seedAttendance($projectMembers['active'], $projectEvents);
            $this->seedArchivedAttendance($projectMembers['archived'], $projectEvents);
            $this->seedEventRegistrations($projectMembers['active'], $projectEvents);
            $this->seedFinances($projects, 320, 40);
            // Vor dem Journal: Auch die Förder-Buchungen bekommen ihren Erfassungseintrag.
            $this->seedGrants();
            $this->seedFinanceJournal();
            $this->seedBudget();
            $packages = $this->seedSponsorPackages();
            $sponsors = $this->seedSponsors($users['active']);
            $sponsorships = $this->seedSponsorships($sponsors, $packages, $projects, $users['active']);
            $this->seedLogoDeadlines($projects);
            $this->seedSponsoringContacts($sponsors, $sponsorships, $users['active']);
            $this->seedSponsorAttachments($sponsors, $sponsorships);
            // Nach Aufgaben, Terminen, Projekten und Sponsoren: Die Einträge
            // verlinken auf sie.
            $this->seedUserNotifications($users['active']);
            $this->seedPushDevices($users['active']);
            $this->seedNewsletters($projects, $users['active']);
            // Nach Rollen, Stimmgruppen und Projekten: Die Freigaben zeigen auf sie.
            $this->seedFileManagement($roles, $voiceData, $projects, $users['active']);
            $this->seedMailQueue($users['active']);
            $this->seedUserMailAccounts($users['active'], new MailCredentialCryptoService());
            $this->seedAuthData($users['all']);
            $this->seedAccountActivity($users['all']);
            $this->seedAppSettings();
        });

        $this->seedBackups();

        $this->report['duration_seconds'] = round(microtime(true) - $startedAt, 3);
        $this->report['status'] = 'ok';

        return $this->report;
    }

    private function assertDevMode(): void
    {
        $appEnv = strtolower(\App\Util\EnvHelper::read('APP_ENV', 'development'));
        $allowed = in_array($appEnv, ['development', 'dev', 'local'], true);
        $seedAllowed = \App\Util\EnvHelper::readBool('ALLOW_DEV_SEED', false);

        if (!$allowed || !$seedAllowed) {
            throw new RuntimeException('Dev seed is only allowed with APP_ENV=development|dev|local and ALLOW_DEV_SEED=1.');
        }
    }

    private function assertMode(string $mode): void
    {
        if (!in_array($mode, [self::MODE_APPEND, self::MODE_RESET], true)) {
            throw new RuntimeException('Invalid mode. Allowed values: append, reset-and-seed.');
        }
    }

    private function resetSeedData(): void
    {
        $connection = Capsule::connection();
        $connection->statement('SET FOREIGN_KEY_CHECKS=0');

        foreach ($this->resetTables() as $table) {
            $connection->table($table)->truncate();
        }

        $connection->statement('SET FOREIGN_KEY_CHECKS=1');

        // Die Dateien der Dateiverwaltung liegen auf der Platte; ohne Datenbankzeilen
        // wären sie nach dem Reset nur noch verwaister Ballast.
        foreach (iterator_to_array($this->fileStorage->allPaths(), false) as $path) {
            $this->fileStorage->delete($path);
        }

        foreach ($this->backupService->list() as $backup) {
            $this->backupService->delete($backup['id']);
        }
    }

    /**
     * Alle Tabellen des Schemas außer dem Migrationsprotokoll.
     *
     * Vorher stand hier eine feste Liste. Ihr fehlte `invitation_tokens`, und jede
     * neue Tabelle hätte ihr genauso gefehlt - nach einem eingespielten
     * Produktiv-Backup blieben so echte Daten im Dev-Stand liegen. `phinxlog` bleibt
     * stehen, sonst hielte Phinx alle Migrationen für ausstehend.
     *
     * @return list<string>
     */
    private function resetTables(): array
    {
        $rows = Capsule::connection()->select(
            "SELECT table_name AS name FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
        );

        $tables = array_map(static fn(\stdClass $row): string => (string) $row->name, $rows);

        return array_values(array_diff($tables, ['phinxlog']));
    }

    private function seedRoles(): array
    {
        $definitions = $this->roleDefinitions();

        // Nur drei der sieben Rollen bekommen eine Gruppe in der angeschlossenen
        // Anwendung. Die übrigen bleiben bewusst ohne: Nur so ist im Dev-Stand
        // beides zu sehen - zugeordnet und nicht zugeordnet - und es fällt auf,
        // wenn ein Rollenname doch einmal ersatzweise hinausginge.
        $roles = [];
        foreach ($definitions as $roleData) {
            $role = Role::updateOrCreate(['name' => $roleData['name']], $roleData);
            $roles[$role->name] = $role;
            if ($role->wasRecentlyCreated) {
                $this->report['counts']['roles']++;
            }
        }

        return $roles;
    }

    /**
     * Die Seed-Rollen. Der Admin hält jedes Recht aus Role::PERMISSIONS, auch
     * jedes künftige: Seine Rechte standen vorher einzeln hier, und zwei neuere
     * fehlten darin - als Admin waren deren Seiten im Dev-Stand nicht zu sehen.
     *
     * @return list<array<string, mixed>>
     */
    private function roleDefinitions(): array
    {
        return [
            [
                'name' => 'Admin',
                'hierarchy_level' => 100,
                'external_group' => 'admin',
            ] + array_fill_keys(Role::PERMISSIONS, 1),
            [
                'name' => 'Vorstand',
                'hierarchy_level' => 80,
                'external_group' => 'vorstand',
                'can_manage_users' => 1,
                'can_manage_roles' => 1,
                'can_edit_users' => 1,
                'can_manage_attendance_all' => 1,
                'can_manage_events' => 1,
                'can_manage_project_members' => 1,
                'can_read_finances' => 1,
                'can_manage_finances' => 0,
                'can_manage_master_data' => 1,
                'can_manage_sponsoring' => 1,
                'can_create_own_sponsorships' => 1,
                'can_manage_song_library' => 1,
                'can_manage_newsletters' => 1,
                'can_manage_mail_queue' => 1,
                'can_manage_tasks' => 1,
                'can_manage_sheet_archive' => 0,
                'can_manage_own_voice_group' => 1,
                'can_assign_own_voice_group_to_project' => 0,
                'can_keep_voice_group_lists' => 0,
                'can_manage_polls' => 1,
                'can_manage_programs' => 1,
                'can_manage_grants' => 1,
            ],
            [
                'name' => 'Kassier',
                'hierarchy_level' => 60,
                'external_group' => 'kassier',
                'can_manage_users' => 0,
                'can_manage_roles' => 0,
                'can_edit_users' => 0,
                'can_manage_attendance_all' => 0,
                'can_manage_events' => 0,
                'can_manage_project_members' => 0,
                'can_read_finances' => 1,
                'can_manage_finances' => 1,
                'can_manage_master_data' => 0,
                'can_manage_sponsoring' => 0,
                'can_create_own_sponsorships' => 1,
                'can_manage_song_library' => 0,
                'can_manage_newsletters' => 0,
                'can_manage_mail_queue' => 0,
                'can_manage_tasks' => 0,
                'can_manage_sheet_archive' => 0,
                'can_manage_own_voice_group' => 1,
                'can_assign_own_voice_group_to_project' => 0,
                'can_keep_voice_group_lists' => 0,
                'can_manage_polls' => 0,
                'can_manage_programs' => 0,
            ],
            [
                'name' => 'Chorleitung',
                'hierarchy_level' => 80,
                'can_manage_users' => 1,
                'can_manage_roles' => 0,
                'can_edit_users' => 0,
                'can_manage_attendance_all' => 1,
                'can_manage_events' => 1,
                'can_manage_project_members' => 1,
                'can_read_finances' => 0,
                'can_manage_finances' => 0,
                'can_manage_master_data' => 1,
                'can_manage_sponsoring' => 1,
                'can_create_own_sponsorships' => 1,
                'can_manage_song_library' => 1,
                'can_manage_newsletters' => 1,
                'can_manage_mail_queue' => 0,
                'can_manage_tasks' => 1,
                'can_manage_sheet_archive' => 1,
                'can_manage_own_voice_group' => 1,
                'can_assign_own_voice_group_to_project' => 0,
                'can_keep_voice_group_lists' => 0,
                'can_manage_polls' => 1,
                'can_manage_programs' => 1,
            ],
            [
                'name' => 'Stimmvertretung',
                'hierarchy_level' => 50,
                'can_manage_users' => 0,
                'can_manage_roles' => 0,
                'can_edit_users' => 0,
                'can_manage_attendance_all' => 0,
                'can_manage_events' => 0,
                'can_manage_project_members' => 0,
                'can_read_finances' => 0,
                'can_manage_finances' => 0,
                'can_manage_master_data' => 0,
                'can_manage_sponsoring' => 0,
                'can_create_own_sponsorships' => 1,
                'can_manage_song_library' => 0,
                'can_manage_newsletters' => 0,
                'can_manage_mail_queue' => 0,
                'can_manage_tasks' => 0,
                'can_manage_sheet_archive' => 0,
                'can_manage_own_voice_group' => 1,
                'can_assign_own_voice_group_to_project' => 1,
                'can_keep_voice_group_lists' => 1,
                'can_manage_polls' => 0,
                'can_manage_programs' => 0,
            ],
            [
                'name' => 'Ersatzvertretung',
                'hierarchy_level' => 40,
                'can_manage_users' => 0,
                'can_manage_roles' => 0,
                'can_edit_users' => 0,
                'can_manage_attendance_all' => 0,
                'can_manage_events' => 0,
                'can_manage_project_members' => 0,
                'can_read_finances' => 0,
                'can_manage_finances' => 0,
                'can_manage_master_data' => 0,
                'can_manage_sponsoring' => 0,
                'can_create_own_sponsorships' => 1,
                'can_manage_song_library' => 0,
                'can_manage_newsletters' => 0,
                'can_manage_mail_queue' => 0,
                'can_manage_tasks' => 0,
                'can_manage_sheet_archive' => 0,
                'can_manage_own_voice_group' => 1,
                'can_assign_own_voice_group_to_project' => 1,
                'can_keep_voice_group_lists' => 1,
                'can_manage_polls' => 0,
                'can_manage_programs' => 0,
            ],
            [
                'name' => 'Mitglied',
                'hierarchy_level' => 0,
                'can_manage_users' => 0,
                'can_manage_roles' => 0,
                'can_edit_users' => 0,
                'can_manage_attendance_all' => 0,
                'can_manage_events' => 0,
                'can_manage_project_members' => 0,
                'can_read_finances' => 0,
                'can_manage_finances' => 0,
                'can_manage_master_data' => 0,
                'can_manage_sponsoring' => 0,
                'can_create_own_sponsorships' => 1,
                'can_manage_song_library' => 0,
                'can_manage_newsletters' => 0,
                'can_manage_mail_queue' => 0,
                'can_manage_tasks' => 0,
                'can_manage_sheet_archive' => 0,
                'can_manage_own_voice_group' => 0,
                'can_assign_own_voice_group_to_project' => 0,
                'can_keep_voice_group_lists' => 0,
                'can_manage_polls' => 0,
                'can_manage_programs' => 0,
            ],
        ];
    }

    /** @return array{groups: array<string, VoiceGroup>, subs: array<string, mixed>} */
    private function seedVoiceGroups(): array
    {
        $voiceGroups = [
            'Sopran' => ['Sopran 1', 'Sopran 2'],
            'Alt' => ['Alt 1', 'Alt 2'],
            'Tenor' => ['Tenor 1', 'Tenor 2'],
            'Bass' => ['Bass 1', 'Bass 2'],
        ];

        $groupModels = [];
        $subModels = [];

        foreach ($voiceGroups as $groupName => $subNames) {
            $group = VoiceGroup::firstOrCreate(['name' => $groupName], ['name' => $groupName]);
            if ($group->wasRecentlyCreated) {
                $this->report['counts']['voice_groups']++;
            }
            $groupModels[$groupName] = $group;

            foreach ($subNames as $subName) {
                $sub = SubVoice::firstOrCreate(
                    ['name' => $subName, 'voice_group_id' => $group->id],
                    ['name' => $subName, 'voice_group_id' => $group->id]
                );

                if ($sub->wasRecentlyCreated) {
                    $this->report['counts']['sub_voices']++;
                }
                $subModels[$groupName][] = $sub;
            }
        }

        return ['groups' => $groupModels, 'subs' => $subModels];
    }

    private function seedEventTypes(): array
    {
        $definitions = [
            ['name' => 'Probe', 'color' => 'info'],
            ['name' => 'Registerprobe', 'color' => 'secondary'],
            // Auftritte stechen aus der Probenroutine heraus und werden in der Terminliste hervorgehoben.
            ['name' => 'Auftritt', 'color' => 'danger', 'is_highlighted' => true],
            ['name' => 'Sondertermin', 'color' => 'warning'],
            ['name' => 'Sitzung', 'color' => 'primary'],
        ];

        $types = [];
        foreach ($definitions as $def) {
            $type = EventType::firstOrCreate(['name' => $def['name']], $def);
            if ($type->wasRecentlyCreated) {
                $this->report['counts']['event_types']++;
            }
            // Die Grundtypen legt schon die Erstmigration an, firstOrCreate übernimmt
            // die Hervorhebung dann nicht.
            if (!empty($def['is_highlighted']) && !$type->is_highlighted) {
                $type->update(['is_highlighted' => true]);
            }
            $types[$type->name] = $type;
        }

        return $types;
    }

    private function seedSettings(): void
    {
        // Nur die Finanzschlüssel: `settings` führt genau sie, alles andere
        // liegt in `app_settings` (siehe die Begründung der Trennung am Modell
        // `Setting`). Bis zur Nacharbeit zu Lauf 100 stand hier zusätzlich
        // `app_name` mit "Chor-Manager (Dev Seed)" - eine Zeile, die niemand
        // liest: Den Namen holt die Anwendung über `AppSetting::KEY_APP_NAME`
        // aus `app_settings`, wo ihn `seedAppSettings()` als
        // "Chor-Manager (Seed)" setzt. Zwei Namen in zwei Tabellen, von denen
        // einer nie wirkte.
        $settings = [
            ['setting_key' => Setting::KEY_FISCAL_YEAR_START, 'setting_value' => '01.09.'],
        ];

        foreach ($settings as $setting) {
            $model = Setting::updateOrCreate(['setting_key' => $setting['setting_key']], $setting);
            if ($model->wasRecentlyCreated) {
                $this->report['counts']['settings']++;
            }
        }
    }

    private function seedUsers(array $roles, array $voiceData): array
    {
        $users = [];
        $activeUsers = [];
        $archivedUsers = [];
        $credentialsCandidates = [];
        $usedFullNames = [];

        $rolePlan = [
            'Admin' => 2,
            'Vorstand' => 4,
            'Kassier' => 2,
            'Chorleitung' => 3,
            'Stimmvertretung' => 8,
            'Ersatzvertretung' => 8,
        ];

        $roleQueue = [];
        foreach ($rolePlan as $roleName => $count) {
            for ($i = 0; $i < $count; $i++) {
                $roleQueue[] = $roleName;
            }
        }

        while (count($roleQueue) < 140) {
            $roleQueue[] = 'Mitglied';
        }

        $activeTarget = min(self::ACTIVE_USER_TARGET, 140);
        $voiceQueue = $this->buildVoiceQueue($activeTarget);

        for ($i = 1; $i <= 140; $i++) {
            $isActive = $i <= $activeTarget;
            // Auch ausgetretene Mitglieder hatten eine Stimme. Ohne Zuordnung stünden
            // die archivierten Projektmitglieder (seedArchivedProjectMembers()) in der
            // Besetzung unter "Ohne Stimmgruppe" - die Kennzeichnung "Archiviert" wäre
            // in Dev dann nur an der uninteressantesten Stelle zu sehen. Die
            // Stimmverteilung selbst richtet sich weiter nach den Aktiven; die
            // Archivierten laufen zyklisch hinterher.
            $groupName = $isActive
                ? $voiceQueue[$i - 1]
                : $voiceQueue[($i - 1) % count($voiceQueue)];
            $personName = $this->buildMemberNameForVoice($i, $groupName, $usedFullNames);
            $firstName = $personName['first_name'];
            $lastName = $personName['last_name'];
            $email = sprintf('seed.%03d@chor.local', $i);

            $user = User::firstOrCreate(
                ['email' => $email],
                [
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'password' => PasswordHasher::hash(self::DEFAULT_SEED_PASSWORD),
                    'is_active' => $isActive ? 1 : 0,
                ]
            );

            $user->first_name = $firstName;
            $user->last_name = $lastName;
            $user->password = PasswordHasher::hash(self::DEFAULT_SEED_PASSWORD);
            $user->is_active = $isActive ? 1 : 0;
            // Alle drei Kalender-Varianten streuen, damit im Dev jede davon
            // vorkommt und nicht nur die Voreinstellung.
            $user->calendar_task_feed = User::CALENDAR_TASK_FEEDS[$i % count(User::CALENDAR_TASK_FEEDS)];
            $user->calendar_task_format = User::CALENDAR_TASK_FORMATS[$i % count(User::CALENDAR_TASK_FORMATS)];
            $user->save();

            if ($user->wasRecentlyCreated) {
                $this->report['counts']['users']++;
            }

            $roleName = $roleQueue[$i - 1];
            $roleId = $roles[$roleName]->id;
            if (!$user->roles()->where('role_id', $roleId)->exists()) {
                $user->roles()->attach($roleId);
                $this->report['counts']['user_roles']++;
            }

            if ((int) $user->is_active === 1 && !isset($credentialsCandidates[$roleName])) {
                $credentialsCandidates[$roleName] = $user;
            }

            if (is_string($groupName)) {
                $group = $voiceData['groups'][$groupName];
                $subs = $voiceData['subs'][$groupName];
                $sub = $subs[$i % 2];

                if (!$user->voiceGroups()->where('voice_group_id', $group->id)->exists()) {
                    $user->voiceGroups()->attach($group->id, ['sub_voice_id' => $sub->id]);
                    $this->report['counts']['user_voice_groups']++;
                }
            }

            $users[] = $user;
            if ((int) $user->is_active === 1) {
                $activeUsers[] = $user;
            } else {
                $archivedUsers[] = $user;
            }
        }

        return [
            'all' => $users,
            'active' => $activeUsers,
            'archived' => $archivedUsers,
            'credentials_candidates' => $credentialsCandidates,
        ];
    }

    private function buildCredentialsByRoleReport(array $seededCandidates): void
    {
        foreach (self::CREDENTIAL_ROLES as $roleName) {
            $candidate = $seededCandidates[$roleName] ?? null;

            if (!$candidate instanceof User) {
                $candidate = User::where('is_active', 1)
                    ->where('email', 'like', 'seed.%@chor.local')
                    ->whereHas('roles', function ($query) use ($roleName) {
                        $query->where('name', $roleName);
                    })
                    ->orderBy('id', 'asc')
                    ->first();
            }

            if (!$candidate instanceof User) {
                $this->report['warnings'][] = 'No active seed user found for role: ' . $roleName;
                $this->report['credentials_by_role'][] = [
                    'role' => $roleName,
                    'email' => null,
                    'password_plain' => null,
                    'user_id' => null,
                ];
                continue;
            }

            $this->report['credentials_by_role'][] = [
                'role' => $roleName,
                'email' => $candidate->email,
                'password_plain' => self::DEFAULT_SEED_PASSWORD,
                'user_id' => (int) $candidate->id,
            ];
        }
    }

    /** @return list<Project> */
    private function seedProjects(int $years): array
    {
        $projects = [];
        $currentYear = (int) date('Y');
        $startYear = $currentYear - max(1, $years) + 1;

        for ($year = $startYear; $year <= $currentYear; $year++) {
            $definitions = [
                [
                    'name' => $this->buildProjectName($year, 'FS'),
                    'description' => $this->buildProjectDescription('FS'),
                    'start_date' => sprintf('%d-02-01', $year),
                    'end_date' => sprintf('%d-06-30', $year),
                ],
                [
                    'name' => $this->buildProjectName($year, 'HS'),
                    'description' => $this->buildProjectDescription('HS'),
                    'start_date' => sprintf('%d-09-01', $year),
                    'end_date' => sprintf('%d-12-20', $year),
                ],
            ];

            foreach ($definitions as $def) {
                $project = Project::firstOrCreate(['name' => $def['name']], $def);
                if ($project->wasRecentlyCreated) {
                    $this->report['counts']['projects']++;
                }
                $projects[] = $project;
            }
        }

        $projects = $this->ensureRunningProject($projects);

        usort($projects, fn(Project $a, Project $b) => strcmp((string) $a->start_date, (string) $b->start_date));

        return $projects;
    }

    /**
     * Die Saisonen laufen Februar bis Juni und September bis Dezember - im
     * Juli, August und Januar läuft damit kein Projekt. Für alles, was ein
     * laufendes Projekt voraussetzt (etwa Vereinbarungen, die ein Mitglied mit
     * can_create_own_sponsorships erfasst), wäre der Dev-Stand in diesen
     * Monaten nicht durchklickbar. Deshalb kommt dann ein Sonderprojekt dazu,
     * das den heutigen Tag einschließt.
     *
     * @param array<Project> $projects
     * @return array<Project>
     */
    private function ensureRunningProject(array $projects): array
    {
        $today = date('Y-m-d');

        foreach ($projects as $project) {
            $start = (string) $project->start_date?->format('Y-m-d');
            $end = (string) $project->end_date?->format('Y-m-d');

            if ($start !== '' && $end !== '' && $start <= $today && $end >= $today) {
                return $projects;
            }
        }

        $definition = [
            'name' => 'Sonderprojekt ' . date('Y') . ' - Zwischen den Saisonen',
            'description' => 'Laufendes Sonderprojekt für Proben und Anfragen zwischen den beiden Saisonen.',
            'start_date' => date('Y-m-d', strtotime('-1 month')),
            'end_date' => date('Y-m-d', strtotime('+1 month')),
        ];

        $project = Project::firstOrCreate(['name' => $definition['name']], $definition);
        if ($project->wasRecentlyCreated) {
            $this->report['counts']['projects']++;
        }

        $projects[] = $project;

        return $projects;
    }

    /**
     * Die Besetzung je Projekt, in zwei Hälften getrennt zurückgegeben.
     *
     * `active` treibt Anwesenheit und Anmeldungen, `archived` allein die
     * Anwesenheit der vergangenen Termine - die Begründung steht bei
     * seedArchivedProjectMembers(). Getrennt und nicht in einem Topf, weil
     * genau diese Grenze der Unterschied zwischen den beiden ist.
     *
     * @param array<User> $activeUsers
     * @param array<User> $archivedUsers
     * @return array{active: array<int, list<int>>, archived: array<int, list<int>>}
     */
    private function seedProjectMembers(array $projects, array $activeUsers, array $archivedUsers = []): array
    {
        $projectMembers = [];
        $archivedMembers = $this->seedArchivedProjectMembers($projects, $archivedUsers);

        $activeIds = array_map(fn(User $user) => (int) $user->id, $activeUsers);
        $activeIds = $this->shuffled($activeIds);

        $activeCount = count($activeIds);
        if ($activeCount === 0) {
            return ['active' => $projectMembers, 'archived' => $archivedMembers];
        }

        // Ca. 70% sind in ALLEN Projekten
        $coreCount = max(1, (int) round($activeCount * 0.70));

        // Pro Projekt nehmen nicht alle Aktiven teil (z.B. 85%)
        $projectSize = max($coreCount, (int) round($activeCount * 0.85));
        $projectSize = min($projectSize, $activeCount);

        $coreMembers = array_slice($activeIds, 0, $coreCount);
        $optionalPool = array_values(array_diff($activeIds, $coreMembers));

        foreach ($projects as $project) {
            $optionalNeeded = max(0, $projectSize - $coreCount);
            $optionalSelection = array_slice($this->shuffled($optionalPool), 0, $optionalNeeded);

            $selection = array_values(array_unique(array_merge($coreMembers, $optionalSelection)));
            $projectMembers[$project->id] = $selection;

            foreach ($selection as $userId) {
                if (!$project->users()->where('user_id', $userId)->exists()) {
                    $project->users()->attach($userId);
                    $this->report['counts']['project_users']++;
                }
            }
        }

        return ['active' => $projectMembers, 'archived' => $archivedMembers];
    }

    /**
     * Stimmgruppen-Listen für Sopran und Alt: je eine zum jüngsten Projekt
     * (Häkchen "Beitrag bezahlt", Notiz "Kleidergröße", etwa zur Hälfte
     * ausgefüllt), je eine ohne Projekt ("Notenausgabe") und beim Sopran
     * zusätzlich eine archivierte. So ist in Dev beides zu sehen - offen und
     * erledigt, laufend und abgeschlossen.
     *
     * Bei append bleibt eine schon vorhandene Liste gleichen Titels stehen.
     *
     * @param array{groups: array<string, VoiceGroup>} $voiceData
     * @param array<Project> $projects
     */
    private function seedVoiceGroupLists(array $voiceData, array $projects): void
    {
        $latestProject = null;
        foreach ($projects as $project) {
            if ($latestProject === null || $project->start_date > $latestProject->start_date) {
                $latestProject = $project;
            }
        }

        foreach (['Sopran', 'Alt'] as $groupName) {
            $group = $voiceData['groups'][$groupName] ?? null;
            if ($group === null) {
                continue;
            }

            $definitions = [
                [
                    'title' => $latestProject !== null ? (string) $latestProject->name : 'Konzertprojekt',
                    'project' => $latestProject,
                    'archived_at' => null,
                    'columns' => [
                        ['Beitrag bezahlt', VoiceGroupListColumn::TYPE_CHECKBOX],
                        ['Kleidergröße', VoiceGroupListColumn::TYPE_NOTE],
                    ],
                ],
                [
                    'title' => 'Notenausgabe',
                    'project' => null,
                    'archived_at' => null,
                    'columns' => [['Noten erhalten', VoiceGroupListColumn::TYPE_CHECKBOX]],
                ],
            ];
            if ($groupName === 'Sopran') {
                $definitions[] = [
                    'title' => 'Weihnachtsfeier Vorjahr',
                    'project' => null,
                    'archived_at' => Carbon::now()->subMonths(10),
                    'columns' => [['Zusage', VoiceGroupListColumn::TYPE_CHECKBOX]],
                ];
            }

            foreach ($definitions as $definition) {
                $this->seedVoiceGroupList($group, $definition);
            }
        }
    }

    /**
     * Vier Umfragen, die jeden Zustand der Oberfläche zeigen: offen namentlich,
     * offen anonym mit Mehrfachauswahl, beendet mit Sieger und beendet mit
     * Gleichstand. Die erste aktive Person (Admin) hat bei den offenen noch
     * nicht abgestimmt - so steht die Umfrage auf ihrer Startseite.
     *
     * Bei append bleibt eine schon vorhandene Umfrage gleichen Titels stehen.
     *
     * @param array{groups: array<string, VoiceGroup>} $voiceData
     * @param array<User> $activeUsers
     */
    private function seedPolls(array $voiceData, array $activeUsers): void
    {
        $activeUsers = array_values($activeUsers);
        $voters = array_slice($activeUsers, 1, 24);
        if ($voters === []) {
            return;
        }
        $creatorId = (int) $activeUsers[0]->id;

        $sopran = $voiceData['groups']['Sopran'] ?? null;
        $definitions = [
            [
                'title' => 'Ausflug im Mai: wohin?',
                'description' => 'Ein Samstag im Mai, Abfahrt am Vormittag. Kosten übernimmt zur Hälfte der Verein.',
                'options' => ['Wachau', 'Salzkammergut', 'Bleiben wir zu Hause'],
                'anonymous' => false,
                'multiple' => false,
                'closes_at' => Carbon::today()->addDays(5)->setTime(23, 59, 59),
                'audience' => [],
                'choices' => [0, 1, 0, 0, 1, 0, 2, 0, 1, 0, 0, 1],
            ],
            [
                'title' => 'Welche Farbe sollen die neuen Chor-T-Shirts haben?',
                'description' => null,
                'options' => ['Dunkelblau', 'Weinrot', 'Schwarz', 'Senfgelb'],
                'anonymous' => true,
                'multiple' => true,
                'closes_at' => Carbon::today()->addDays(9)->setTime(23, 59, 59),
                // Eine Woche vorher erinnern; die übrigen behalten die Vorgabe von drei Tagen.
                'reminder_days' => 7,
                'audience' => $sopran !== null ? ['voice_group' => [(int) $sopran->id]] : [],
                'choices' => [[0, 2], [1], [0], [2, 3], [0, 1], [2]],
            ],
            [
                'title' => 'Probenbeginn ab Herbst',
                'description' => null,
                'options' => ['19:00 Uhr', '19:30 Uhr', '20:00 Uhr'],
                'anonymous' => false,
                'multiple' => false,
                'closes_at' => Carbon::today()->subDays(12)->setTime(23, 59, 59),
                'audience' => [],
                'choices' => [1, 1, 0, 1, 2, 1, 1, 0, 1, 2, 1, 1, 0, 1],
            ],
            [
                'title' => 'Weihnachtsfeier: Freitag oder Samstag?',
                'description' => null,
                'options' => ['Freitag', 'Samstag'],
                'anonymous' => true,
                'multiple' => false,
                'closes_at' => Carbon::today()->subDays(40)->setTime(23, 59, 59),
                'audience' => [],
                'choices' => [0, 1, 0, 1, 1, 0, 0, 1],
            ],
            // Offene Fragen: "choices" sind hier die geschriebenen Antworten.
            [
                'title' => 'Vorschläge für den nächsten Konzerttitel',
                'description' => 'Das Frühjahrskonzert dreht sich um Lieder vom Wasser. Wie soll es heißen?',
                'kind' => Poll::KIND_TEXT,
                'options' => [],
                'anonymous' => false,
                'multiple' => false,
                'closes_at' => Carbon::today()->addDays(12)->setTime(23, 59, 59),
                'reminder_days' => 0,
                'audience' => [],
                'choices' => [
                    'Stimmen am Fluss',
                    "Wellenklang\nOder kürzer: Wellen",
                    'Von Quelle bis Meer',
                    'Wasserfarben',
                    'Strömungen – Lieder vom Wasser',
                    'Am Ufer',
                ],
            ],
            [
                'title' => 'Was sollen wir bei der nächsten Probenklausur besser machen?',
                'description' => null,
                'kind' => Poll::KIND_TEXT,
                'options' => [],
                'anonymous' => true,
                'multiple' => false,
                'closes_at' => Carbon::today()->subDays(20)->setTime(23, 59, 59),
                'audience' => [],
                'choices' => [
                    'Mehr Pausen am Nachmittag, dafür früher anfangen.',
                    'Die Stimmproben waren super, gerne wieder getrennt.',
                    'Das Essen war zu spät fertig.',
                    'Noten bitte eine Woche vorher verschicken.',
                ],
            ],
        ];

        $audienceService = new PollAudienceService();
        foreach ($definitions as $definition) {
            if (Poll::where('title', $definition['title'])->exists()) {
                continue;
            }

            $isText = ($definition['kind'] ?? Poll::KIND_CHOICE) === Poll::KIND_TEXT;
            $poll = Poll::create([
                'title' => $definition['title'],
                'description' => $definition['description'],
                'answer_kind' => $isText ? Poll::KIND_TEXT : Poll::KIND_CHOICE,
                'allows_multiple' => $definition['multiple'],
                'is_anonymous' => $definition['anonymous'],
                'closes_at' => $definition['closes_at'],
                'reminder_days_before' => $definition['reminder_days'] ?? Poll::DEFAULT_REMINDER_DAYS_BEFORE,
                'created_by_user_id' => $creatorId,
            ]);
            $this->report['counts']['polls']++;

            $optionIds = [];
            foreach ($definition['options'] as $index => $label) {
                $optionIds[] = (int) PollOption::create([
                    'poll_id' => $poll->id,
                    'label' => $label,
                    'sort_order' => $index,
                ])->id;
                $this->report['counts']['poll_options']++;
            }

            $audienceService->setAudience($poll, [$definition['audience']]);
            $eligible = $audienceService->membersQuery($poll)->pluck('users.id')->map(static fn ($id): int => (int) $id)->all();

            $voterIndex = 0;
            foreach ($definition['choices'] as $choice) {
                // Nur wer zur Zielgruppe gehört, stimmt ab - wie in der Anwendung.
                while (isset($voters[$voterIndex]) && !in_array((int) $voters[$voterIndex]->id, $eligible, true)) {
                    $voterIndex++;
                }
                if (!isset($voters[$voterIndex])) {
                    break;
                }

                $userId = (int) $voters[$voterIndex]->id;
                $voterIndex++;
                Capsule::table('poll_participants')->insert(['poll_id' => $poll->id, 'user_id' => $userId]);
                $this->report['counts']['poll_participants']++;

                if ($isText) {
                    PollTextAnswer::create([
                        'poll_id' => $poll->id,
                        'user_id' => $definition['anonymous'] ? null : $userId,
                        'body' => is_string($choice) ? $choice : '',
                    ]);
                    $this->report['counts']['poll_text_answers']++;
                    continue;
                }

                foreach (is_array($choice) ? $choice : [(int) $choice] as $optionIndex) {
                    PollVote::create([
                        'poll_id' => $poll->id,
                        'option_id' => $optionIds[$optionIndex],
                        'user_id' => $definition['anonymous'] ? null : $userId,
                    ]);
                    $this->report['counts']['poll_votes']++;
                }
            }
        }
    }

    /**
     * @param array{
     *     title: string,
     *     project: ?Project,
     *     archived_at: ?Carbon,
     *     columns: list<array{0: string, 1: string}>
     * } $definition
     */
    private function seedVoiceGroupList(VoiceGroup $group, array $definition): void
    {
        if (VoiceGroupList::where('voice_group_id', $group->id)->where('title', $definition['title'])->exists()) {
            return;
        }

        $list = VoiceGroupList::create([
            'voice_group_id' => $group->id,
            'title' => $definition['title'],
            'project_id' => $definition['project']?->id,
            'archived_at' => $definition['archived_at'],
        ]);
        $this->report['counts']['voice_group_lists']++;

        $members = (new VoiceGroupListRows())->memberIds($list);
        $editor = $members[0] ?? null;
        $sizes = ['XS', 'S', 'M', 'L', 'XL'];

        foreach ($definition['columns'] as $position => [$label, $type]) {
            $column = VoiceGroupListColumn::create([
                'list_id' => $list->id,
                'label' => $label,
                'type' => $type,
                'sort_order' => $position,
            ]);
            $this->report['counts']['voice_group_list_columns']++;

            foreach ($members as $index => $userId) {
                // Etwa die Hälfte ausgefüllt, damit "nur offene" etwas zu zeigen hat.
                if ($index % 2 === 1) {
                    continue;
                }

                VoiceGroupListEntry::create([
                    'column_id' => $column->id,
                    'user_id' => $userId,
                    'checked_at' => $type === VoiceGroupListColumn::TYPE_CHECKBOX
                        ? Carbon::now()->subDays(1 + $index)
                        : null,
                    'note' => $type === VoiceGroupListColumn::TYPE_NOTE ? $sizes[$index % count($sizes)] : null,
                    'updated_by_user_id' => $editor,
                ]);
                $this->report['counts']['voice_group_list_entries']++;
            }
        }
    }

    /**
     * Ausgetretene Mitglieder bleiben ihren früheren Projekten zugeordnet. Ohne
     * diesen Fall lässt sich in Dev nicht prüfen, dass die Mitgliederliste
     * archivierte Zuordnungen anzeigt und entfernen lässt.
     *
     * Die Zuordnung bleibt aus der aktiven Mitgliederliste heraus - die treibt
     * auch die Anmeldungen, und eine Anmeldung zu einem kommenden Termin gehört
     * Aktiven. Zurück kommt sie trotzdem: Die Anwesenheit der vergangenen
     * Termine gehört den Archivierten sehr wohl, sonst zeigte die
     * Anwesenheitstabelle in Dev drei Zeilen mit "0 / 17" und behauptete, diese
     * Personen seien nie da gewesen (seedArchivedAttendance()).
     *
     * @param array<Project> $projects
     * @param array<User> $archivedUsers
     * @return array<int, list<int>> Projekt => archivierte Mitglieder
     */
    private function seedArchivedProjectMembers(array $projects, array $archivedUsers): array
    {
        if ($projects === [] || $archivedUsers === []) {
            return [];
        }

        $byProject = [];

        // Die ältesten Projekte: dort ist ein zwischenzeitlicher Austritt plausibel.
        $pastProjects = array_slice($projects, 0, 2);
        $leavers = array_values(array_slice($archivedUsers, 0, 3));

        foreach ($pastProjects as $project) {
            foreach ($leavers as $user) {
                $userId = (int) $user->id;

                if ($project->users()->where('user_id', $userId)->exists()) {
                    continue;
                }

                $project->users()->attach($userId);
                $this->report['counts']['project_users_archived']++;
            }

            $byProject[(int) $project->id] = array_map(
                static fn(User $user): int => (int) $user->id,
                $leavers
            );
        }

        return $byProject;
    }

    private function seedProjectEvents(array $projects, array $eventTypes): array
    {
        $projectEvents = [];

        foreach ($projects as $project) {
            $startDate = new DateTimeImmutable((string) $project->start_date);
            $endDate = new DateTimeImmutable((string) $project->end_date);

            $seriesDefs = [
                [
                    'title' => 'Gesamtprobe',
                    'type' => 'Probe',
                    'frequency' => EventSeries::FREQUENCY_WEEKLY,
                    'interval' => 1,
                    'offsetDays' => 0,
                    'count' => 20,
                    'stepDays' => 7
                ],
                [
                    'title' => 'Registerprobe',
                    'type' => 'Registerprobe',
                    'frequency' => EventSeries::FREQUENCY_WEEKLY,
                    'interval' => 1,
                    'offsetDays' => 2,
                    'count' => 10,
                    'stepDays' => 7
                ],
                [
                    'title' => 'Ensembleprobe',
                    'type' => 'Probe',
                    'frequency' => EventSeries::FREQUENCY_WEEKLY,
                    'interval' => 2,
                    'offsetDays' => 4,
                    'count' => 7,
                    'stepDays' => 14
                ],
                [
                    'title' => 'Technikprobe',
                    'type' => 'Sondertermin',
                    'frequency' => EventSeries::FREQUENCY_MONTHLY,
                    'interval' => 1,
                    'offsetDays' => 9,
                    'count' => 2,
                    'stepDays' => 30
                ],
            ];

            foreach ($seriesDefs as $seriesDef) {
                $series = EventSeries::create([
                    'frequency' => $seriesDef['frequency'],
                    'recurrence_interval' => $seriesDef['interval'],
                    'weekdays' => '2,4',
                    'end_date' => $project->end_date,
                ]);
                $this->report['counts']['event_series']++;

                $cursor = $startDate->modify('+' . $seriesDef['offsetDays'] . ' days')->setTime(19, 30);
                $created = 0;

                while ($created < $seriesDef['count'] && $cursor <= $endDate->setTime(23, 59, 59)) {
                    $event = Event::create([
                        'title' => $seriesDef['title'] . ' - ' . $project->name,
                        'starts_at' => $cursor->format('Y-m-d') . ' 19:00:00',
                        'ends_at' => $cursor->format('Y-m-d') . ' 21:00:00',
                        'event_type_id' => $eventTypes[$seriesDef['type']]->id,
                        'series_id' => $series->id,
                        'location' => $this->pickLocation(),
                    ]);

                    $this->report['counts']['events']++;
                    $projectEvents[$project->id][] = $event;
                    $created++;
                    $cursor = $cursor->modify('+' . $seriesDef['stepDays'] . ' days');
                }
            }

            $singleDefs = [
                ['title' => 'Generalprobe', 'type' => 'Sondertermin', 'offset' => -10],
                ['title' => 'Auftritt Matinee', 'type' => 'Auftritt', 'offset' => -6],
                ['title' => 'Auftritt Abendkonzert', 'type' => 'Auftritt', 'offset' => -2],
                ['title' => 'Sondertermin Workshop', 'type' => 'Sondertermin', 'offset' => -25],
            ];

            foreach ($singleDefs as $singleDef) {
                $eventDate = $endDate->modify($singleDef['offset'] . ' days')->setTime(19, 0);
                $event = Event::create([
                    'title' => $singleDef['title'] . ' - ' . $project->name,
                    'starts_at' => $eventDate->format('Y-m-d') . ' 19:00:00',
                    'ends_at' => $eventDate->format('Y-m-d') . ' 21:00:00',
                    'event_type_id' => $eventTypes[$singleDef['type']]->id,
                    'series_id' => null,
                    'location' => $this->pickLocation(),
                ]);

                $this->report['counts']['events']++;
                $projectEvents[$project->id][] = $event;
            }

            // Ensure fixed project scope target: 43 events per project.
            $currentCount = count($projectEvents[$project->id]);
            while ($currentCount < 43) {
                $paddingDate = $startDate->modify('+' . (10 + ($currentCount * 3)) . ' days')->setTime(19, 30);
                if ($paddingDate > $endDate->setTime(23, 59, 59)) {
                    $paddingDate = $endDate->modify('-' . (43 - $currentCount) . ' days')->setTime(19, 30);
                }

                $event = Event::create([
                    'title' => 'Zusatzprobe - ' . $project->name,
                    'starts_at' => $paddingDate->format('Y-m-d') . ' 19:00:00',
                    'ends_at' => $paddingDate->format('Y-m-d') . ' 21:00:00',
                    'event_type_id' => $eventTypes['Probe']->id,
                    'series_id' => null,
                    'location' => $this->pickLocation(),
                ]);

                $this->report['counts']['events']++;
                $projectEvents[$project->id][] = $event;
                $currentCount++;
            }
        }

        return $projectEvents;
    }

    /**
     * Assign audience sources to project events. Every project event receives a
     * project_members source for its own project (keeping attendance and
     * eligibility consistent with the seeded project membership). A subset
     * additionally targets a voice group or role for realistic variety; global
     * events keep no source at all (= all active members).
     *
     * @param array<int, array<int, Event>> $projectEvents keyed by project id
     * @param array<string, \App\Models\Role> $roles
     * @param array{groups: array<string, \App\Models\VoiceGroup>, subs: mixed} $voiceData
     */
    /**
     * Legt zwei Kalender-Abos an, damit in Dev beide Wege sichtbar sind:
     *
     * - Ein Altbestand-Abo im Klartext, wie es vor Migration 20260825120300
     *   entstanden ist. Nur an diesem lässt sich prüfen, dass alte Abos weiter
     *   funktionieren und ihre Adresse weiterhin angezeigt wird.
     * - Ein aktuelles Abo, das nur als Prüfsumme vorliegt. Dort zeigt die
     *   Oberfläche das Neuerzeugen statt der Adresse.
     *
     * @param array<int, \App\Models\User> $activeUsers
     */
    private function seedCalendarSubscriptionTokens(array $activeUsers): void
    {
        $users = array_values($activeUsers);
        if ($users === []) {
            return;
        }

        // Gespeichert wird nur der Hash. Den Klartext kennt hier aber der Seed
        // selbst, weil er ihn erzeugt - der Bericht kann die Adresse deshalb
        // ausgeben, ohne dass sie in der Datenbank steht.
        //
        // Ihr Besitzer bekommt das getrennte Aufgaben-Abo, damit beide Links im
        // Dev etwas liefern; auf "gemeinsam" umstellen ist im Profil ein Klick.
        $users[0]->calendar_task_feed = User::CALENDAR_TASK_FEED_SEPARATE;
        $users[0]->save();

        $token = bin2hex(random_bytes(32));
        CalendarSubscriptionToken::create([
            'user_id' => (int) $users[0]->id,
            'token_hash' => CalendarSubscriptionService::hashToken($token),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->report['counts']['calendar_subscription_tokens']++;
        $this->report['calendar_subscription']['url'] = '/events/export/' . $token . '.ics';
        // Derselbe Token bedient beide Feeds - der Aufgaben-Link gehört deshalb
        // mit in den Bericht, sonst müsste man ihn zum Ausprobieren abtippen.
        $this->report['calendar_subscription']['task_url'] = '/tasks/export/' . $token . '.ics';

        if (!isset($users[1])) {
            return;
        }

        // Ein zweites Abo, dessen Klartext auch der Seed nicht mehr ausgibt: So
        // ist im Dev der Normalfall vertreten, in dem die Oberfläche das Abo nur
        // als vorhanden meldet und das Neuerzeugen anbietet.
        CalendarSubscriptionToken::create([
            'user_id' => (int) $users[1]->id,
            'token_hash' => CalendarSubscriptionService::hashToken(bin2hex(random_bytes(32))),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->report['counts']['calendar_subscription_tokens']++;
    }

    /**
     * Zwei Zugänge zum Noten-Ordner, aus demselben Grund wie beim Kalender-Abo:
     *
     * - Einer, dessen Zugangswort der Bericht ausgibt. Nur damit lässt sich der
     *   Ordner im Dev tatsächlich einhängen, ohne ihn vorher über die
     *   Oberfläche zu erzeugen.
     * - Einer, dessen Klartext auch der Seed nicht mehr kennt. Das ist der
     *   Normalfall, in dem die Seite den Zugang nur als vorhanden meldet.
     *
     * @param array<int, \App\Models\User> $activeUsers
     */
    private function seedWebdavAccessTokens(array $activeUsers): void
    {
        $users = array_values($activeUsers);
        if ($users === []) {
            return;
        }

        $token = bin2hex(random_bytes(32));
        WebdavAccessToken::create([
            'user_id' => (int) $users[0]->id,
            'token_hash' => WebdavAccessService::hashToken($token),
            'created_at' => date('Y-m-d H:i:s'),
            'last_used_at' => null,
        ]);
        $this->report['counts']['webdav_access_tokens']++;
        $this->report['webdav']['user'] = (string) $users[0]->email;
        $this->report['webdav']['token'] = $token;

        if (!isset($users[1])) {
            return;
        }

        WebdavAccessToken::create([
            'user_id' => (int) $users[1]->id,
            'token_hash' => WebdavAccessService::hashToken(bin2hex(random_bytes(32))),
            'created_at' => date('Y-m-d H:i:s'),
            'last_used_at' => null,
        ]);
        $this->report['counts']['webdav_access_tokens']++;
    }

    /**
     * Der OpenID-Connect-Provider im Dev-Stand.
     *
     * Angelegt wird, was zum Ausprobieren nötig ist: ein Signierschlüssel, eine
     * angeschlossene Anwendung mit bekanntem Secret - und dazu die beiden
     * Zustände, die sich sonst nur von Hand herstellen lassen:
     *
     * - ein Mitglied mit eigener Kennung (der Bestandsfall, in dem drüben schon
     *   ein Konto liegt) neben allen anderen, die die abgeleitete Form
     *   `cm-<id>` bekommen,
     * - ein offener und ein bereits eingelöster Autorisierungscode samt daraus
     *   ausgestelltem Zugriffstoken.
     *
     * Der Signierschlüssel entsteht nur, wenn OIDC_SIGNING_KEY_SECRET gesetzt
     * ist. Fehlt es, bleibt der Provider ohne Schlüssel - dieselbe
     * Fail-Closed-Haltung wie im Betrieb. Der Bericht vermerkt das als Warnung,
     * statt den ganzen Seed-Lauf abzubrechen.
     *
     * @param array<int, \App\Models\User> $activeUsers
     */
    private function seedOidcClients(array $activeUsers): void
    {
        $users = array_values($activeUsers);
        if ($users === []) {
            return;
        }

        $this->seedOidcSigningKey();

        // Festes Secret statt eines Zufallswerts: Im Dev soll die Anwendung
        // ohne Umweg über bin/oidc_admin.php ansprechbar sein. Gespeichert ist
        // auch hier nur der Hash.
        //
        // Vorhandenen Client übernehmen statt neu anlegen: Im Modus append
        // steht er vom letzten Lauf noch da, und ein create() brach am
        // eindeutigen `client_id` ab - mit ihm der ganze Seed-Lauf. Die Werte
        // gehen dabei auf den Seed-Stand zurück, damit das Secret im Bericht
        // stimmt.
        $clientSecret = 'dev-secret-nextcloud';
        $client = OidcClient::firstOrNew(['client_id' => 'dev-nextcloud']);
        $client->fill([
            'client_secret_hash' => PasswordHasher::hash($clientSecret),
            'name' => 'Nextcloud',
            'redirect_uris' => OidcClient::encodeUriList([
                'https://cloud.example.org/apps/user_oidc/code',
            ]),
            'post_logout_redirect_uris' => OidcClient::encodeUriList([
                'https://cloud.example.org/',
            ]),
            'is_trusted' => true,
            'is_active' => true,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        if (!$client->exists) {
            $client->created_at = Carbon::now();
        }
        $client->save();
        if ($client->wasRecentlyCreated) {
            $this->report['counts']['oidc_clients']++;
        }
        $this->report['oidc']['client_id'] = 'dev-nextcloud';
        $this->report['oidc']['client_secret'] = $clientSecret;

        // Der Bestandsfall: Dieses Mitglied hat drüben schon ein Konto, seine
        // Kennung wurde von Hand eingetragen. Alle anderen bekommen cm-<id>.
        $users[0]->external_uid = 'bestandskonto';
        $users[0]->save();
        $this->report['oidc']['external_uid_user'] = (string) $users[0]->email;

        $this->seedOidcGrants($client, $users);
    }

    private function seedOidcSigningKey(): void
    {
        try {
            $crypto = new SecretBoxCryptoService(OidcSigningKeyService::KEY_ENV);
        } catch (\RuntimeException) {
            $this->report['warnings'][] = 'OIDC_SIGNING_KEY_SECRET fehlt oder ist unbrauchbar - '
                . 'der Provider bleibt ohne Signierschlüssel. Nach dem Setzen hilft '
                . '"ddev php bin/oidc_admin.php key:generate".';

            return;
        }

        // Ein schon aktiver Schlüssel bleibt: Jeder append-Lauf löste sonst den
        // bisherigen ab, und die Schlüssel stapelten sich in der Tabelle.
        $keyService = new OidcSigningKeyService($crypto);
        if ($keyService->activeKey() !== null) {
            return;
        }

        $keyService->generateKey();
        $this->report['counts']['oidc_signing_keys']++;
    }

    /**
     * Ein offener und ein verbrauchter Code, dazu das Token aus dem verbrauchten.
     *
     * Die Challenge ist fest und ihr Verifier steht im Bericht: Nur so lässt
     * sich der Tausch am Token-Endpunkt im Dev von Hand nachspielen.
     *
     * Die beiden Codes tragen verschieden alte Anmeldezeiten: Der offene kommt
     * aus einer Sitzung von vor zehn Minuten, der verbrauchte aus einer von vor
     * acht Stunden. Damit zeigt der Bestand beides, was `auth_time` im
     * Anmeldezeugnis unterscheiden soll - frisch angemeldet und lange
     * angemeldet. Ohne Angabe sähen beide Zeugnisse gleich aus, und der Wert
     * wäre im Dev nicht zu prüfen.
     *
     * @param array<int, \App\Models\User> $users
     */
    private function seedOidcGrants(OidcClient $client, array $users): void
    {
        $redirectUri = 'https://cloud.example.org/apps/user_oidc/code';
        $scope = 'openid profile email groups';
        $codeService = new AuthorizationCodeService();
        $challenge = rtrim(
            strtr(base64_encode(hash('sha256', self::DEV_SEED_CODE_VERIFIER, true)), '+/', '-_'),
            '='
        );

        $freshLogin = time() - 10 * 60;
        $oldLogin = time() - 8 * 3600;

        $openCode = $codeService->issue(
            $client,
            (int) $users[0]->id,
            $redirectUri,
            $scope,
            bin2hex(random_bytes(8)),
            $challenge,
            $freshLogin
        );
        $this->report['counts']['oidc_auth_codes']++;
        $this->report['oidc']['open_code'] = $openCode;
        $this->report['oidc']['code_verifier'] = self::DEV_SEED_CODE_VERIFIER;
        $this->report['oidc']['open_code_authenticated_at'] = date('Y-m-d H:i:s', $freshLogin);

        if (!isset($users[1])) {
            return;
        }

        $usedCode = $codeService->issue(
            $client,
            (int) $users[1]->id,
            $redirectUri,
            $scope,
            bin2hex(random_bytes(8)),
            $challenge,
            $oldLogin
        );
        $this->report['counts']['oidc_auth_codes']++;
        $this->report['oidc']['used_code_authenticated_at'] = date('Y-m-d H:i:s', $oldLogin);

        $stored = OidcAuthCode::query()
            ->where('code_hash', AuthorizationCodeService::hashCode($usedCode))
            ->first();

        if ($stored === null) {
            return;
        }

        $stored->used_at = Carbon::now();
        $stored->save();

        (new AccessTokenService())->issueForCode($stored);
        $this->report['counts']['oidc_access_tokens']++;
    }

    /**
     * Zielgruppen der Termine. Jeder Projekttermin gilt für sein Projekt; jeder
     * fünfte zusätzlich für eine Stimmgruppe, jeder siebte für eine Rolle (eigene
     * Zeilen, also ODER). Jeder neunte ab dem fünften wird eine kombinierte
     * Zeile "Sopran UND Projekt". Termine ohne Projekt gelten für alle.
     */
    private function seedEventAudience(array $projectEvents, array $roles, array $voiceData): void
    {
        $groups = array_values($voiceData['groups'] ?? []);
        $voiceGroupIds = array_values(array_map(static fn($group) => (int) $group->id, $groups));
        $roleIds = array_values(array_map(static fn($role) => (int) $role->id, $roles));
        $soprano = null;
        foreach ($groups as $group) {
            if (str_starts_with((string) $group->name, 'Sopran')) {
                $soprano = (int) $group->id;
                break;
            }
        }
        $filters = new AudienceFilterService();

        foreach ($projectEvents as $projectId => $events) {
            $index = 0;
            foreach ($events as $event) {
                $sets = [['project' => [(int) $projectId]]];
                if ($soprano !== null && $index % 9 === 4) {
                    $sets = [['voice_group' => [$soprano], 'project' => [(int) $projectId]]];
                }
                if ($index % 5 === 0 && $voiceGroupIds !== []) {
                    $sets[] = ['voice_group' => [$voiceGroupIds[$index % count($voiceGroupIds)]]];
                }
                if ($index % 7 === 0 && $roleIds !== []) {
                    $sets[] = ['role' => [$roleIds[$index % count($roleIds)]]];
                }
                foreach ($sets as $conditions) {
                    $filters->create($conditions, 'event_id', (int) $event->id);
                }

                $index++;
            }
        }

        foreach (Event::query()->whereDoesntHave('audienceFilters')->pluck('id') as $eventId) {
            $filters->create([], 'event_id', (int) $eventId);
        }

        $this->report['counts']['audience_filters_events'] = (int) Capsule::table('audience_filters')
            ->whereNotNull('event_id')->count();
    }

    /**
     * Ein Konzertprogramm am Abendkonzert des neuesten Projekts, gemeinsam mit
     * einem Gastchor: eigene Projektlieder (eines bewusst nicht eingeplant, damit
     * der Abgleich etwas meldet), zwei Lieder des Gastchors, ein gemeinsames
     * Lied, Begrüßung, Pause und ein Umbau, der nicht ins Programmheft gehört.
     * Die Matinee desselben Projekts bleibt ohne Programm - sie ist das Ziel
     * zum Ausprobieren von "Programm kopieren".
     *
     * @param array<int, array<int, Event>> $projectEvents keyed by project id
     */
    private function seedPrograms(array $projectEvents): void
    {
        $concert = null;
        foreach ($projectEvents as $projectId => $events) {
            foreach ($events as $event) {
                $isConcert = str_starts_with((string) $event->title, 'Auftritt Abendkonzert');
                if ($isConcert && ($concert === null || $event->starts_at > $concert[1]->starts_at)) {
                    $concert = [(int) $projectId, $event];
                }
            }
        }
        if ($concert === null) {
            $this->report['warnings'][] = 'No evening concert available for program seeding.';
            return;
        }
        [$projectId, $event] = $concert;

        $songs = Song::query()
            ->assignedToProject($projectId)
            ->orderBy('title')
            ->get()
            ->values();
        if ($songs->count() < 3) {
            $this->report['warnings'][] = 'Not enough project songs available for program seeding.';
            return;
        }
        // Ein Lied ohne Dauer zuerst, damit "nicht angegeben" zu sehen ist; das
        // letzte Projektlied bleibt immer draußen, damit der Abgleich etwas meldet.
        $planned = $songs
            ->sortBy(static fn (Song $song): int => $song->duration_seconds === null ? 0 : 1)
            ->take(min(4, $songs->count() - 1))
            ->values();
        $beforeBreak = $planned->slice(0, (int) ceil($planned->count() / 2))->values();
        $afterBreak = $planned->slice($beforeBreak->count())->values();

        $program = Program::create([
            'event_id' => $event->id,
            'project_id' => $projectId,
            'created_by_user_id' => null,
        ]);
        $this->report['counts']['programs']++;

        $items = [
            ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'Begrüßung', 'performers' => 'Obfrau',
                'duration_seconds' => 180, 'notes' => 'Handmikro links, Licht auf Saal halb.'],
        ];
        foreach ($beforeBreak as $index => $song) {
            $items[] = $index === 0
                ? ['type' => ProgramItem::TYPE_SONG, 'song_id' => $song->id,
                    'notes' => 'Einsatz vom Klavier, Ton vorher anspielen.']
                : ['type' => ProgramItem::TYPE_SONG, 'song_id' => $song->id];
        }
        $items = array_merge($items, [
            ['type' => ProgramItem::TYPE_CHANGEOVER, 'title' => 'Umbau für den Gastchor', 'duration_seconds' => 120,
                'notes' => 'Podest 2 raus, zwei Standmikros nach vorne.', 'show_in_booklet' => false],
            // Eine Rede ohne Titel: Der Planer zeigt dann die Art und dahinter, wer spricht.
            ['type' => ProgramItem::TYPE_SPEECH, 'performers' => 'Chorleitung', 'duration_seconds' => 60,
                'notes' => 'Kurz den Gastchor vorstellen.'],
            ['type' => ProgramItem::TYPE_EXTERNAL_SONG, 'title' => 'Northern Lights', 'composer' => 'Ola Gjeilo',
                'performers' => 'Gastchor Vokalwerk', 'duration_seconds' => 270],
            ['type' => ProgramItem::TYPE_EXTERNAL_SONG, 'title' => 'Bogoroditse Devo', 'composer' => 'S. Rachmaninow',
                'arranger' => 'K. Gruber', 'performers' => 'Gastchor Vokalwerk', 'duration_seconds' => 200],
            ['type' => ProgramItem::TYPE_BREAK, 'title' => 'Pause', 'duration_seconds' => 1200],
        ]);
        foreach ($afterBreak as $index => $song) {
            $items[] = $index === $afterBreak->count() - 1
                ? ['type' => ProgramItem::TYPE_SONG, 'song_id' => $song->id, 'performers' => 'beide Chöre']
                : ['type' => ProgramItem::TYPE_SONG, 'song_id' => $song->id];
        }
        $items[] = ['type' => ProgramItem::TYPE_OTHER, 'title' => 'Blumen und Dank', 'duration_seconds' => 120,
            'notes' => 'Blumen stehen hinter der Bühne rechts.'];

        foreach ($items as $position => $attributes) {
            $song = isset($attributes['song_id']) ? $songs->firstWhere('id', $attributes['song_id']) : null;
            ProgramItem::create(array_merge([
                'program_id' => $program->id,
                'position' => $position + 1,
                'title' => $song?->title,
                'show_in_booklet' => ProgramItem::defaultShowInBooklet($attributes['type']),
            ], $attributes));
            $this->report['counts']['program_items']++;
        }
    }

    private function seedGlobalEvents(array $projects, array $eventTypes, int $count): void
    {
        if (count($projects) === 0) {
            $this->report['warnings'][] = 'No projects available for deriving global event dates.';
            return;
        }

        $firstYear = (int) substr((string) $projects[0]->start_date, 0, 4);
        $lastYear = (int) substr((string) $projects[count($projects) - 1]->start_date, 0, 4);

        $dates = [];
        for ($year = $firstYear; $year <= $lastYear; $year++) {
            $dates[] = new DateTimeImmutable(sprintf('%d-01-15 18:30:00', $year));
            $dates[] = new DateTimeImmutable(sprintf('%d-07-10 18:30:00', $year));
            $dates[] = new DateTimeImmutable(sprintf('%d-12-28 18:30:00', $year));
            $dates[] = new DateTimeImmutable(sprintf('%d-11-15 18:30:00', $year));
        }

        for ($i = 0; $i < $count; $i++) {
            $eventDate = $dates[$i % count($dates)];
            Event::create([
                'title' => 'Vereinssitzung ' . ($i + 1),
                'starts_at' => $eventDate->format('Y-m-d') . ' 19:00:00',
                'ends_at' => $eventDate->format('Y-m-d') . ' 21:00:00',
                'event_type_id' => $eventTypes['Sitzung']->id,
                'series_id' => null,
                'location' => $this->pickLocation(),
            ]);
            $this->report['counts']['events']++;
        }
    }

    /**
     * Ganz- und mehrtägige Termine in den kommenden Wochen: ein Blocker, dessen
     * Uhrzeit noch nicht feststeht, ein Probenwochenende Fr–So mit Uhrzeiten und
     * eine ganztägige Konzertreise Do–So. Ohne Zielgruppe angelegt - der
     * Zielgruppen-Seed gibt solchen Terminen "alle Mitglieder".
     *
     * @param array<string, EventType> $eventTypes
     */
    private function seedAllDayAndMultiDayEvents(array $eventTypes, DateTimeImmutable $today): void
    {
        $blockerDay = $today->modify('+3 weeks')->modify('next saturday');
        $weekendStart = $today->modify('+5 weeks')->modify('next friday');
        $tripStart = $today->modify('+9 weeks')->modify('next thursday');

        $definitions = [
            [
                'title' => 'Konzert in der Pfarrkirche (Uhrzeit folgt)',
                'type' => 'Auftritt',
                'starts_at' => $blockerDay->format('Y-m-d') . ' 00:00:00',
                'ends_at' => $blockerDay->format('Y-m-d') . ' 23:59:59',
                'is_all_day' => true,
            ],
            [
                'title' => 'Probenwochenende',
                'type' => 'Probe',
                'starts_at' => $weekendStart->format('Y-m-d') . ' 18:00:00',
                'ends_at' => $weekendStart->modify('+2 days')->format('Y-m-d') . ' 14:00:00',
                'is_all_day' => false,
            ],
            [
                'title' => 'Konzertreise',
                'type' => 'Auftritt',
                'starts_at' => $tripStart->format('Y-m-d') . ' 00:00:00',
                'ends_at' => $tripStart->modify('+3 days')->format('Y-m-d') . ' 23:59:59',
                'is_all_day' => true,
            ],
        ];

        foreach ($definitions as $definition) {
            Event::create([
                'title' => $definition['title'],
                'starts_at' => $definition['starts_at'],
                'ends_at' => $definition['ends_at'],
                'is_all_day' => $definition['is_all_day'],
                'event_type_id' => $eventTypes[$definition['type']]->id,
                'series_id' => null,
                'location' => $this->pickLocation(),
            ]);
            $this->report['counts']['events']++;
        }
    }

    private function seedEventNotes(array $activeUsers): void
    {
        if ($activeUsers === []) {
            return;
        }

        // Rohwerte statt Model-Casts: noteEventIds() vergleicht Zeichenketten im Format Y-m-d H:i:s.
        $startsById = Event::query()->toBase()->pluck('starts_at', 'id')->all();
        if ($startsById === []) {
            return;
        }

        $selection = self::noteEventIds($startsById, new DateTimeImmutable(), 36);

        $historyDefinitions = [
            ['comment' => 'Bitte 15 Minuten vor Beginn da sein.', 'is_private' => false],
            ['comment' => 'Raumschlüssel liegt beim Portier bereit.', 'is_private' => false],
            ['comment' => 'Eigene Anfahrt mit dem Vorstand abstimmen.', 'is_private' => true],
            ['comment' => 'Nach dem Termin kurzes Nachgespräch mit der Chorleitung.', 'is_private' => true],
        ];
        foreach ($selection['history'] as $index => $eventId) {
            $noteCount = ($index % 3 === 0) ? 2 : 1;
            for ($slot = 0; $slot < $noteCount; $slot++) {
                $definition = $historyDefinitions[($index + $slot) % count($historyDefinitions)];
                $this->seedEventNote($eventId, $activeUsers[($index + $slot) % count($activeUsers)], $definition);
            }
        }

        // Kommende Termine bekommen öffentliche Ansagen, damit jede Person das Abzeichen sieht.
        $upcomingDefinitions = [
            ['comment' => 'Bitte die Noten zum neuen Stück mitbringen.', 'is_private' => false],
            ['comment' => 'Wir beginnen pünktlich mit dem Einsingen.', 'is_private' => false],
            ['comment' => 'Kleidung: schwarz, Mappe einheitlich.', 'is_private' => false],
        ];
        foreach ($selection['upcoming'] as $index => $eventId) {
            $noteCount = ($index % 2 === 0) ? 2 : 1;
            for ($slot = 0; $slot < $noteCount; $slot++) {
                $definition = $upcomingDefinitions[($index + $slot) % count($upcomingDefinitions)];
                $this->seedEventNote($eventId, $activeUsers[($index + $slot) % count($activeUsers)], $definition);
            }
        }
    }

    /**
     * Welche Termine im Seed Bemerkungen tragen: die ältesten nach ID (Historie) und jeder
     * zweite der nächsten acht kommenden, beginnend mit dem nächsten. Ohne die kommenden
     * zeigten Liste und Plan das Bemerkungs-Abzeichen nie.
     *
     * @param array<int, string> $startsById Beginn je Termin-ID im Format Y-m-d H:i:s
     * @return array{history: list<int>, upcoming: list<int>}
     */
    public static function noteEventIds(array $startsById, DateTimeImmutable $now, int $historyLimit): array
    {
        $ids = array_map('intval', array_keys($startsById));
        sort($ids);
        $history = array_slice($ids, 0, $historyLimit);

        $nowValue = $now->format('Y-m-d H:i:s');
        $upcomingStarts = array_filter(
            $startsById,
            static fn (string $startsAt, int $id): bool => $startsAt > $nowValue && !in_array($id, $history, true),
            ARRAY_FILTER_USE_BOTH
        );
        asort($upcomingStarts);
        $nextIds = array_slice(array_keys($upcomingStarts), 0, 8);

        $upcoming = [];
        foreach ($nextIds as $position => $id) {
            if ($position % 2 === 0) {
                $upcoming[] = (int) $id;
            }
        }

        return ['history' => $history, 'upcoming' => $upcoming];
    }

    /**
     * @param array{comment: string, is_private: bool} $definition
     */
    private function seedEventNote(int $eventId, User $author, array $definition): void
    {
        $note = Comment::updateOrCreate(
            [
                'entity_type' => Event::ENTITY_TYPE,
                'entity_id' => $eventId,
                'user_id' => $author->id,
                'comment' => $definition['comment'],
            ],
            [
                'is_private' => $definition['is_private'],
            ]
        );

        if ($note->wasRecentlyCreated) {
            $this->report['counts']['event_notes']++;
        }
    }

    private function seedAttendance(array $projectMembers, array $projectEvents): void
    {
        $statuses = Attendance::RECORDED_STATUSES;

        foreach ($projectEvents as $projectId => $events) {
            $memberIds = $projectMembers[$projectId] ?? [];
            foreach ($events as $event) {
                foreach ($memberIds as $userId) {
                    // Etwa jedes siebte Mitglied ist fast immer da. Ohne diesen Kern
                    // läge bei gleichverteiltem Würfeln niemand über 90 %, und die
                    // Liste "Immer dabei" in den Anwesenheitsquoten bliebe leer.
                    $isCore = $userId % 7 === 0;
                    if (mt_rand(1, 100) > ($isCore ? 99 : 92)) {
                        continue;
                    }

                    $roll = mt_rand(1, 100);
                    if ($roll <= ($isCore ? 97 : 78)) {
                        $status = $statuses[0];
                    } elseif ($roll <= 93) {
                        $status = $statuses[1];
                    } else {
                        $status = $statuses[2];
                    }

                    $note = null;
                    if (mt_rand(1, 100) <= 12) {
                        $note = $status === Attendance::STATUS_EXCUSED ? 'Krank gemeldet' : 'Automatisch generierte Notiz';
                    }

                    // Vereinzelt eine Notiz ohne Bewertung: dieser offene Eintrag
                    // zählt in keiner Statistik mit und macht den Status "Offen"
                    // in der Anwesenheitsliste direkt sichtbar.
                    if (mt_rand(1, 100) <= 3) {
                        $status = Attendance::STATUS_UNKNOWN;
                        $note = 'Rückmeldung steht noch aus';
                    }

                    Attendance::updateOrCreate(
                        ['event_id' => $event->id, 'user_id' => $userId],
                        ['status' => $status, 'note' => $note]
                    );
                    $this->report['counts']['attendance']++;
                }
            }
        }
    }

    /**
     * Anwesenheit der archivierten Projektmitglieder - nur zu Terminen, die schon
     * stattgefunden haben.
     *
     * Die Anwesenheitstabelle eines Projekts zeigt archivierte Mitglieder mit,
     * gekennzeichnet. Ohne diese Zeilen stünde in Dev neben jedem Namen "0 / 17"
     * und eine Quote von 0 %, und die Ansicht behauptete, diese Personen seien
     * nie da gewesen - genau das Gegenteil dessen, was die Zeile zeigen soll.
     *
     * Nur vergangene Termine: Wer ausgetreten ist, hat an den kommenden Proben
     * nichts mehr verloren, und eine vorab eingetragene Anwesenheit gibt es für
     * ihn nicht.
     *
     * Gewürfelt wird schlechter als bei den Aktiven (zwei Drittel anwesend statt
     * vier Fünftel) und mit einer Lücke gegen Ende: Ein Austritt kommt selten
     * aus dem Nichts, und eine Zeile, die zum Projektende hin ausfranst, ist die
     * plausiblere Geschichte.
     *
     * @param array<int, list<int>> $archivedMembers Projekt => archivierte Mitglieder
     * @param array<int, array<int, Event>> $projectEvents
     */
    private function seedArchivedAttendance(array $archivedMembers, array $projectEvents): void
    {
        $statuses = Attendance::RECORDED_STATUSES;
        $now = new DateTimeImmutable();

        foreach ($archivedMembers as $projectId => $memberIds) {
            $events = $projectEvents[$projectId] ?? [];
            $past = [];
            foreach ($events as $event) {
                if (new DateTimeImmutable((string) $event->starts_at) < $now) {
                    $past[] = $event;
                }
            }

            if ($past === [] || $memberIds === []) {
                continue;
            }

            // Die letzten zwei Fünftel der vergangenen Termine bleiben leer: der
            // Zeitraum, in dem der Austritt bevorstand.
            $recorded = (int) ceil(count($past) * 0.6);

            foreach ($memberIds as $userId) {
                foreach (array_slice($past, 0, $recorded) as $event) {
                    $roll = mt_rand(1, 100);
                    if ($roll <= 66) {
                        $status = $statuses[0];
                    } elseif ($roll <= 88) {
                        $status = $statuses[1];
                    } else {
                        $status = $statuses[2];
                    }

                    Attendance::updateOrCreate(
                        ['event_id' => $event->id, 'user_id' => $userId],
                        ['status' => $status, 'note' => null]
                    );
                    $this->report['counts']['attendance_archived']++;
                }
            }
        }
    }

    /**
     * Marks a realistic subset of future project events with registration
     * configuration, plus at least one past event so the evaluation view
     * has retrospective data to compare registrations against attendance.
     *
     * @param array<int,array<int,Event>> $projectEvents
     */
    private function configureEventRegistrations(array $projectEvents): void
    {
        $now = new DateTimeImmutable();

        $futureEvents = [];
        $pastEvents = [];

        foreach ($projectEvents as $events) {
            foreach ($events as $event) {
                $startsAt = new DateTimeImmutable((string) $event->starts_at);
                if ($startsAt > $now) {
                    $futureEvents[] = $event;
                } else {
                    $pastEvents[] = $event;
                }
            }
        }

        if ($futureEvents === []) {
            $this->report['warnings'][] = 'No future project events available for registration seeding.';
            return;
        }

        usort($futureEvents, fn(Event $a, Event $b) => strcmp((string) $a->starts_at, (string) $b->starts_at));
        usort($pastEvents, fn(Event $a, Event $b) => strcmp((string) $b->starts_at, (string) $a->starts_at));

        // Enable registration on every second future event, deadline 2 days before start by default.
        $enabledFuture = [];
        foreach ($futureEvents as $index => $event) {
            if ($index % 2 !== 0) {
                continue;
            }

            $startsAt = new DateTimeImmutable((string) $event->starts_at);
            $event->registration_enabled = true;
            $event->registration_deadline = Carbon::instance($startsAt->modify('-2 days'));
            $event->save();
            $enabledFuture[] = $event;
        }

        // One event without an explicit deadline (falls back to starts_at).
        if (isset($enabledFuture[0])) {
            $enabledFuture[0]->registration_deadline = null;
            $enabledFuture[0]->save();
        }

        // One event where registration is on but attendance tracking is not required.
        if (isset($enabledFuture[1])) {
            $enabledFuture[1]->attendance_required = false;
            $enabledFuture[1]->save();
        }

        // One event whose deadline falls inside the reminder window, reminder not sent yet.
        if (isset($enabledFuture[2])) {
            $enabledFuture[2]->registration_deadline = Carbon::instance($now->modify('+2 days'));
            $enabledFuture[2]->registration_reminder_sent_at = null;
            $enabledFuture[2]->save();
        }

        // At least one past event with registration enabled, for the "auch vergangene" evaluation view.
        if (isset($pastEvents[0])) {
            $startsAt = new DateTimeImmutable((string) $pastEvents[0]->starts_at);
            $pastEvents[0]->registration_enabled = true;
            $pastEvents[0]->registration_deadline = Carbon::instance($startsAt->modify('-2 days'));
            $pastEvents[0]->save();
        }
    }

    /**
     * Maps active users who share a voice group with a "Stimmvertretung" user
     * to that representative's user id, mirroring AttendanceScopeService's
     * voice-group scoping so proxy-entered registrations look realistic.
     *
     * @return array<int,int>
     */
    private function buildVoiceGroupRepresentatives(): array
    {
        $representatives = User::query()
            ->where('is_active', 1)
            ->whereHas('roles', function ($query) {
                $query->where('name', 'Stimmvertretung');
            })
            ->with('voiceGroups')
            ->get();

        $map = [];
        foreach ($representatives as $representative) {
            foreach ($representative->voiceGroups as $group) {
                $memberIds = User::query()
                    ->where('is_active', 1)
                    ->where('id', '!=', $representative->id)
                    ->whereHas('voiceGroups', function ($query) use ($group) {
                        $query->where('voice_group_id', $group->id);
                    })
                    ->pluck('id');

                foreach ($memberIds as $memberId) {
                    $map[(int) $memberId] = (int) $representative->id;
                }
            }
        }

        return $map;
    }

    private function seedEventRegistrations(array $projectMembers, array $projectEvents): void
    {
        $declineReasons = ['Beruflich verhindert', 'Im Urlaub', 'Krank gemeldet'];
        $voiceReps = $this->buildVoiceGroupRepresentatives();

        foreach ($projectEvents as $projectId => $events) {
            $memberIds = $projectMembers[$projectId] ?? [];

            foreach ($events as $event) {
                if (!(bool) $event->registration_enabled) {
                    continue;
                }

                // Response rate per event varies ~60-80%; the rest stay unregistered on purpose
                // so the response-rate metric in the evaluation view is not always 100%.
                $responseRate = mt_rand(60, 80);

                foreach ($memberIds as $userId) {
                    if (mt_rand(1, 100) > $responseRate) {
                        continue;
                    }

                    $roll = mt_rand(1, 100);
                    if ($roll <= 60) {
                        $status = EventRegistration::STATUS_YES;
                    } elseif ($roll <= 80) {
                        $status = EventRegistration::STATUS_NO;
                    } else {
                        $status = EventRegistration::STATUS_MAYBE;
                    }

                    $note = null;
                    if ($status === EventRegistration::STATUS_NO && mt_rand(1, 100) <= 60) {
                        $note = $declineReasons[mt_rand(0, count($declineReasons) - 1)];
                    }

                    $updatedBy = $userId;
                    if (isset($voiceReps[$userId]) && mt_rand(1, 100) <= 10) {
                        $updatedBy = $voiceReps[$userId];
                    }

                    EventRegistration::updateOrCreate(
                        ['event_id' => $event->id, 'user_id' => $userId],
                        ['status' => $status, 'note' => $note, 'updated_by' => $updatedBy]
                    );
                    $this->report['counts']['event_registrations']++;
                }
            }
        }
    }

    private function seedFinances(array $projects, int $count, int $attachmentCount): void
    {
        $startDate = new DateTimeImmutable(sprintf('%d-01-01', (int) date('Y') - 2));
        $endDate = new DateTimeImmutable(sprintf('%d-12-31', (int) date('Y')));

        // Beschreibung und Gruppe als Paar: Vorher liefen beide Listen unabhängig
        // im Kreis, und "Verpflegung" stand unter "Raummiete" - das verfälschte
        // jeden Blick auf Gruppen und Budget in Dev.
        $descriptionsIncome = [
            ['Mitgliedsbeitrag', 'Mitgliedsbeiträge'],
            ['Konzertkarten', 'Konzert'],
            ['Förderung Gemeinde', 'Förderung'],
            ['Spende Privatperson', 'Sonstiges'],
            ['Sponsoring', 'Förderung'],
        ];

        $descriptionsExpense = [
            ['Raummiete Probe', 'Raummiete'],
            ['Notenmaterial', 'Notenmaterial'],
            ['Technikmiete', 'Technik'],
            ['Reisekosten', 'Reise'],
            ['Verpflegung', 'Konzert'],
            ['Druckkosten', 'Konzert'],
        ];

        $groups = [
            'Mitgliedsbeiträge',
            'Konzert',
            'Förderung',
            'Notenmaterial',
            'Raummiete',
            'Technik',
            'Reise',
            'Sonstiges',
        ];

        // Kostenarten; jede Buchung trägt genau eine davon. Anlässe kommen unten
        // als zweite Gruppe dazu.
        $groupIds = [];
        foreach ($groups as $groupName) {
            $group = FinanceGroup::firstOrCreate(['name' => $groupName]);
            if ($group->wasRecentlyCreated) {
                $this->report['counts']['finance_groups']++;
            }
            $groupIds[$groupName] = $group->id;
        }

        // Zahlungskreise: eine Barkassa und ein Bankkonto mit Anfangsbestand, damit
        // der Kassabericht in Dev von Anfang an prüfbare Bestände zeigt.
        $accountSeeds = [
            ['name' => 'Barkassa', 'type' => FinanceAccount::TYPE_CASH, 'iban' => null,
                'opening_balance' => '350.00', 'sort_order' => 1],
            ['name' => 'Bankkonto', 'type' => FinanceAccount::TYPE_BANK, 'iban' => 'AT911600000100629615',
                'opening_balance' => '4200.00', 'sort_order' => 2],
        ];
        $accounts = [];
        foreach ($accountSeeds as $accountSeed) {
            $account = FinanceAccount::firstOrCreate(
                ['name' => $accountSeed['name']],
                [
                    'type' => $accountSeed['type'],
                    'iban' => $accountSeed['iban'],
                    'opening_balance' => $accountSeed['opening_balance'],
                    'opening_date' => $startDate->format('Y-m-d'),
                    'is_active' => true,
                    'sort_order' => $accountSeed['sort_order'],
                ]
            );
            if ($account->wasRecentlyCreated) {
                $this->report['counts']['finance_accounts']++;
            } elseif ((float) $account->opening_balance === 0.0) {
                // Die Migration legt die Konten ohne Anfangsbestand an; in Dev soll der
                // Kassabericht aber von Beginn an prüfbare Bestände zeigen.
                $account->update([
                    'iban' => $account->iban ?? $accountSeed['iban'],
                    'opening_balance' => $accountSeed['opening_balance'],
                    'opening_date' => $startDate->format('Y-m-d'),
                ]);
                $this->report['counts']['finance_accounts']++;
            }
            $accounts[$accountSeed['type']] = $account;
        }

        $runningNumber = ((int) Finance::max('running_number')) + 1;
        $attachmentsLeft = $attachmentCount;

        // Rechnungsnummer und Rechnungsdatum laufen in der Praxis annähernd
        // parallel: Belege werden grob in Eingangsreihenfolge nummeriert.
        // Daher Datumsliste vorab erzeugen und näherungsweise chronologisch
        // sortieren (Jitter erlaubt gelegentliche lokale Umsortierung), sodass
        // die aufsteigende Laufnummer mit dem Datum mitwandert.
        $invoiceDates = [];
        for ($i = 0; $i < $count; $i++) {
            $date = $this->randomDate($startDate, $endDate);
            $invoiceDates[] = [
                'date' => $date,
                'sortKey' => $date->getTimestamp() + mt_rand(-15, 15) * 86400,
            ];
        }
        usort($invoiceDates, static fn(array $a, array $b): int => $a['sortKey'] <=> $b['sortKey']);

        for ($i = 0; $i < $count; $i++) {
            // Zahlungsart und Richtung folgen einem Zehnermuster statt zusammen-
            // hängenden Blöcken. Die Datumsliste ist chronologisch sortiert, ein
            // Blockschema würde daher beides an den Zeitverlauf koppeln: alle
            // Bankeinnahmen lägen in den ersten Jahren, alle Barbuchungen im
            // letzten. Das Muster verteilt beides gleichmäßig über alle Jahre.
            // Sieben von zehn Buchungen laufen über die Bank, und beide Konten
            // haben etwas mehr Ein- als Ausgänge, damit die Bestände über die
            // Jahre nicht ins Minus laufen.
            $slot = $i % 10;
            $paymentMethod = $slot < 7 ? Finance::PAYMENT_METHOD_BANK_TRANSFER : Finance::PAYMENT_METHOD_CASH;
            $isIncome = in_array($slot, [0, 2, 4, 7, 8], true);

            $invoiceDate = $invoiceDates[$i]['date'];
            // Jede zwanzigste Buchung bleibt unbezahlt, damit die Offene-Posten-Liste
            // im Kassabuch in Dev befüllt ist. Slot 3 ist eine Banküberweisung -
            // Bargeld ist immer sofort geflossen und nie ein offener Posten.
            $isOpenItem = $i % 20 === 3;
            $paymentDate = $isOpenItem ? null : $invoiceDate->modify('+' . mt_rand(0, 20) . ' days');

            $project = $projects[$i % count($projects)];
            [$descriptionBase, $groupName] = $isIncome
                ? $descriptionsIncome[$i % count($descriptionsIncome)]
                : $descriptionsExpense[$i % count($descriptionsExpense)];

            // Bargeld bewegt sich in kleinen Beträgen (Kartenverkauf, Verpflegung);
            // vierstellige Summen laufen über die Bank.
            if ($paymentMethod === Finance::PAYMENT_METHOD_CASH) {
                $amount = $isIncome
                    ? mt_rand(500, 30000) / 100
                    : mt_rand(500, 25000) / 100;
            } else {
                $amount = $isIncome
                    ? mt_rand(5000, 350000) / 100
                    : mt_rand(2000, 240000) / 100;
            }

            // Ein Teil der Überweisungen stammt aus einem Kontoauszug-Import und
            // trägt daher einen Import-Hash. Damit ist die Dublettenerkennung in
            // Dev sofort sichtbar, wenn derselbe Auszug erneut eingelesen wird.
            $isImported = $paymentMethod === Finance::PAYMENT_METHOD_BANK_TRANSFER && $i % 12 === 0;

            $finance = Finance::create([
                'running_number' => $runningNumber,
                'invoice_date' => $invoiceDate->format('Y-m-d'),
                'payment_date' => $paymentDate?->format('Y-m-d'),
                'description' => $descriptionBase . ' - ' . $project->name,
                'type' => $isIncome ? Finance::TYPE_INCOME : Finance::TYPE_EXPENSE,
                'amount' => $amount,
                'payment_method' => $paymentMethod,
                'finance_account_id' => $accounts[$paymentMethod === Finance::PAYMENT_METHOD_CASH ? 'cash' : 'bank']->id,
                'import_hash' => $isImported
                    ? hash('sha256', 'seed-bank-statement-' . $runningNumber)
                    : null,
            ]);

            // Mehrere Gruppen je Buchung: Reisekosten gehören zur Chorreise (im
            // laufenden Jahr eine eigene Budget-Kategorie, "Reise" selbst ist nicht
            // budgetiert), jede dritte übrige Buchung zusätzlich zu ihrem Projekt
            // als Anlass. Kein Anlass ist budgetiert - keine Buchung zählt doppelt.
            $assigned = [$groupIds[$groupName]];
            if ($groupName === 'Reise') {
                $assigned[] = $this->seedFinanceGroupId(self::SEED_TRIP_GROUP);
            } elseif ($i % 3 === 0) {
                $assigned[] = $this->seedFinanceGroupId($project->name);
            }
            $finance->groups()->sync($assigned);
            $this->report['counts']['finance_group_assignments'] += count($assigned);

            $this->report['counts']['finances']++;
            if ($isOpenItem) {
                $this->report['counts']['finances_open']++;
            }
            if ($isImported) {
                $this->report['counts']['finances_imported']++;
            }
            $runningNumber++;

            if ($attachmentsLeft > 0 && mt_rand(1, 100) <= 30) {
                // Die Belege wechseln reihum durch die vier Typen, damit im
                // Kassabuch sowohl Anhänge mit als auch ohne Vorschau stehen.
                $fixture = DevSeedAttachmentFixtures::forSlot(
                    $attachmentsLeft,
                    'Beleg zu Laufnummer ' . $finance->running_number
                );
                $belegName = sprintf('beleg-%05d.%s', $finance->running_number, $fixture['extension']);

                $this->seedAttachment(null, [
                    'entity_type' => Finance::ENTITY_TYPE,
                    'entity_id' => $finance->id,
                    'filename' => $belegName,
                    'original_name' => $belegName,
                    'mime_type' => $fixture['mime_type'],
                    'file_size' => strlen($fixture['content']),
                ], $fixture['content']);
                $this->report['counts']['finance_attachments']++;
                $attachmentsLeft--;
            }
        }

        while ($attachmentsLeft > 0) {
            $finance = Finance::orderBy('id', 'desc')->skip($attachmentsLeft - 1)->first();
            if (!$finance) {
                break;
            }

            // Der Auffüllblock bleibt bewusst beim Word-Dokument: so hat das
            // Kassabuch garantiert Belege ohne Vorschau, unabhängig davon, wie
            // die Zufallsauswahl oben ausgegangen ist.
            $fixture = DevSeedAttachmentFixtures::wordDocument(
                'Zusatzbeleg zu Laufnummer ' . $finance->running_number
            );
            $zusatzName = sprintf('beleg-zusatz-%05d.%s', $finance->running_number, $fixture['extension']);

            $this->seedAttachment(null, [
                'entity_type' => Finance::ENTITY_TYPE,
                'entity_id' => $finance->id,
                'filename' => $zusatzName,
                'original_name' => $zusatzName,
                'mime_type' => $fixture['mime_type'],
                'file_size' => strlen($fixture['content']),
            ], $fixture['content']);
            $this->report['counts']['finance_attachments']++;
            $attachmentsLeft--;
        }
    }

    /**
     * Stellt die Startposten der Förderübersicht her, die fehlen, und liefert, wie viele angelegt wurden.
     *
     * Der Reset leert jede Tabelle außer phinxlog (resetTables()), also auch grant_items - und die
     * 17 Startposten stammen aus der Migration, nicht aus dem Seed. Ohne diesen Schritt bliebe die
     * Tabelle nach `reset-and-seed` leer. Vorhandene Posten bleiben unberührt (Name, Reihenfolge,
     * Sichtbarkeit), ein Append-Lauf legt daher nichts doppelt an.
     */
    public static function restoreGrantStartItems(): int
    {
        require_once dirname(__DIR__, 2) . '/db/migrations/20261218101000_create_grant_tables.php';

        $created = 0;
        foreach (\CreateGrantTables::START_ITEMS as $index => $name) {
            $item = GrantItem::query()->firstOrCreate(
                ['name' => $name],
                ['sort_order' => ($index + 1) * 10, 'is_active' => true]
            );
            if ($item->wasRecentlyCreated) {
                $created++;
            }
        }

        return $created;
    }

    /**
     * Förderübersicht: Startposten, Gruppen-Zuordnungen, Posten an Konzert-Ausgaben, laufende Kosten
     * im ersten Halbjahr (der Standardzeitraum von /grants) und das Förderprojekt Konzertreise.
     */
    private function seedGrants(): void
    {
        $this->report['counts']['grant_items'] += self::restoreGrantStartItems();
        $itemIds = GrantItem::query()->pluck('id', 'name')->map(static fn($id): int => (int) $id)->all();
        $persistence = new GrantPersistence(new GrantQuery());

        foreach (self::GRANT_GROUP_ITEMS as $groupName => $itemName) {
            $group = FinanceGroup::query()->where('name', $groupName)->first();
            if ($group === null || (int) $group->grant_item_id === $itemIds[$itemName]) {
                continue;
            }
            $persistence->assignGroupItem((int) $group->id, $itemIds[$itemName]);
            $this->report['counts']['finance_group_grant_items']++;
        }

        $this->seedConcertGrantItems($itemIds);
        $this->seedGrantRunningCosts($itemIds);
        $this->seedGrantTrip($persistence, $itemIds);
    }

    /**
     * Ausgaben der gemischten Gruppe „Konzert“ bekommen reihum einen eigenen Posten oder keinen.
     * Nur Buchungen ohne Posten werden angefasst; die Reihenfolge nach id bleibt zwischen Läufen stabil.
     *
     * @param array<string, int> $itemIds
     */
    private function seedConcertGrantItems(array $itemIds): void
    {
        $group = FinanceGroup::query()->where('name', 'Konzert')->first();
        if ($group === null) {
            return;
        }

        $expenses = $group->finances()
            ->where('finances.type', Finance::TYPE_EXPENSE)
            ->whereNull('finances.reversal_of_id')
            ->orderBy('finances.id')
            ->get();

        foreach ($expenses as $expense) {
            $itemName = null;
            foreach (self::GRANT_CONCERT_ITEMS as $prefix => $candidate) {
                if (str_starts_with((string) $expense->description, $prefix)) {
                    $itemName = $candidate;
                }
            }
            if ($itemName === null || $expense->grant_item_id !== null) {
                continue;
            }
            $expense->update(['grant_item_id' => $itemIds[$itemName]]);
            $this->report['counts']['finance_grant_items']++;
        }
    }

    /**
     * @param array<string, int> $itemIds
     */
    private function seedGrantRunningCosts(array $itemIds): void
    {
        $year = (int) date('Y');
        $bank = FinanceAccount::query()->where('type', FinanceAccount::TYPE_BANK)->orderBy('id')->first();

        foreach (self::GRANT_RUNNING_COSTS as $row) {
            [$description, $groupName, $amount, $monthDay] = $row;
            $group = FinanceGroup::query()->where('name', $groupName)->first();
            if ($group === null) {
                continue;
            }
            $itemId = isset($row[4]) ? $itemIds[$row[4]] : null;
            $receipt = \array_key_exists($description, self::GRANT_RUNNING_COST_RECEIPTS)
                ? self::GRANT_RUNNING_COST_RECEIPTS[$description]
                : 'pdf';
            $date = $year . '-' . $monthDay;
            $this->seedGrantExpense($description, $amount, $date, $bank, [(int) $group->id], $itemId, $receipt);
        }
    }

    /**
     * @param array<string, int> $itemIds
     */
    private function seedGrantTrip(GrantPersistence $persistence, array $itemIds): void
    {
        $group = FinanceGroup::firstOrCreate(['name' => self::GRANT_TRIP_GROUP]);
        if ($group->wasRecentlyCreated) {
            $this->report['counts']['finance_groups']++;
        }

        $project = GrantProject::query()->where('finance_group_id', $group->id)->first();
        if ($project === null) {
            $year = (int) date('Y') + 1;
            $project = $persistence->createProject(
                self::GRANT_TRIP_NAME,
                (int) $group->id,
                $year . '-05-14',
                $year . '-05-17',
                'Chorreise mit drei Konzerten in Südtirol, gefördert vom Land.'
            );
            $this->report['counts']['grant_projects']++;

            $lines = [];
            foreach (self::GRANT_TRIP_PLAN as [$itemName, $amount, $note]) {
                $lines[] = [
                    'grant_item_id' => $itemIds[$itemName],
                    'cents' => (int) round($amount * 100),
                    'note' => $note,
                ];
            }
            $persistence->replacePlan((int) $project->id, $lines);
            $this->report['counts']['grant_project_plan_items'] += count($lines);
        }

        $bank = FinanceAccount::query()->where('type', FinanceAccount::TYPE_BANK)->orderBy('id')->first();
        $today = new DateTimeImmutable('today');
        foreach (self::GRANT_TRIP_EXPENSES as $expense) {
            $itemId = $expense['item'] === null ? null : $itemIds[$expense['item']];
            $date = $today->modify('-' . $expense['days_ago'] . ' days')->format('Y-m-d');
            $groupIds = [(int) $group->id];
            $this->seedGrantExpense($expense['description'], $expense['amount'], $date, $bank, $groupIds, $itemId, 'pdf');
        }

        $fixture = DevSeedAttachmentFixtures::pdf('Förderzusage Konzertreise Südtirol');
        $attachment = $this->seedAttachment(
            [
                'entity_type' => GrantProject::ENTITY_TYPE,
                'entity_id' => $project->id,
                'original_name' => 'grant-approval-south-tyrol.pdf',
            ],
            [
                'filename' => 'grant-approval-south-tyrol.pdf',
                'mime_type' => $fixture['mime_type'],
                'file_size' => strlen($fixture['content']),
            ],
            $fixture['content']
        );
        if ($attachment->wasRecentlyCreated) {
            $this->report['counts']['grant_project_attachments']++;
        }
    }

    /**
     * Legt eine bezahlte Bankausgabe an, falls es die Beschreibung noch nicht gibt (Append-Läufe).
     *
     * @param list<int> $groupIds
     * @param 'photo'|'office'|'pdf'|null $receipt Art des angehängten Belegs
     */
    private function seedGrantExpense(
        string $description,
        float $amount,
        string $date,
        ?FinanceAccount $account,
        array $groupIds,
        ?int $itemId,
        ?string $receipt = null
    ): void {
        if (Finance::query()->where('description', $description)->exists()) {
            return;
        }

        $finance = Finance::create([
            'running_number' => ((int) Finance::max('running_number')) + 1,
            'invoice_date' => $date,
            'payment_date' => $date,
            'description' => $description,
            'type' => Finance::TYPE_EXPENSE,
            'amount' => $amount,
            'payment_method' => Finance::PAYMENT_METHOD_BANK_TRANSFER,
            'finance_account_id' => $account?->id,
            'grant_item_id' => $itemId,
        ]);
        $finance->groups()->sync($groupIds);
        $this->report['counts']['finances']++;
        $this->report['counts']['finance_group_assignments'] += count($groupIds);
        if ($itemId !== null) {
            $this->report['counts']['finance_grant_items']++;
        }

        if ($receipt === null) {
            return;
        }

        $fixture = match ($receipt) {
            'photo' => DevSeedAttachmentFixtures::receiptPhoto(),
            'office' => DevSeedAttachmentFixtures::docx('Rechnung: ' . $description),
            'pdf' => DevSeedAttachmentFixtures::pdf('Rechnung: ' . $description),
        };
        $name = sprintf('beleg-%05d.%s', $finance->running_number, $fixture['extension']);
        $this->seedAttachment(null, [
            'entity_type' => Finance::ENTITY_TYPE,
            'entity_id' => $finance->id,
            'filename' => $name,
            'original_name' => $name,
            'mime_type' => $fixture['mime_type'],
            'file_size' => strlen($fixture['content']),
        ], $fixture['content']);
        $this->report['counts']['finance_attachments']++;
    }

    /**
     * Änderungsjournal, Stornobuchungen und Jahressperre, damit die
     * Nachvollziehbarkeit im Kassabuch in Dev sichtbar ist.
     */
    private function seedFinanceJournal(): void
    {
        $journal = new FinanceJournalService();
        $userIds = User::orderBy('id')->limit(5)->pluck('id')->all();
        if ($userIds === []) {
            return;
        }

        // Nur Buchungen ohne Journaleintrag: sonst würde jeder Append-Lauf das
        // Journal aller bereits vorhandenen Buchungen erneut aufblähen.
        // whereNotNull in der Unterabfrage ist zwingend: Journaleinträge zum
        // Buchungsabschluss hängen an keiner Buchung, und "id NOT IN (..., NULL)"
        // ist in SQL niemals wahr - ohne den Filter käme hier keine Zeile zurück.
        $bookings = Finance::whereNull('reversal_of_id')
            ->whereNotIn('id', FinanceRevision::whereNotNull('finance_id')->select('finance_id'))
            ->orderBy('id')
            ->get();
        $runningNumber = ((int) Finance::max('running_number')) + 1;

        // Erster Durchgang: die Erfassung selbst.
        foreach ($bookings as $index => $booking) {
            $journal->recordCreate($booking, $userIds[$index % count($userIds)]);
            $this->report['counts']['finance_revisions']++;
        }

        // Zweiter Durchgang: Korrekturen und Stornos passieren im Verein immer
        // erst nach der Erfassung - so stehen sie im Journal auch oben.
        foreach ($bookings as $index => $booking) {
            // Jede fünfzigste Buchung wurde nachträglich korrigiert.
            if ($index % 50 === 13) {
                $before = FinanceJournalService::snapshot($booking);
                $booking->update(['description' => $booking->description . ' (korrigiert)']);
                $journal->recordUpdate(
                    $booking,
                    $before,
                    ['description' => $booking->description],
                    $userIds[$index % count($userIds)]
                );
                $this->report['counts']['finance_revisions']++;
            }

            // Jede hundertste Buchung wurde storniert.
            if ($index % 100 === 29 && $booking->payment_date !== null) {
                $reversal = Finance::create([
                    'running_number' => $runningNumber,
                    'invoice_date' => $booking->invoice_date->format('Y-m-d'),
                    'payment_date' => $booking->payment_date->format('Y-m-d'),
                    'description' => sprintf(
                        'Storno zu Nr. %d: %s',
                        $booking->running_number,
                        $booking->description
                    ),
                    'type' => $booking->type === Finance::TYPE_INCOME ? Finance::TYPE_EXPENSE : Finance::TYPE_INCOME,
                    'amount' => $booking->amount,
                    'payment_method' => $booking->payment_method,
                    'finance_account_id' => $booking->finance_account_id,
                    'reversal_of_id' => $booking->id,
                ]);
                $runningNumber++;
                // Die Gegenbuchung trägt dieselben Gruppen wie das Original.
                $groupIdsOfBooking = $booking->groups()->pluck('finance_groups.id')->all();
                $reversal->groups()->sync($groupIdsOfBooking);
                $this->report['counts']['finance_group_assignments'] += count($groupIdsOfBooking);

                $journal->recordReverse($reversal, $booking, $userIds[$index % count($userIds)]);
                $this->report['counts']['finances']++;
                $this->report['counts']['finance_revisions']++;
            }
        }

        // Damit in Dev auch der Journaleintrag zum Buchungsabschluss sichtbar ist -
        // der einzige, der an keiner einzelnen Buchung hängt -, wird der Stichtag in
        // zwei Schritten gesetzt (siehe financeClosingDates()).
        $budget = new BudgetService();
        [$fiscalDay, $fiscalMonth] = $budget->getFiscalConfig();
        $steps = self::financeClosingDates($budget->defaultFiscalYearStart(), $fiscalDay, $fiscalMonth);

        foreach ($steps as $stepIndex => $closedUntil) {
            $previousClosedUntil = $journal->closedUntil()?->format('Y-m-d');
            $journal->setClosedUntil($closedUntil);

            if ($journal->recordLockChange($previousClosedUntil, $closedUntil, $userIds[$stepIndex % count($userIds)])) {
                $this->report['counts']['finance_revisions']++;
            }
        }
    }

    /**
     * Stichtage für den Buchungsabschluss im Seed, in der Reihenfolge, in der sie
     * gesetzt werden. Abgeschlossen wird immer ein ganzes Geschäftsjahr: zuerst das
     * Ende des drittletzten, dann das des vorletzten. Das zuletzt beendete Jahr
     * bleibt offen, weil es realistisch noch geprüft wird.
     *
     * @return list<string> Daten im Format Y-m-d
     */
    public static function financeClosingDates(int $currentFiscalStartYear, int $fiscalDay, int $fiscalMonth): array
    {
        $budget = new BudgetService();
        $dates = [];
        foreach ([3, 2] as $yearsBack) {
            [, $end] = $budget->datesForYear($currentFiscalStartYear - $yearsBack, $fiscalDay, $fiscalMonth);
            $dates[] = $end->format('Y-m-d');
        }

        return $dates;
    }

    /**
     * Gruppe nach Namen holen oder anlegen und im Bericht mitzählen.
     */
    private function seedFinanceGroupId(string $name): int
    {
        $group = FinanceGroup::firstOrCreate(['name' => $name]);
        if ($group->wasRecentlyCreated) {
            $this->report['counts']['finance_groups']++;
        }

        return (int) $group->id;
    }

    private function seedBudget(): void
    {
        // Use the active fiscal year (not the calendar year) so the seeded budget
        // is visible on the default budget view and overlaps the seeded finances.
        $fiscalYearStart = (new BudgetService())->defaultFiscalYearStart();

        $categories = [
            [
                // Ein Anlass als kurzlebige Kostenart: nur in diesem Jahr budgetiert.
                'group_name' => self::SEED_TRIP_GROUP,
                'type' => Finance::TYPE_EXPENSE,
                'items' => [
                    ['description' => 'Bus Innsbruck–Wien und zurück', 'planned_amount' => 2400.00],
                    ['description' => 'Unterkunft zwei Nächte', 'planned_amount' => 3800.00],
                ],
            ],
            [
                'group_name' => 'Mitgliedsbeiträge',
                'type' => Finance::TYPE_INCOME,
                'items' => [
                    ['description' => 'Jahresbeiträge aktive Mitglieder', 'planned_amount' => 14500.00],
                    ['description' => 'Jahresbeiträge fördernde Mitglieder', 'planned_amount' => 5200.00],
                    ['description' => 'Nachzahlungen Vorjahr', 'planned_amount' => 1200.00],
                ],
            ],
            [
                'group_name' => 'Konzert',
                'type' => Finance::TYPE_INCOME,
                'items' => [
                    ['description' => 'Ticketverkauf Frühlingskonzert', 'planned_amount' => 9200.00],
                    ['description' => 'Ticketverkauf Adventkonzert', 'planned_amount' => 10800.00],
                    ['description' => 'Programmsponsoring Konzertheft', 'planned_amount' => 2500.00],
                ],
            ],
            [
                'group_name' => 'Förderung',
                'type' => Finance::TYPE_INCOME,
                'items' => [
                    ['description' => 'Kulturförderung Gemeinde', 'planned_amount' => 6000.00],
                    ['description' => 'Landesförderung Projektchor', 'planned_amount' => 4500.00],
                    ['description' => 'Zweckspenden', 'planned_amount' => 3000.00],
                ],
            ],
            [
                'group_name' => 'Notenmaterial',
                'type' => Finance::TYPE_EXPENSE,
                'items' => [
                    ['description' => 'Neue Chorsätze Saisonprogramm', 'planned_amount' => 2800.00],
                    ['description' => 'Kopierrechte und Lizenzen', 'planned_amount' => 900.00],
                    ['description' => 'Archivierung und Ersatzdrucke', 'planned_amount' => 450.00],
                ],
            ],
            [
                'group_name' => 'Raummiete',
                'type' => Finance::TYPE_EXPENSE,
                'items' => [
                    ['description' => 'Probenraum Wochentermine', 'planned_amount' => 4200.00],
                    ['description' => 'Saalmiete Hauptprobe', 'planned_amount' => 1500.00],
                    ['description' => 'Lagerraum Notenarchiv', 'planned_amount' => 800.00],
                ],
            ],
            [
                'group_name' => 'Honorare',
                'type' => Finance::TYPE_EXPENSE,
                'items' => [
                    ['description' => 'Chorleitung Proben', 'planned_amount' => 9800.00],
                    ['description' => 'Korrepetition', 'planned_amount' => 2200.00],
                    ['description' => 'Stimmbildung Workshops', 'planned_amount' => 1700.00],
                ],
            ],
            [
                'group_name' => 'Technik',
                'type' => Finance::TYPE_EXPENSE,
                'items' => [
                    ['description' => 'Tontechnik Konzert', 'planned_amount' => 3100.00],
                    ['description' => 'Lichttechnik Bühne', 'planned_amount' => 1900.00],
                    ['description' => 'Mikrofonservice und Ersatzteile', 'planned_amount' => 750.00],
                ],
            ],
        ];

        foreach ($categories as $categoryData) {
            $group = FinanceGroup::firstOrCreate(['name' => $categoryData['group_name']]);
            if ($group->wasRecentlyCreated) {
                $this->report['counts']['finance_groups']++;
            }

            $category = BudgetCategory::updateOrCreate(
                [
                    'fiscal_year_start' => $fiscalYearStart,
                    'finance_group_id' => $group->id,
                    'type' => $categoryData['type'],
                ],
                [
                    'fiscal_year_start' => $fiscalYearStart,
                    'finance_group_id' => $group->id,
                    'type' => $categoryData['type'],
                ]
            );

            if ($category->wasRecentlyCreated) {
                $this->report['counts']['budget_categories']++;
            }

            foreach ($categoryData['items'] as $itemData) {
                $item = BudgetItem::updateOrCreate(
                    [
                        'budget_category_id' => $category->id,
                        'description' => $itemData['description'],
                    ],
                    [
                        'planned_amount' => $itemData['planned_amount'],
                    ]
                );

                if ($item->wasRecentlyCreated) {
                    $this->report['counts']['budget_items']++;
                }
            }
        }
    }

    private function seedAuthData(array $users): void
    {
        $selectedResetUsers = array_slice($this->shuffled($users), 0, 40);
        foreach ($selectedResetUsers as $index => $user) {
            $tokenValue = bin2hex(random_bytes(32));
            $createdAt = (new DateTimeImmutable())->modify('-' . ($index % 6) . ' hours');

            PasswordReset::updateOrCreate(
                ['email' => $user->email],
                [
                    'email' => $user->email,
                    'token_hash' => PasswordHasher::hash($tokenValue),
                    'created_at' => $createdAt->format('Y-m-d H:i:s'),
                ]
            );
            $this->report['counts']['password_resets']++;
        }

        // Drei Lagen, damit beide Fristen Daten hinter sich haben: ein
        // abgelaufenes Token (Index 0-9), ein gültiges aus einer frischen Kette
        // (Index 10-24) und eines, dessen Token noch lange gilt, dessen Kette
        // aber über der Höchstdauer liegt (Index 25-29). Die dritte Lage ist der
        // einzige Weg, die Obergrenze aus Migration 20261013120000 an echten
        // Daten zu sehen - ohne sie sieht jede Kette gleich jung aus.
        $selectedRememberUsers = array_slice($this->shuffled($users), 0, 30);
        foreach ($selectedRememberUsers as $index => $user) {
            $chainOverdue = $index >= 25;
            $expiresAt = (new DateTimeImmutable())->modify(($index < 10 ? '-2' : '+30') . ' days');
            $chainStartedAt = (new DateTimeImmutable())->modify($chainOverdue ? '-200 days' : '-3 days');

            RememberLogin::create([
                'user_id' => $user->id,
                'selector' => bin2hex(random_bytes(9)),
                'token_hash' => PasswordHasher::hash(bin2hex(random_bytes(32))),
                'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
                'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                'chain_started_at' => $chainStartedAt->format('Y-m-d H:i:s'),
                'last_used_at' => null,
                'user_agent' => 'SeedAgent/1.0',
                'ip_address' => '127.0.0.1',
            ]);
            $this->report['counts']['remember_logins']++;
        }
    }

    /**
     * Letzte Anmeldung und Einladungsversand, gestreut über alle Lagen, die der
     * Bearbeiten-Dialog unterscheidet (Migration 20261017120000):
     *
     * - jedes zehnte Mitglied: nie eingeladen, nie angemeldet - von Hand
     *   angelegt, ohne Konto zu nutzen;
     * - zwei von zehn: frisch eingeladen, aber noch nicht angemeldet;
     * - der Rest: vor Monaten eingeladen und seither aktiv, Archivierte zuletzt
     *   vor langer Zeit.
     *
     * Feste Abstände statt Zufall: Dieselbe Seed-Nummer soll dieselben Lagen
     * ergeben, damit sich ein Befund in Dev nachstellen lässt.
     *
     * @param array<int, User> $users
     */
    private function seedAccountActivity(array $users): void
    {
        $now = new DateTimeImmutable();
        $trackedSince = new DateTimeImmutable(User::ACTIVITY_TRACKED_SINCE);

        foreach ($users as $index => $user) {
            $slot = $index % 10;
            $invitationSentAt = null;
            $lastLoginAt = null;

            if ($slot === 1 || $slot === 2) {
                // Frisch eingeladen, aber nie vor Beginn der Erfassung: Nur dann
                // zeigt die Liste "Einladung offen" (User::invitationPending()).
                $invitationSentAt = max(
                    $now->modify('-' . (1 + $index % 6) . ' hours'),
                    $trackedSince->modify('+' . ($index % 50) . ' minutes')
                );
            } elseif ($slot !== 0) {
                $invitationSentAt = $now->modify('-' . (60 + $index * 3) . ' days');
                $lastLoginAt = (bool) $user->is_active
                    ? $now->modify('-' . ($index % 45) . ' days -' . ($index % 11) . ' hours')
                    : $now->modify('-' . (200 + $index) . ' days');
            }

            User::query()->whereKey($user->id)->update([
                'invitation_sent_at' => $invitationSentAt?->format('Y-m-d H:i:s'),
                'last_login_at' => $lastLoginAt?->format('Y-m-d H:i:s'),
            ]);

            if ($invitationSentAt !== null) {
                $this->report['counts']['users_with_invitation_sent']++;
            }
            if ($lastLoginAt !== null) {
                $this->report['counts']['users_with_last_login']++;
            }
        }
    }

    /**
     * Abbestellte Anlässe für einen Teil der Mitglieder.
     *
     * Gespeichert wird nur die Abweichung (siehe Migration 20260830140000),
     * deshalb entstehen hier nur Zeilen für abgeschaltete Anlässe. Ein Drittel
     * der Aktiven bekommt eine, damit im Dev beide Zustände vorkommen und sich
     * die Filterung des Versands überhaupt beobachten lässt.
     *
     * @param array<int, User> $activeUsers
     */
    private function seedNotificationSettings(array $activeUsers): void
    {
        $types = NotificationType::all();
        if ($types === []) {
            return;
        }

        foreach (array_values($activeUsers) as $index => $user) {
            if ($index % 3 !== 0) {
                continue;
            }

            $type = $types[$index % count($types)];

            $setting = UserNotificationSetting::updateOrCreate(
                ['user_id' => $user->id, 'notification_type' => $type, 'channel' => NotificationChannel::MAIL],
                ['enabled' => false]
            );

            if ($setting->wasRecentlyCreated) {
                $this->report['counts']['user_notification_settings']++;
            }

            // Jede zweite dieser Personen hat zusätzlich einen anderen Anlass nur
            // in der Glocke abbestellt - so zeigt das Profil beide Kanäle getrennt.
            if ($index % 2 === 0) {
                $bellType = $types[($index + 1) % count($types)];
                $bellSetting = UserNotificationSetting::updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'notification_type' => $bellType,
                        'channel' => NotificationChannel::IN_APP,
                    ],
                    ['enabled' => false]
                );

                if ($bellSetting->wasRecentlyCreated) {
                    $this->report['counts']['user_notification_settings']++;
                }
            }
        }
    }

    /**
     * Glocken-Einträge für die Testkonten: gemischt gelesen und ungelesen, über
     * mehrere Anlässe, damit Dropdown, Seite und Zähler etwas zu zeigen haben.
     * Die erste Person (die Admin-Person) behält alles ungelesen.
     *
     * @param array<int, User> $activeUsers
     */
    private function seedUserNotifications(array $activeUsers): void
    {
        $activeUsers = array_values($activeUsers);
        if ($activeUsers === []) {
            return;
        }

        $task = Task::query()->orderBy('id')->first();
        $event = Event::query()->orderBy('starts_at')->first();
        $project = Project::query()->orderBy('id')->first();
        $sponsor = Sponsor::query()->orderBy('id')->first();

        $entries = [];
        if ($task !== null) {
            $entries[] = [NotificationType::TASK_COMMENT, 'Neuer Kommentar: ' . $task->name,
                'Ich habe beim Musikhaus angefragt, die Antwort kommt morgen.', '/tasks/' . $task->id, 'task', $task->id];
            $entries[] = [NotificationType::TASK_ASSIGNED, 'Neue Aufgabe: ' . $task->name,
                'Du wurdest eingetragen', '/tasks/' . $task->id, 'task', $task->id];
        }
        if ($event !== null) {
            $entries[] = [NotificationType::EVENT_CHANGED, 'Termin geändert: ' . $event->title,
                'Ort: Pfarrsaal St. Nikolaus', '/events/' . $event->id, 'event', $event->id];
            $entries[] = [NotificationType::EVENT_REGISTRATION_DUE, 'Anmeldung: ' . $event->title,
                'Anmeldeschluss ' . Carbon::tomorrow()->format('d.m.Y') . ' 23:59 Uhr',
                '/registrations/' . $event->id, 'event', $event->id];
        }
        if ($project !== null) {
            $entries[] = [NotificationType::PROJECT_MEMBER_ADDED, 'Neues Projekt: ' . $project->name,
                'Du bist jetzt dabei', '/projects/' . $project->id . '/members', 'project', $project->id];
        }
        $poll = Poll::query()->where('closes_at', '>', Carbon::now())->orderBy('closes_at')->first();
        if ($poll !== null) {
            $entries[] = [NotificationType::POLL_CREATED, 'Neue Umfrage: ' . $poll->title,
                'Läuft bis ' . $poll->closes_at->format('d.m.'), '/polls/' . $poll->id, 'poll', $poll->id];
            $entries[] = [NotificationType::POLL_CLOSING_SOON, 'Umfrage endet bald: ' . $poll->title,
                'Läuft bis ' . $poll->closes_at->format('d.m.'), '/polls/' . $poll->id, 'poll', $poll->id];
        }
        if ($sponsor !== null) {
            $entries[] = [NotificationType::SPONSORING_FOLLOW_UP_DUE, 'Sponsoring-Erinnerung: ' . $sponsor->name,
                'Fällig am ' . Carbon::tomorrow()->format('d.m.Y'), '/sponsoring/sponsors/' . $sponsor->id,
                'sponsor', $sponsor->id];
        }
        if ($entries === []) {
            return;
        }

        $actor = $activeUsers[1] ?? null;
        foreach (array_slice($activeUsers, 0, 8) as $index => $user) {
            foreach ($entries as $offset => [$type, $title, $body, $link, $entityType, $entityId]) {
                $createdAt = Carbon::now()->subHours(($offset + 1) * ($index + 2));
                // Die erste Person behält alles ungelesen, die übrigen haben je
                // einen Teil schon gelesen.
                $isRead = $index > 0 && $offset % 2 === 1;
                $actorId = $actor !== null && (int) $actor->id !== (int) $user->id ? (int) $actor->id : null;

                UserNotification::create([
                    'user_id' => $user->id,
                    'notification_type' => $type,
                    'actor_user_id' => $actorId,
                    'title' => $title,
                    'body' => $body,
                    'link' => $link,
                    'entity_type' => $entityType,
                    'entity_id' => (int) $entityId,
                    'read_at' => $isRead ? $createdAt->copy()->addHour() : null,
                    'created_at' => $createdAt,
                ]);
                $this->report['counts']['user_notifications']++;
            }
        }
    }

    /**
     * Push-Geräte für einige Testkonten, dazu die Warteschlange in allen
     * Endzuständen und abweichende Push-Einstellungen.
     *
     * Die Endpoints liegen unter einem erlaubten Push-Host, gehören aber zu
     * keinem echten Gerät - in ddev ohne VAPID-Schlüssel wird ohnehin nichts
     * versendet. Die Schlüssel sind gültig geformt (65 bzw. 16 Byte), damit
     * sie die Prüfung der Anmeldung bestehen würden.
     *
     * @param array<int, User> $activeUsers
     */
    private function seedPushDevices(array $activeUsers): void
    {
        $activeUsers = array_slice(array_values($activeUsers), 0, 4);
        $base64Url = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $agents = [
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) Version/18.1 Mobile Safari/604.1',
            'Mozilla/5.0 (Linux; Android 15; Pixel 8) Chrome/131.0 Mobile Safari/537.36',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Firefox/133.0',
        ];
        $hosts = [
            'https://web.push.apple.com/seed-',
            'https://fcm.googleapis.com/fcm/send/seed-',
            'https://updates.push.services.mozilla.com/wpush/v2/seed-',
        ];

        $devices = [];
        foreach ($activeUsers as $index => $user) {
            // Die erste Person hat zwei Geräte, damit das Profil "auf 2 Geräten" zeigt.
            $deviceCount = $index === 0 ? 2 : 1;
            for ($n = 0; $n < $deviceCount; $n++) {
                $variant = ($index + $n) % count($hosts);
                $endpoint = $hosts[$variant] . $user->id . '-' . $n;
                $devices[] = PushSubscription::updateOrCreate(
                    ['endpoint_hash' => PushSubscription::hashEndpoint($endpoint)],
                    [
                        'user_id' => $user->id,
                        'endpoint' => $endpoint,
                        'public_key' => $base64Url($this->seedDevicePoint()),
                        'auth_token' => $base64Url(substr(hash('sha256', 'auth' . $endpoint, true), 0, 16)),
                        'user_agent' => $agents[$variant],
                        'created_at' => Carbon::now()->subDays(10 + $index),
                        'last_success_at' => $n === 0 ? Carbon::now()->subDay() : null,
                    ]
                );
                $this->report['counts']['push_subscriptions']++;
            }

            // Wer Push hat, hat bei Aufgaben oft auch Push gewollt - eine
            // Abweichung von der Vorgabe (aus) für das Profil.
            if ($index === 1) {
                $setting = UserNotificationSetting::updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'notification_type' => NotificationType::TASK_ASSIGNED,
                        'channel' => NotificationChannel::PUSH,
                    ],
                    ['enabled' => true]
                );
                if ($setting->wasRecentlyCreated) {
                    $this->report['counts']['user_notification_settings']++;
                }
            }
            // ... und eine Person will Termin-Bemerkungen nicht aufs Handy.
            if ($index === 2) {
                $setting = UserNotificationSetting::updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'notification_type' => NotificationType::EVENT_NOTE,
                        'channel' => NotificationChannel::PUSH,
                    ],
                    ['enabled' => false]
                );
                if ($setting->wasRecentlyCreated) {
                    $this->report['counts']['user_notification_settings']++;
                }
            }
        }

        if ($devices === []) {
            return;
        }

        $event = Event::query()->orderBy('starts_at')->first();
        $title = $event !== null ? 'Termin geändert: ' . $event->title : 'Termin geändert';
        $url = $event !== null ? '/events/' . $event->id : '/events';
        $payload = [
            'title' => $title,
            'body' => 'Ort: Pfarrsaal St. Nikolaus',
            'url' => $url,
            'tag' => NotificationType::EVENT_CHANGED . ':event:' . ($event->id ?? ''),
        ];

        $states = [
            [PushQueueEntry::STATUS_SENT, 1, null, Carbon::now()->subHours(3)],
            [PushQueueEntry::STATUS_FAILED, 1, '503 Service Unavailable', null],
            [PushQueueEntry::STATUS_DEAD, 3, '500 Internal Server Error', null],
        ];
        foreach ($states as $offset => [$status, $attempts, $error, $sentAt]) {
            $device = $devices[$offset % count($devices)];
            PushQueueEntry::create([
                'push_subscription_id' => $device->id,
                'notification_type' => NotificationType::EVENT_CHANGED,
                'payload' => $payload,
                'status' => $status,
                'attempts' => $attempts,
                'max_attempts' => 3,
                'next_attempt_at' => $status === PushQueueEntry::STATUS_FAILED ? Carbon::now()->addMinutes(2) : null,
                'last_error' => $error,
                'sent_at' => $sentAt,
            ]);
            $this->report['counts']['push_queue']++;
        }
    }

    /**
     * Ein echter Punkt auf P-256, wie ihn ein Browser liefert - beliebige
     * 65 Byte würden die Prüfung der Anmeldung nicht bestehen.
     */
    private function seedDevicePoint(): string
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = $key !== false ? (openssl_pkey_get_details($key)['ec'] ?? []) : [];

        return "\x04" . str_pad((string) ($ec['x'] ?? ''), 32, "\0", STR_PAD_LEFT)
            . str_pad((string) ($ec['y'] ?? ''), 32, "\0", STR_PAD_LEFT);
    }

    private function seedAppSettings(): void
    {
        $settings = [
            AppSetting::KEY_APP_NAME => 'Chor-Manager (Seed)',
            AppSetting::KEY_PRIMARY_COLOR => '#E8A817',
            AppSetting::KEY_MAILQUEUE_TRIGGER_MODE => MailQueueTriggerMode::HYBRID,
            AppSetting::KEY_MAILQUEUE_OPPORTUNISTIC_RATE_LIMIT => '10',
            AppSetting::KEY_MAILQUEUE_BATCH_SIZE => '50',
            AppSetting::KEY_REGISTRATION_REMINDER_DAYS_BEFORE => '3',
            AppSetting::KEY_NAME_DISPLAY_FORMAT => 'first_last',
            AppSetting::KEY_LOG_LEVEL => 'INFO',
            AppSetting::KEY_LOG_DB_WRITES => '0',
            AppSetting::KEY_NOTIFICATION_TASK_DUE_DAYS_BEFORE => '3',
            AppSetting::KEY_NOTIFICATION_SPONSORING_FOLLOW_UP_DAYS_BEFORE => '1',
            // Platzhalter-Kennungen der Erklärvideos: Die Kurzanleitung auf der
            // Sponsoring-Übersicht zeigt damit beide Vorschaubilder. Geladen wird
            // erst nach einem Klick; die echten Kennungen trägt die Installation ein.
            AppSetting::KEY_SPONSORING_VIDEO_MEMBER => 'aaaaaaaaaaa',
            AppSetting::KEY_SPONSORING_VIDEO_MEMBER_PORTRAIT => 'ccccccccccc',
            AppSetting::KEY_SPONSORING_VIDEO_ADMIN => 'bbbbbbbbbbb',
        ];

        // Alle Anlässe ausdrücklich eingeschaltet: Im Dev soll sichtbar sein,
        // dass es diese Schalter gibt - ohne Eintrag sieht die Verwaltungsseite
        // zwar gleich aus, aber in app_settings stünde nichts.
        foreach (NotificationType::all() as $notificationType) {
            $settings[NotificationType::settingKey($notificationType)] =
                NotificationType::defaultEnabled($notificationType) ? '1' : '0';
        }

        foreach ($settings as $key => $value) {
            $model = AppSetting::updateOrCreate(
                ['setting_key' => $key],
                [
                    'setting_value' => $value,
                    'binary_content' => '',
                    'mime_type' => 'text/plain',
                ]
            );

            if ($model->wasRecentlyCreated) {
                $this->report['counts']['app_settings']++;
            }
        }
    }

    /**
     * Teamordner mit allen fünf Freigabearten, Unterordnern, mehreren Versionen,
     * Papierkorb-Einträgen und Favoriten. Hochgeladen wird über FileService, damit
     * die Dateien wirklich in der Ablage liegen und ins Backup kommen.
     *
     * Bereits vorhandene Teamordner (Modus append) bleiben unangetastet.
     *
     * @param array<string, Role> $roles
     * @param array{groups: array<string, VoiceGroup>, subs: array<string, mixed>} $voiceData
     * @param array<Project> $projects
     * @param array<User> $activeUsers
     */
    private function seedFileManagement(array $roles, array $voiceData, array $projects, array $activeUsers): void
    {
        if ($activeUsers === []) {
            return;
        }

        $adminUser = $activeUsers[0];
        $admin = new FileActor((int) $adminUser->id, true);

        $upload = function (FileFolder $folder, string $name, array $fixture) use ($admin): void {
            $temp = tempnam(sys_get_temp_dir(), 'seed');
            file_put_contents($temp, $fixture['content']);
            try {
                $result = $this->fileService->upload(
                    $admin,
                    $folder,
                    new UploadedFile($temp, $name, $fixture['mime_type'], strlen($fixture['content']), UPLOAD_ERR_OK)
                );
            } finally {
                @unlink($temp);
            }
            $this->report['counts']['file_versions']++;
            if (!$result->isNewVersion) {
                $this->report['counts']['files']++;
            }
        };

        $root = function (string $name, ?int $quotaMb, array $shares) use ($admin): ?FileFolder {
            if (FileFolder::withTrashed()->whereNull('parent_id')->where('name', $name)->exists()) {
                return null;
            }
            $folder = $this->fileFolderService->createRoot($admin, $name, $quotaMb === null ? null : $quotaMb << 20);
            $this->report['counts']['file_folders']++;
            $this->fileFolderService->setShares($admin, $folder, $shares);
            $this->report['counts']['file_folder_shares'] += count($shares);

            return $folder;
        };

        $child = function (FileFolder $parent, string $name, array $shares = []) use ($admin): FileFolder {
            $folder = $this->fileFolderService->create($admin, $parent, $name);
            $this->report['counts']['file_folders']++;
            if ($shares !== []) {
                $this->fileFolderService->setShares($admin, $folder, $shares);
                $this->report['counts']['file_folder_shares'] += count($shares);
            }

            return $folder;
        };

        $pdf = static fn (string $caption): array => DevSeedAttachmentFixtures::pdf($caption);

        // Freigabe-Zeile im Format von FileFolderService::setShares; alte Zieltypen
        // als Kurzform, all_members als "Alle Mitglieder".
        $share = static fn (string $type, int $referenceId, int $level): array => $type === 'all_members'
            ? ['level' => $level, 'all' => '1']
            : ['level' => $level, 'conditions' => [
                self::SHARE_CONDITION_CATEGORIES[$type]
                    => [$referenceId],
            ]];

        // Noten und Übe-Material: alle lesen, Chorleitung pflegt, jede Stimmgruppe
        // lädt in ihren eigenen Ordner hoch.
        $leadRole = $roles['Chorleitung'] ?? null;
        $notes = $root('Noten & Übe-Material', 500, array_values(array_filter([
            $share('all_members', 0, FileFolderShare::LEVEL_READ),
            $leadRole !== null
                ? $share('role', (int) $leadRole->id, FileFolderShare::LEVEL_EDIT)
                : null,
        ])));
        if ($notes !== null) {
            // Nummeriert, damit die alphabetische Ordnerliste Sopran, Alt, Tenor, Bass zeigt.
            foreach (['Sopran', 'Alt', 'Tenor', 'Bass'] as $position => $voice) {
                $group = $voiceData['groups'][$voice] ?? null;
                $folder = $child($notes, ($position + 1) . ' ' . $voice, $group === null ? [] : [
                    $share('voice_group', (int) $group->id, FileFolderShare::LEVEL_UPLOAD),
                ]);
                $upload($folder, "Einsingen {$voice}.mp3", [
                    'mime_type' => 'audio/mpeg',
                    'content' => $this->silentMp3(40),
                ]);
                $upload($folder, "Stimmauszug {$voice} - Ave verum.pdf", $pdf("Stimmauszug {$voice}"));
            }
            $upload($notes, 'Ave verum corpus - Partitur.pdf', $pdf('Partitur Ave verum, Fassung 1'));
            $upload($notes, 'Ave verum corpus - Partitur.pdf', $pdf('Partitur Ave verum, Fassung 2'));
            $upload($notes, 'Ave verum corpus - Partitur.pdf', $pdf('Partitur Ave verum, Fassung 3'));
            $upload($notes, 'Aussprache Latein.txt', DevSeedAttachmentFixtures::text(
                "Ave verum corpus: 'a-ve 've-rum 'kor-pus.\nC vor e und i wie tsch, g vor e und i wie dsch."
            ));
        }

        // Vorstand: nur die Rolle, dafür mit Verwaltung.
        $boardRole = $roles['Vorstand'] ?? null;
        $board = $root('Vorstand', 200, $boardRole === null ? [] : [
            $share('role', (int) $boardRole->id, FileFolderShare::LEVEL_MANAGE),
        ]);
        if ($board !== null) {
            $minutes = $child($board, 'Protokolle');
            $contracts = $child($board, 'Verträge');
            foreach (['Jänner', 'März', 'Mai'] as $month) {
                $upload($minutes, "Vorstandssitzung {$month} " . date('Y') . '.pdf', $pdf("Protokoll {$month}"));
            }
            $upload($contracts, 'Mietvertrag Probenraum.pdf', $pdf('Mietvertrag Probenraum'));
            $upload($contracts, 'Mietvertrag Probenraum.pdf', $pdf('Mietvertrag Probenraum, Nachtrag'));

            // Dateifreigaben: eine Einladung an alle, ohne den Vorstandsordner zu
            // öffnen; der Mietvertrag für die Kassaführung zum Bearbeiten.
            $upload($board, 'Einladung Jahreshauptversammlung.pdf', $pdf('Einladung Jahreshauptversammlung'));
            // Office-Dokumente, damit sich die Bearbeitung im Browser lokal ausprobieren lässt.
            $upload(
                $board,
                'Protokoll-Vorlage Vorstandssitzung.odt',
                DevSeedAttachmentFixtures::odt('Protokoll der Vorstandssitzung')
            );
            $upload($board, 'Probenplan Herbst.docx', DevSeedAttachmentFixtures::docx('Probenplan Herbst'));
            $invitation = StoredFile::query()->where('folder_id', $board->id)
                ->where('name', 'Einladung Jahreshauptversammlung.pdf')->first();
            $contract = StoredFile::query()->where('folder_id', $contracts->id)
                ->where('name', 'Mietvertrag Probenraum.pdf')->first();
            $fileShares = [];
            if ($invitation !== null) {
                $fileShares[] = [$invitation, [], FileFolderShare::LEVEL_READ];
            }
            $treasurerRole = $roles['Kassier'] ?? null;
            if ($contract !== null && $treasurerRole !== null) {
                $fileShares[] = [$contract, ['role' => [(int) $treasurerRole->id]], FileFolderShare::LEVEL_EDIT];
            }
            foreach ($fileShares as [$sharedFile, $conditions, $level]) {
                $createdShare = FileShare::create([
                    'file_id' => (int) $sharedFile->id,
                    'level' => $level,
                    'created_by' => (int) $adminUser->id,
                ]);
                (new AudienceFilterService())->create($conditions, 'file_share_id', (int) $createdShare->id);
                $this->report['counts']['file_shares']++;
            }

            $old = $child($board, 'Altes Archiv');
            $upload($old, 'Kassabericht 2019.txt', DevSeedAttachmentFixtures::text('Kassabericht 2019 - abgelegt.'));
            $this->fileFolderService->trash($admin, $old);
            $this->report['counts']['files_trashed']++;
        }

        // Laufendes Projekt: Projektmitglieder laden Material hoch.
        $running = null;
        $today = date('Y-m-d');
        foreach ($projects as $project) {
            $start = (string) $project->start_date?->format('Y-m-d');
            $end = (string) $project->end_date?->format('Y-m-d');
            if ($start !== '' && $end !== '' && $start <= $today && $end >= $today) {
                $running = $project;
                break;
            }
        }
        if ($running !== null) {
            $projectFolder = $root('Projekt: ' . $running->name, null, [
                $share('project_members', (int) $running->id, FileFolderShare::LEVEL_UPLOAD),
            ]);
            if ($projectFolder !== null) {
                $upload($projectFolder, 'Probenplan.txt', DevSeedAttachmentFixtures::text(
                    "Dienstag 19:00 Tutti\nDonnerstag 19:00 Registerproben\nSamstag 10:00 Generalprobe"
                ));
                $upload($projectFolder, 'Plakat Entwurf.png', DevSeedAttachmentFixtures::png('Plakat Entwurf'));
                $upload($projectFolder, 'Sitzplan Konzert.pdf', $pdf('Sitzplan'));
            }

            // Kombinierte Freigabe: nur die Soprane, die auch im laufenden Projekt sind.
            $soprano = $voiceData['groups']['Sopran'] ?? null;
            if ($soprano !== null) {
                $rehearsals = $root('Stimmproben ' . $running->name, null, [
                    ['level' => FileFolderShare::LEVEL_READ, 'conditions' => [
                        'voice_group' => [(int) $soprano->id],
                        'project' => [(int) $running->id],
                    ]],
                ]);
                if ($rehearsals !== null) {
                    $upload($rehearsals, 'Sopran Einsingen.mp3', [
                        'mime_type' => 'audio/mpeg',
                        'content' => $this->silentMp3(40),
                    ]);
                }
            }
        }

        // Kombinierte Dateifreigabe: Untergruppe Alt 2 und Rolle Mitglied.
        $alt2 = SubVoice::query()->where('name', 'Alt 2')->first();
        $memberRole = $roles['Mitglied'] ?? null;
        $altPart = StoredFile::query()->where('name', 'Stimmauszug Alt - Ave verum.pdf')->first();
        if ($alt2 !== null && $memberRole !== null && $altPart !== null) {
            $createdShare = FileShare::create([
                'file_id' => (int) $altPart->id,
                'level' => FileFolderShare::LEVEL_READ,
                'created_by' => (int) $adminUser->id,
            ]);
            (new AudienceFilterService())->create([
                'role' => [(int) $memberRole->id],
                'sub_voice' => [(int) $alt2->id],
            ], 'file_share_id', (int) $createdShare->id);
            $this->report['counts']['file_shares']++;
        }

        // Öffentlichkeitsarbeit: einzelnes Mitglied mit Hochladen-Stufe.
        $helper = $activeUsers[min(5, count($activeUsers) - 1)];
        $press = $root('Öffentlichkeitsarbeit', 100, array_values(array_filter([
            $boardRole !== null
                ? $share('role', (int) $boardRole->id, FileFolderShare::LEVEL_EDIT)
                : null,
            $share('user', (int) $helper->id, FileFolderShare::LEVEL_UPLOAD),
        ])));
        if ($press !== null) {
            $photos = $child($press, 'Fotos Frühjahrskonzert');
            $upload($photos, 'Chorfoto.png', DevSeedAttachmentFixtures::png('Chorfoto'));
            $upload($press, 'Pressetext Frühjahrskonzert.txt', DevSeedAttachmentFixtures::text(
                'Der Chor lädt zum Frühjahrskonzert mit Werken von Mozart, Bruckner und Rheinberger.'
            ));
            $inPress = static fn (string $name): ?StoredFile => StoredFile::query()
                ->where('folder_id', $press->id)
                ->where('name', $name)
                ->first();
            $draft = $inPress('Pressetext Frühjahrskonzert.txt');
            $upload($press, 'Pressetext Entwurf alt.txt', DevSeedAttachmentFixtures::text('Veralteter Entwurf.'));
            $oldDraft = $inPress('Pressetext Entwurf alt.txt');
            if ($oldDraft !== null) {
                $this->fileService->trashFile($admin, $oldDraft);
                $this->report['counts']['files_trashed']++;
            }

            // Favoriten: das Admin-Konto und das helfende Mitglied heften an.
            foreach ([[$adminUser, $notes], [$helper, $press]] as [$user, $folder]) {
                if ($folder !== null) {
                    FileFavorite::firstOrCreate(['user_id' => (int) $user->id, 'folder_id' => (int) $folder->id]);
                    $this->report['counts']['file_favorites']++;
                }
            }
            if ($draft !== null) {
                FileFavorite::firstOrCreate(['user_id' => (int) $helper->id, 'file_id' => (int) $draft->id]);
                $this->report['counts']['file_favorites']++;

                // Öffentliche Links: offen, mit Passwort, abgelaufen.
                $links = [
                    [self::DEV_SEED_PUBLIC_LINK_TOKEN, 'Presse', null, null],
                    [self::DEV_SEED_PROTECTED_LINK_TOKEN, 'Presse mit Passwort', 'seed', Carbon::now()->addMonth()],
                    [bin2hex(random_bytes(16)), 'Alter Link', null, Carbon::now()->subDay()],
                ];
                foreach ($links as [$token, $label, $password, $expiresAt]) {
                    FilePublicLink::create([
                        'file_id' => (int) $draft->id,
                        'token_hash' => hash('sha256', $token),
                        'label' => $label,
                        'password_hash' => $password === null ? null : PasswordHasher::hash($password),
                        'expires_at' => $expiresAt,
                        'created_by' => (int) $adminUser->id,
                    ]);
                    $this->report['counts']['file_public_links']++;
                }
                $this->report['file_public_links'] = [
                    'open' => '/s/' . self::DEV_SEED_PUBLIC_LINK_TOKEN,
                    'password_seed' => '/s/' . self::DEV_SEED_PROTECTED_LINK_TOKEN,
                ];
            }
        }

        $this->report['counts']['audience_filters'] = (int) Capsule::table('audience_filters')->count();
        $this->report['counts']['audience_filter_conditions'] = (int) Capsule::table('audience_filter_conditions')->count();
    }

    private function seedBackups(): void
    {
        $this->backupService->create(BackupService::TYPE_MANUAL, null);
        $this->report['counts']['backups']++;
    }

    private function seedMailQueue(array $activeUsers): void
    {
        $draftNewsletter = Newsletter::query()
            ->where('status', Newsletter::STATUS_DRAFT)
            ->with('project')
            ->orderByDesc('id')
            ->first();

        $sentNewsletter = Newsletter::query()
            ->where('status', Newsletter::STATUS_SENT)
            ->with('project')
            ->orderByDesc('sent_at')
            ->first();

        $newsletterRecipient = null;
        if ($draftNewsletter !== null) {
            $newsletterRecipient = NewsletterRecipient::query()
                ->where('newsletter_id', $draftNewsletter->id)
                ->orderBy('id')
                ->first();
        }

        $sampleUser = $activeUsers[0] ?? null;
        if ($sampleUser === null) {
            return;
        }

        $entries = [];

        if ($newsletterRecipient !== null) {
            $entries[] = [
                'mail_type' => MailQueue::MAIL_TYPE_NEWSLETTER,
                'recipient_email' => $sampleUser->email,
                'subject' => 'Queue: ' . ($draftNewsletter->title ?? 'Newsletter'),
                'body_html' => '<p>Seeded queued newsletter.</p>',
                'payload_json' => [
                    'newsletter_id' => $draftNewsletter->id,
                    'recipient_id' => $newsletterRecipient->id,
                ],
                'status' => MailQueue::STATUS_QUEUED,
                'attempts' => 0,
                'max_attempts' => 3,
                'next_attempt_at' => null,
                'last_attempt_at' => null,
                'sent_at' => null,
                'error_code' => null,
                'error_message' => null,
                'is_retryable' => false,
            ];
        }

        if ($sentNewsletter !== null) {
            $entries[] = [
                'mail_type' => MailQueue::MAIL_TYPE_NEWSLETTER,
                'recipient_email' => $sampleUser->email,
                'subject' => 'Queue: Sent sample',
                'body_html' => '<p>Seeded sent newsletter queue entry.</p>',
                'payload_json' => [
                    'newsletter_id' => $sentNewsletter->id,
                ],
                'status' => MailQueue::STATUS_SENT,
                'attempts' => 1,
                'max_attempts' => 3,
                'next_attempt_at' => null,
                'last_attempt_at' => (new DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s'),
                'sent_at' => (new DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s'),
                'error_code' => null,
                'error_message' => null,
                'is_retryable' => false,
            ];
        }

        // Zugestellte Zurücksetzung: Der Mailtext ist bewusst leer. Nach dem
        // Versand löscht MailDeliveryService ihn für die Mailarten aus
        // MailQueue::SECRET_BODY_MAIL_TYPES, damit der Einmal-Link nicht in der
        // Warteschlangen-Verwaltung nachlesbar bleibt. Ohne diesen Eintrag wäre
        // das in Dev nirgends zu sehen.
        $entries[] = [
            'mail_type' => MailQueue::MAIL_TYPE_PASSWORD_RESET,
            'recipient_email' => $sampleUser->email,
            'subject' => 'Queue: Passwort zurücksetzen (zugestellt)',
            'body_html' => null,
            'payload_json' => [
                'user_id' => $sampleUser->id,
            ],
            'status' => MailQueue::STATUS_SENT,
            'attempts' => 1,
            'max_attempts' => 3,
            'next_attempt_at' => null,
            'last_attempt_at' => (new DateTimeImmutable('-3 hours'))->format('Y-m-d H:i:s'),
            'sent_at' => (new DateTimeImmutable('-3 hours'))->format('Y-m-d H:i:s'),
            'error_code' => null,
            'error_message' => null,
            'is_retryable' => false,
        ];

        $entries[] = [
            'mail_type' => MailQueue::MAIL_TYPE_PASSWORD_RESET,
            'recipient_email' => $sampleUser->email,
            'subject' => 'Queue: Passwort zurücksetzen',
            'body_html' => '<p>Seeded failed password reset mail.</p>',
            // Ohne Token in der Nutzlast: MailQueueService nimmt ihn nicht mehr
            // an, und 20261104120000 hat ihn aus den Altbeständen entfernt. Ein
            // Seed, der ihn weiter einsetzt, zeigte einen Zustand, den die
            // Anwendung nicht mehr herstellen kann.
            'payload_json' => [
                'user_id' => $sampleUser->id,
            ],
            'status' => MailQueue::STATUS_FAILED,
            'attempts' => 1,
            'max_attempts' => 3,
            'next_attempt_at' => (new DateTimeImmutable('+15 minutes'))->format('Y-m-d H:i:s'),
            'last_attempt_at' => (new DateTimeImmutable('-5 minutes'))->format('Y-m-d H:i:s'),
            'sent_at' => null,
            'error_code' => 'smtp_421',
            'error_message' => 'Temporary SMTP error, retry scheduled.',
            'is_retryable' => true,
        ];

        // Liegengebliebene Einladung: Mailtext und Token sind bewusst leer. Eine
        // Mail mit Geheimnis im Text verliert ihn nicht nur beim Erfolg, sondern
        // auch beim endgültigen Scheitern (MailDeliveryService::handleFailure) -
        // sie geht nicht mehr hinaus und braucht ihn nicht mehr. Dieser Eintrag
        // ist deshalb in Dev der einzige Ort, an dem die Einzelansicht ihren
        // Hinweis statt des Rahmens zeigt und der Knopf "erneut einreihen"
        // fehlt (MailQueue::canRetry()).
        $entries[] = [
            'mail_type' => MailQueue::MAIL_TYPE_INVITATION,
            'recipient_email' => 'invalid-seed-address',
            'subject' => 'Queue: Einladung (liegengeblieben)',
            'body_html' => null,
            'payload_json' => [
                'user_id' => $sampleUser->id,
            ],
            'status' => MailQueue::STATUS_DEAD,
            'attempts' => 3,
            'max_attempts' => 3,
            'next_attempt_at' => null,
            'last_attempt_at' => (new DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'),
            'sent_at' => null,
            'error_code' => 'invalid_email',
            'error_message' => 'Permanent failure for invalid recipient address.',
            'is_retryable' => false,
        ];

        // Sicherheitsmeldung: der Hinweis an die bisherige Adresse, nachdem ein
        // Mitglied seine E-Mail-Adresse geändert hat. Ohne diesen Eintrag käme
        // die Mailart `security_notice` in Dev nirgends vor, und die
        // Warteschlangen-Verwaltung zeigte ihre Beschriftung nie.
        $entries[] = [
            'mail_type' => MailQueue::MAIL_TYPE_SECURITY_NOTICE,
            'recipient_email' => 'alte.adresse@example.test',
            'subject' => 'E-Mail-Adresse geändert - Chor-Manager',
            'body_html' => '<p>Seeded notice about a changed e-mail address.</p>',
            'payload_json' => [
                'security_event' => 'email_changed',
                'user_id' => $sampleUser->id,
            ],
            'status' => MailQueue::STATUS_SENT,
            'attempts' => 1,
            'max_attempts' => 3,
            'next_attempt_at' => null,
            'last_attempt_at' => (new DateTimeImmutable('-4 hours'))->format('Y-m-d H:i:s'),
            'sent_at' => (new DateTimeImmutable('-4 hours'))->format('Y-m-d H:i:s'),
            'error_code' => null,
            'error_message' => null,
            'is_retryable' => false,
        ];

        $reminderEvent = Event::query()->orderByDesc('id')->first();
        if ($reminderEvent !== null) {
            $entries[] = [
                // Seit der Erinnerung ein Anlass ist, läuft sie als Benachrichtigung.
                'mail_type' => MailQueue::MAIL_TYPE_NOTIFICATION,
                'recipient_email' => $sampleUser->email,
                'subject' => 'Erinnerung: Anmeldung zu "' . $reminderEvent->title . '"',
                'body_html' => '<p>Seeded queued registration reminder.</p>',
                'payload_json' => [
                    'notification_type' => NotificationType::EVENT_REGISTRATION_DUE,
                    'user_id' => $sampleUser->id,
                    'entity_type' => 'event',
                    'entity_id' => $reminderEvent->id,
                ],
                'status' => MailQueue::STATUS_QUEUED,
                'attempts' => 0,
                'max_attempts' => 3,
                'next_attempt_at' => (new DateTimeImmutable('+5 minutes'))->format('Y-m-d H:i:s'),
                'last_attempt_at' => null,
                'sent_at' => null,
                'error_code' => null,
                'error_message' => null,
                'is_retryable' => false,
            ];
        }

        foreach ($entries as $entry) {
            $model = MailQueue::create($entry);
            if ($model->exists) {
                $this->report['counts']['mail_queue']++;
            }
        }

        $this->seedScalewayDeliveryEvents($sampleUser);
    }

    /**
     * Zwei über Scaleway TEM versandte Mails mit Rückmeldung aus dem Webhook:
     * eine zugestellt, eine hart abgewiesen. Der Weg führt über den
     * MailEventMapperService wie beim echten Webhook, damit Ereignis und
     * Zustand der Mail zusammenpassen.
     */
    private function seedScalewayDeliveryEvents(User $sampleUser): void
    {
        $mapper = new MailEventMapperService();
        $samples = [
            [
                'recipient' => (string) $sampleUser->email,
                'tem_type' => 'email_delivered',
                'normalized' => MailQueue::DELIVERY_STATUS_DELIVERED,
                'response' => [250, '2.0.0 OK'],
            ],
            [
                'recipient' => 'ehemaliges.mitglied@example.test',
                'tem_type' => 'email_dropped',
                'normalized' => MailQueue::DELIVERY_STATUS_BOUNCED,
                'response' => [550, '5.1.1 The email account that you tried to reach does not exist'],
            ],
        ];

        foreach ($samples as $index => $sample) {
            $sentAt = new DateTimeImmutable('-' . (6 - $index) . ' hours');
            $messageId = '<seed-scaleway-' . $index . '@chormanager.local>';

            $queue = MailQueue::create([
                'mail_type' => MailQueue::MAIL_TYPE_NEWSLETTER,
                'recipient_email' => $sample['recipient'],
                'subject' => 'Probenplan Herbst',
                'body_html' => '<p>Seeded Scaleway newsletter.</p>',
                'payload_json' => ['seed' => 'scaleway-webhook'],
                'status' => MailQueue::STATUS_SENT,
                'delivery_status' => MailQueue::DELIVERY_STATUS_ACCEPTED,
                'provider_name' => 'smtp',
                'provider_message_id' => $messageId,
                'attempts' => 1,
                'max_attempts' => 3,
                'last_attempt_at' => $sentAt->format('Y-m-d H:i:s'),
                'sent_at' => $sentAt->format('Y-m-d H:i:s'),
                'is_retryable' => false,
            ]);
            $this->report['counts']['mail_queue']++;

            $occurredAt = $sentAt->modify('+2 minutes');
            $temEvent = [
                'id' => 'seed-tem-event-' . $index,
                'type' => $sample['tem_type'],
                'created_at' => $occurredAt->format(DATE_RFC3339),
                'email_id' => 'seed-tem-email-' . $index,
                'email_to' => $sample['recipient'],
                'email_headers' => [['key' => 'Message-Id', 'value' => $messageId]],
                'email_response_code' => $sample['response'][0],
                'email_response_message' => $sample['response'][1],
            ];

            $mapper->mapEvent([
                'mail_queue_id' => (int) $queue->id,
                'provider_name' => 'scaleway',
                'provider_message_id' => $messageId,
                'source_channel' => MailDeliveryEvent::SOURCE_CHANNEL_WEBHOOK,
                'event_type_normalized' => $sample['normalized'],
                'event_type_raw' => $sample['tem_type'],
                'idempotency_key' => 'scaleway:seed-tem-event-' . $index,
                'occurred_at' => $occurredAt->format('Y-m-d H:i:s'),
                'received_at' => $occurredAt->format('Y-m-d H:i:s'),
                'raw_payload' => (string) json_encode([
                    'Type' => 'Notification',
                    'MessageId' => 'seed-sns-' . $index,
                    'Message' => json_encode($temEvent),
                ]),
            ]);
            $this->report['counts']['mail_delivery_events']++;
        }
    }

    private function seedUserMailAccounts(array $activeUsers, MailCredentialCryptoService $crypto): void
    {
        $selectedUsers = array_slice($this->shuffled($activeUsers), 0, (int) ceil(count($activeUsers) / 2));

        foreach ($selectedUsers as $index => $user) {
            $hasUnseenMail = $index % 3 === 0;
            $unseenCount = $hasUnseenMail ? mt_rand(1, 12) : 0;
            $lastUidSeen = $hasUnseenMail ? (string) random_int(1000, 9999) : null;
            $lastCheckedAt = $hasUnseenMail
                ? (new DateTimeImmutable())->modify('-' . mt_rand(1, 6) . ' hours')->format('Y-m-d H:i:s')
                : null;

            $account = UserMailAccount::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'imap_host' => 'imap.example.org',
                    'imap_port' => 993,
                    'imap_encryption' => UserMailAccount::IMAP_ENCRYPTION_SSL,
                    'smtp_host' => 'smtp.example.org',
                    'smtp_port' => 587,
                    'smtp_encryption' => UserMailAccount::IMAP_ENCRYPTION_TLS,
                    'imap_username' => $user->email,
                    'imap_password_enc' => $crypto->encrypt('dev-seed-' . bin2hex(random_bytes(6))),
                    'imap_enabled' => true,
                    'mail_badge_enabled' => true,
                    'external_webmail_url' => $index % 2 === 0 ? 'https://webmail.example.org/' : null,
                    'mail_last_unseen_count' => $unseenCount,
                    'mail_last_uid_seen' => $lastUidSeen,
                    'mail_last_checked_at' => $lastCheckedAt,
                ]
            );

            if ($account->wasRecentlyCreated) {
                $this->report['counts']['user_mail_accounts']++;
            }
        }
    }

    private function seedSponsorPackages(): array
    {
        $definitions = [
            [
                'name' => 'Bronze',
                'needs_logo_online' => true,
                'description' => 'Kleines Einstiegspaket mit Logo auf ausgewählten Werbemitteln.',
                'min_amount' => 500.00,
                'color' => 'secondary',
                'benefits' => ['Nennung im Programmheft', 'Dankeschön auf der Website'],
            ],
            [
                'name' => 'Silber',
                'needs_logo_print' => true,
                'needs_logo_online' => true,
                'description' => 'Sichtbarkeit bei Konzerten, Website und Programmheft.',
                'min_amount' => 1200.00,
                'color' => 'info',
                'benefits' => ['Logo im Programmheft', 'Logo auf der Website', '2 Freikarten'],
            ],
            [
                'name' => 'Gold',
                'needs_logo_print' => true,
                'needs_logo_online' => true,
                'description' => 'Erweiterte Präsenz mit Ansprache bei Veranstaltungen.',
                'min_amount' => 2500.00,
                'color' => 'warning',
                'benefits' => [
                    'Logo im Programmheft',
                    'Logo auf der Website',
                    'Nennung bei der Ansage',
                    '4 Freikarten',
                ],
            ],
            [
                'name' => 'Hauptsponsor',
                'needs_logo_print' => true,
                'needs_logo_online' => true,
                'description' => 'Exklusive Hauptpartnerschaft für Saison oder Projekt.',
                'min_amount' => 5000.00,
                'color' => 'danger',
                'benefits' => [
                    'Ganzseitige Anzeige im Programmheft',
                    'Banner im Konzertsaal',
                    'Nennung bei der Ansage',
                    'Logo auf Plakaten und Flyern',
                    '10 Freikarten',
                ],
            ],
        ];

        // Was der Sponsor liefert: ab Silber das Logo-Material und der Vertrag,
        // beim Hauptsponsor zusätzlich das Banner für den Saal.
        $deliverablesByPackage = [
            'Silber' => ['Vertrag unterschrieben zurück'],
            'Gold' => ['Vertrag unterschrieben zurück', 'Roll-up für das Foyer übergeben'],
            'Hauptsponsor' => ['Vertrag unterschrieben zurück', 'Banner/Beachflag übergeben'],
        ];

        $packages = [];
        foreach ($definitions as $definition) {
            $benefits = $definition['benefits'];
            unset($definition['benefits']);

            $package = SponsorPackage::updateOrCreate(
                ['name' => $definition['name']],
                $definition
            );

            if ($package->wasRecentlyCreated) {
                $this->report['counts']['sponsor_packages']++;
            }

            // Gegenleistungen nur, solange das Paket noch keine hat - ein zweiter
            // Seed-Lauf soll eine in Dev gepflegte Liste nicht überschreiben.
            if (!$package->benefits()->exists()) {
                foreach ($benefits as $index => $description) {
                    SponsorPackageBenefit::create([
                        'package_id' => $package->id,
                        'description' => $description,
                        'sort_order' => $index,
                    ]);
                    $this->report['counts']['sponsor_package_benefits']++;
                }
            }

            if (!$package->deliverables()->exists()) {
                foreach ($deliverablesByPackage[$package->name] ?? [] as $index => $description) {
                    SponsorPackageDeliverable::create([
                        'package_id' => $package->id,
                        'description' => $description,
                        'sort_order' => $index,
                    ]);
                    $this->report['counts']['sponsor_package_deliverables']++;
                }
            }

            $packages[$package->name] = $package;
        }

        return $packages;
    }

    /**
     * Die letzten beiden Sponsoren legt bewusst ein einfaches Mitglied an -
     * nur so lässt sich das Recht can_create_own_sponsorships im Dev
     * durchklicken (eigene Einträge änderbar, fremde nicht).
     */
    private function seedSponsors(array $activeUsers): array
    {
        $definitions = [
            [
                'type' => Sponsor::TYPE_ORGANIZATION,
                'name' => 'Musikhaus Weber',
                'contact_person' => 'Hannes Weber',
                'email' => 'partnerschaft@musikhaus-weber.local',
                'phone' => '+43 662 401 120',
                'address' => 'Linzer Gasse 12, 5020 Salzburg',
                'website' => 'https://musikhaus-weber.local',
                'notes' => 'Langjähriger Förderer regionaler Kulturprojekte.',
            ],
            [
                'type' => Sponsor::TYPE_ORGANIZATION,
                'name' => 'Kulturstiftung am Fluss',
                'contact_person' => 'Dr. Eva Sonnleitner',
                'email' => 'förderungen@kulturstiftung-fluss.local', // naming:ascii
                'phone' => '+43 662 401 121',
                'address' => 'Uferstraße 8, 5020 Salzburg',
                'website' => 'https://kulturstiftung-fluss.local',
                'notes' => 'Interessiert an Jugend- und Bildungsprojekten.',
            ],
            [
                'type' => Sponsor::TYPE_ORGANIZATION,
                'name' => 'Druckerei Klangfarbe',
                'contact_person' => 'Miriam Pichler',
                'email' => 'miriam.pichler@klangfarbe.local',
                'phone' => '+43 662 401 122',
                'address' => 'Musterweg 5, 5071 Wals',
                'website' => null,
                'notes' => 'Bietet Sachleistungen für Drucksorten an.',
            ],
            // Unterscheidet sich vom Eintrag davor nur durch die Rechtsform: Beim
            // Anlegen über das Formular meldet die Dublettenwarnung genau so ein
            // Paar. Hier eine eigene Filiale, also bewusst ein zweiter Sponsor.
            [
                'type' => Sponsor::TYPE_ORGANIZATION,
                'name' => 'Druckerei Klangfarbe GmbH',
                'contact_person' => 'Thomas Pichler',
                'email' => 'thomas.pichler@klangfarbe.local',
                'phone' => '+43 662 401 129',
                'address' => 'Industriestraße 9, 5020 Salzburg',
                'website' => null,
                'notes' => 'Filiale in der Stadt, eigene Ansprechperson.',
            ],
            [
                'type' => Sponsor::TYPE_ORGANIZATION,
                'name' => 'ProAudio Salzburg',
                'contact_person' => 'Robert Unger',
                'email' => 'office@proaudio-salzburg.local',
                'phone' => '+43 662 401 123',
                'address' => 'Technikpark 3, 5020 Salzburg',
                'website' => 'https://proaudio-salzburg.local',
                'notes' => 'Gute Option für Technik-Sponsoring bei Konzerten.',
            ],
            [
                'type' => Sponsor::TYPE_ORGANIZATION,
                'name' => 'Bankhaus Fortschritt',
                'contact_person' => 'Thomas König',
                'email' => 'kultur@bankhaus-fortschritt.local',
                'phone' => '+43 662 401 124',
                'address' => 'Rathausplatz 1, 5020 Salzburg',
                'website' => 'https://bankhaus-fortschritt.local',
                'notes' => 'Fragt nach Gegenleistungen im Jahresbericht.',
            ],
            [
                'type' => Sponsor::TYPE_ORGANIZATION,
                'name' => 'Hotel Harmonie',
                'contact_person' => 'Sabine Leitner',
                'email' => 'sabine.leitner@hotel-harmonie.local',
                'phone' => '+43 662 401 125',
                'address' => 'Mozartkai 17, 5020 Salzburg',
                'website' => null,
                'notes' => 'Prüft Unterstützung für Gastkünstler-Unterbringung.',
            ],
            [
                'type' => Sponsor::TYPE_PERSON,
                'name' => 'Barbara Singer',
                'contact_person' => 'Barbara Singer',
                'email' => 'barbara.singer@privat.local',
                'phone' => '+43 664 401 126',
                'address' => 'Aiglhofstraße 22, 5020 Salzburg',
                'website' => null,
                'notes' => 'Private Förderin mit starkem Bezug zum Chor.',
            ],
            [
                'type' => Sponsor::TYPE_PERSON,
                'name' => 'Martin Reiter',
                'contact_person' => 'Martin Reiter',
                'email' => 'martin.reiter@privat.local',
                'phone' => null,
                'address' => null,
                'website' => null,
                'notes' => 'Hat nach erstem Konzertbesuch Interesse signalisiert.',
            ],
            [
                'type' => Sponsor::TYPE_ORGANIZATION,
                'name' => 'Bäckerei Morgenstern',
                'contact_person' => 'Lisa Morgenstern',
                'email' => 'kontakt@baeckerei-morgenstern.local', // naming:ascii
                'phone' => '+43 662 401 127',
                'address' => 'Marktplatz 6, 5020 Salzburg',
                'website' => 'https://baeckerei-morgenstern.local', // naming:ascii
                'notes' => 'Frühere Kooperation abgeschlossen, evtl. Wiederaufnahme.',
                'requests_blocked' => true,
                'requests_blocked_note' => 'Bittet ausdrücklich darum, nicht erneut angefragt zu werden.',
            ],
            [
                'type' => Sponsor::TYPE_ORGANIZATION,
                'name' => 'Eventagentur Taktvoll',
                'contact_person' => 'Claudia Aigner',
                'email' => 'claudia.aigner@taktvoll.local',
                'phone' => '+43 662 401 128',
                'address' => 'Messeallee 4, 5020 Salzburg',
                'website' => 'https://taktvoll.local',
                'notes' => 'Interesse an Projektpartnerschaft für Herbstkonzert.',
            ],
        ];

        // Kategorien: überwiegend die allgemeinen Vorgaben der Migration, dazu
        // eine eigene ("Veranstaltungstechnik"), wie sie im Formular beim
        // Tippen entsteht. Zwei Sponsoren bleiben ohne Kategorie.
        $categoryByName = [
            'Musikhaus Weber' => 'Einzelhandel',
            'Kulturstiftung am Fluss' => 'Kultur',
            'Druckerei Klangfarbe' => 'Handwerk',
            'Druckerei Klangfarbe GmbH' => 'Handwerk',
            'ProAudio Salzburg' => 'Veranstaltungstechnik',
            'Bankhaus Fortschritt' => 'Banken & Versicherungen',
            'Hotel Harmonie' => 'Gastronomie',
            'Barbara Singer' => 'Privatperson',
            'Bäckerei Morgenstern' => 'Gastronomie',
        ];
        $categoryIds = $this->seedSponsorCategories(array_values($categoryByName));

        $sponsors = [];
        $activeUserCount = count($activeUsers);
        $definitionIndex = 0;

        foreach ($definitions as $definition) {
            $definition['category_id'] = $categoryIds[$categoryByName[$definition['name']] ?? ''] ?? null;
            $isMemberContributed = $definitionIndex >= count($definitions) - 2;
            if ($isMemberContributed && $activeUserCount > 0) {
                $definition['created_by_user_id'] = $activeUsers[$definitionIndex % $activeUserCount]->id;
            }
            $definitionIndex++;

            $sponsor = Sponsor::updateOrCreate(
                ['name' => $definition['name']],
                $definition
            );

            if ($sponsor->wasRecentlyCreated) {
                $this->report['counts']['sponsors']++;
            }

            $sponsors[$sponsor->name] = $sponsor;
        }

        return $sponsors;
    }

    /**
     * Die allgemeinen Vorgaben der Migration plus die übergebenen Namen. Der
     * Reset leert auch sponsor_categories, deshalb legt der Seed die Vorgaben
     * selbst wieder an - sonst fehlten sie nach jedem reset-and-seed.
     *
     * @param list<string> $names
     * @return array<string, int> Name => Id
     */
    private function seedSponsorCategories(array $names): array
    {
        $ids = [];
        foreach (array_unique(array_merge(SponsorCategory::DEFAULT_NAMES, $names)) as $name) {
            $category = SponsorCategory::firstOrCreate(['name' => $name]);
            if ($category->wasRecentlyCreated) {
                $this->report['counts']['sponsor_categories']++;
            }
            $ids[$name] = (int) $category->id;
        }

        return $ids;
    }

    private function seedSponsorships(array $sponsors, array $packages, array $projects, array $activeUsers): array
    {
        $definitions = [
            'Musikhaus Weber' => [
                [
                    'package' => 'Gold',
                    'project_offset' => -1,
                    'assigned_user_offset' => 0,
                    'amount' => 3200.00,
                    'status' => SponsorshipStatus::ACCEPTED,
                    'paid' => '-7 months',
                    'start_date' => '-8 months',
                    'end_date' => '+4 months',
                    'notes' => 'Aktive Saisonpartnerschaft inklusive Logo auf allen Konzertmedien.',
                ],
                [
                    'package' => 'Silber',
                    'project_offset' => null,
                    'assigned_user_offset' => 1,
                    'amount' => 1500.00,
                    'status' => SponsorshipStatus::CLOSED,
                    'start_date' => '-20 months',
                    'end_date' => '-8 months',
                    'notes' => 'Abgeschlossene Unterstützung für vergangene Konzertreihe.',
                ],
            ],
            'Kulturstiftung am Fluss' => [
                [
                    'package' => 'Hauptsponsor',
                    'project_offset' => -2,
                    'assigned_user_offset' => 2,
                    'amount' => 7500.00,
                    'status' => SponsorshipStatus::REMINDED,
                    'start_date' => '+1 month',
                    'end_date' => '+13 months',
                    'notes' => 'Förderantrag für Jubiläumsprojekt in finaler Abstimmung.',
                ],
            ],
            'Druckerei Klangfarbe' => [
                [
                    'package' => 'Bronze',
                    'project_offset' => -1,
                    'assigned_user_offset' => 3,
                    'amount' => 650.00,
                    'status' => SponsorshipStatus::REQUESTED,
                    'start_date' => '-1 month',
                    'end_date' => '+11 months',
                    'notes' => 'Sachleistung für Programmhefte wurde angeboten.',
                ],
            ],
            'ProAudio Salzburg' => [
                [
                    'package' => 'Silber',
                    'project_offset' => -1,
                    'assigned_user_offset' => 4,
                    'amount' => 1400.00,
                    'status' => SponsorshipStatus::REQUESTED,
                    'start_date' => '+2 months',
                    'end_date' => '+14 months',
                    'notes' => 'Erstgespräch für Technikpartnerschaft geplant.',
                ],
            ],
            'Bankhaus Fortschritt' => [
                [
                    'package' => 'Gold',
                    'project_offset' => null,
                    'assigned_user_offset' => 5,
                    'amount' => 2600.00,
                    'status' => SponsorshipStatus::REMINDED,
                    'start_date' => '-10 months',
                    'end_date' => '+2 months',
                    'notes' => 'Entscheidung vertagt bis nach Budgetrunde.',
                ],
            ],
            'Hotel Harmonie' => [
                [
                    'package' => 'Silber',
                    'project_offset' => -2,
                    'assigned_user_offset' => 6,
                    // Zuständig ist jemand, der nicht mehr aktiv ist: zeigt die
                    // Zeile "bisher ..., nicht mehr aktiv" auf dem Dashboard.
                    'assigned_archived' => true,
                    'amount' => 1800.00,
                    'status' => SponsorshipStatus::REMINDED,
                    'start_date' => '+3 months',
                    'end_date' => '+15 months',
                    'notes' => 'Kombination aus Zimmerkontingent und Geldleistung in Verhandlung.',
                ],
            ],
            'Barbara Singer' => [
                [
                    'package' => 'Bronze',
                    'project_offset' => null,
                    'assigned_user_offset' => 7,
                    'amount' => 800.00,
                    'status' => SponsorshipStatus::ACCEPTED,
                    'paid' => '-3 months',
                    'start_date' => '-4 months',
                    'end_date' => '+8 months',
                    'notes' => 'Private Förderzusage mit jährlicher Verlängerungsoption.',
                ],
            ],
            'Martin Reiter' => [
                [
                    'package' => 'Bronze',
                    'project_offset' => null,
                    // Niemand eingetragen: füllt "Ohne Zuständigkeit" auf dem
                    // Dashboard und den Filter "Niemand" der Sponsorenliste.
                    'assigned_user_offset' => null,
                    'amount' => 500.00,
                    'status' => SponsorshipStatus::REQUESTED,
                    'start_date' => '+1 month',
                    'end_date' => '+12 months',
                    'notes' => 'Nachfragen nach persönlicher Zusage offen.',
                ],
            ],
            'Bäckerei Morgenstern' => [
                [
                    'package' => 'Bronze',
                    'project_offset' => -3,
                    'assigned_user_offset' => 9,
                    'amount' => 700.00,
                    'status' => SponsorshipStatus::DECLINED,
                    'start_date' => '-24 months',
                    'end_date' => '-13 months',
                    'notes' => 'Absage nach der letzten Anfrage, weitere Anfragen sind nicht erwünscht.',
                ],
            ],
            // Zwei Zusagen in verschiedenen Projekten, beide ohne Logo: Die Liste
            // "Logo fehlt" zeigt den Sponsor einmal, mit der früheren Frist.
            'Druckerei Klangfarbe GmbH' => [
                [
                    'package' => 'Silber',
                    'project_offset' => -2,
                    'assigned_user_offset' => 6,
                    'amount' => 900.00,
                    'status' => SponsorshipStatus::ACCEPTED,
                    'start_date' => '-3 months',
                    'end_date' => '+3 months',
                    'notes' => 'Filiale sponsert das Frühjahrskonzert, Logo noch ausständig.',
                ],
                [
                    'package' => 'Silber',
                    'project_offset' => -3,
                    'assigned_user_offset' => 6,
                    'amount' => 900.00,
                    'status' => SponsorshipStatus::ACCEPTED,
                    'start_date' => '-1 month',
                    'end_date' => '+6 months',
                    'notes' => 'Zusage auch für das Folgeprojekt.',
                ],
            ],
            'Eventagentur Taktvoll' => [
                [
                    'package' => 'Hauptsponsor',
                    'project_offset' => -1,
                    'assigned_user_offset' => 10,
                    'amount' => 6200.00,
                    'status' => SponsorshipStatus::ACCEPTED,
                    'start_date' => '-2 months',
                    'end_date' => '+10 months',
                    'notes' => 'Leitpartnerschaft für Herbstprojekt inklusive Social-Media-Paket.',
                ],
                [
                    'package' => 'Gold',
                    'project_offset' => null,
                    // Neben der Zusage mit zuständiger Person: Die Liste nennt
                    // die Person und zugleich den Vorgang ohne.
                    'assigned_user_offset' => null,
                    'amount' => 3000.00,
                    'status' => SponsorshipStatus::REMINDED,
                    'start_date' => '+5 months',
                    'end_date' => '+17 months',
                    'notes' => 'Zusätzliche Kooperation für Sommergala in Vorbereitung.',
                ],
            ],
        ];

        $projectCount = count($projects);
        $activeUserCount = count($activeUsers);
        $sponsorships = [];

        foreach ($definitions as $sponsorName => $items) {
            if (!isset($sponsors[$sponsorName])) {
                continue;
            }

            $sponsor = $sponsors[$sponsorName];

            foreach ($items as $index => $item) {
                if (!isset($packages[$item['package']])) {
                    continue;
                }

                $package = $packages[$item['package']];
                $project = null;
                if ($item['project_offset'] !== null && $projectCount > 0) {
                    $projectIndex = max(0, $projectCount + (int) $item['project_offset']);
                    $project = $projects[$projectIndex] ?? null;
                }

                $assignedUser = null;
                if ($activeUserCount > 0 && $item['assigned_user_offset'] !== null) {
                    $assignedUser = $activeUsers[$item['assigned_user_offset'] % $activeUserCount];
                }

                if (!empty($item['assigned_archived'])) {
                    $assignedUser = User::where('is_active', 0)->orderBy('id')->first() ?? $assignedUser;
                }

                $startDate = (new DateTimeImmutable())->modify($item['start_date'])->format('Y-m-d');
                $endDate = (new DateTimeImmutable())->modify($item['end_date'])->format('Y-m-d');

                $sponsorship = Sponsorship::updateOrCreate(
                    [
                        'sponsor_id' => $sponsor->id,
                        'notes' => $item['notes'],
                    ],
                    [
                        'project_id' => $project?->id,
                        'package_id' => $package->id,
                        'assigned_user_id' => $assignedUser?->id,
                        // Urheber und Zuständige sind bewusst verschieden:
                        // so zeigt der Seed beide Rollen im Rechte-Modell.
                        'created_by_user_id' => $activeUserCount > 0
                            ? $activeUsers[(($item['assigned_user_offset'] ?? 0) + 1) % $activeUserCount]->id
                            : null,
                        'amount' => max((float) $item['amount'], (float) $package->min_amount),
                        'needs_logo_print' => (bool) $package->needs_logo_print,
                        'needs_logo_online' => (bool) $package->needs_logo_online,
                        'status' => $item['status'],
                        'start_date' => $startDate,
                        'end_date' => $endDate,
                        'notes' => $item['notes'],
                    ]
                );

                if ($sponsorship->wasRecentlyCreated) {
                    $this->report['counts']['sponsorships']++;
                }

                $this->seedSponsorshipBenefitsAndPayment($sponsorship, $package, $item, $activeUsers);

                $sponsorships[$sponsorName . '-' . $index] = $sponsorship;
            }
        }

        return $sponsorships;
    }

    /**
     * Gegenleistungen und Zahlungsstand einer Vereinbarung, wie das Formular sie
     * anlegt: die Liste des Pakets als Kopie.
     *
     * Damit Dashboard und Sponsor-Detail in Dev etwas zeigen, ist bei Zusagen
     * ein Teil schon erbracht und ein Teil offen, und nicht jede Zusage ist
     * bezahlt ('paid' in der Definition). Abgeschlossene Vereinbarungen sind
     * erbracht und bezahlt.
     *
     * @param array<string, mixed> $item
     * @param array<int, User> $activeUsers
     */
    /**
     * Logo-Fristen an den drei jüngsten Projekten: eine überschritten, eine in
     * einer Woche, eine in zwei Monaten - so zeigt "Logo fehlt" jede
     * Hervorhebung. Gesetzt wird nur, was noch leer ist.
     *
     * @param list<Project> $projects
     */
    private function seedLogoDeadlines(array $projects): void
    {
        $offsets = [
            -1 => ['print' => '+7 days', 'online' => '+60 days'],
            -2 => ['print' => '-10 days', 'online' => '+20 days'],
            -3 => ['print' => '+60 days', 'online' => '+90 days'],
        ];

        $count = count($projects);
        foreach ($offsets as $offset => $dates) {
            $project = $projects[$count + $offset] ?? null;
            if (!$project instanceof Project || $project->logo_deadline_print !== null) {
                continue;
            }

            $project->update([
                'logo_deadline_print' => (new DateTimeImmutable())->modify($dates['print'])->format('Y-m-d'),
                'logo_deadline_online' => (new DateTimeImmutable())->modify($dates['online'])->format('Y-m-d'),
            ]);
            $this->report['counts']['project_logo_deadlines']++;
        }
    }

    private function seedSponsorshipBenefitsAndPayment(
        Sponsorship $sponsorship,
        SponsorPackage $package,
        array $item,
        array $activeUsers
    ): void {
        $status = (string) $item['status'];
        $paidOffset = $item['paid'] ?? null;
        if ($status === 'closed') {
            $paidOffset ??= (string) $item['start_date'];
        }
        if ($paidOffset !== null && $sponsorship->paid_at === null) {
            $sponsorship->update([
                'paid_at' => (new DateTimeImmutable())->modify((string) $paidOffset)->format('Y-m-d'),
            ]);
        }

        $this->seedSponsorshipDeliverables($sponsorship, $package, $status, $activeUsers, $item);

        if ($sponsorship->benefits()->exists()) {
            return;
        }

        $descriptions = $package->benefits()->pluck('description')->all();
        $deliveredCount = match ($status) {
            'closed' => count($descriptions),
            'accepted' => intdiv(count($descriptions), 2),
            default => 0,
        };
        $deliveredBy = $activeUsers[(int) $item['assigned_user_offset'] % max(1, count($activeUsers))] ?? null;

        foreach ($descriptions as $index => $description) {
            $delivered = $index < $deliveredCount;
            SponsorshipBenefit::create([
                'sponsorship_id' => $sponsorship->id,
                'description' => $description,
                'sort_order' => $index,
                'delivered_at' => $delivered
                    ? (new DateTimeImmutable())->modify('-' . (14 + $index * 7) . ' days')->format('Y-m-d')
                    : null,
                'delivered_by_user_id' => $delivered ? $deliveredBy?->id : null,
            ]);
            $this->report['counts']['sponsorship_benefits']++;
        }
    }

    /**
     * Die Leistungen des Sponsors aus dem Paket, wie beim Anlegen einer
     * Vereinbarung. Abgeschlossene haben alles erhalten, zugesagte das erste
     * davon - so bleibt auf dem Dashboard etwas offen.
     *
     * @param array<string, mixed> $item
     */
    private function seedSponsorshipDeliverables(
        Sponsorship $sponsorship,
        SponsorPackage $package,
        string $status,
        array $activeUsers,
        array $item
    ): void {
        if ($sponsorship->deliverables()->exists()) {
            return;
        }

        $descriptions = $package->deliverables()->pluck('description')->all();
        $receivedCount = match ($status) {
            'closed' => count($descriptions),
            'accepted' => min(1, count($descriptions)),
            default => 0,
        };
        $receivedBy = $activeUsers[(int) $item['assigned_user_offset'] % max(1, count($activeUsers))] ?? null;

        foreach ($descriptions as $index => $description) {
            $received = $index < $receivedCount;
            SponsorshipDeliverable::create([
                'sponsorship_id' => $sponsorship->id,
                'description' => $description,
                'sort_order' => $index,
                'received_at' => $received
                    ? (new DateTimeImmutable())->modify('-' . (10 + $index * 5) . ' days')->format('Y-m-d')
                    : null,
                'received_by_user_id' => $received ? $receivedBy?->id : null,
            ]);
            $this->report['counts']['sponsorship_deliverables']++;
        }
    }

    private function seedSponsoringContacts(array $sponsors, array $sponsorships, array $activeUsers): void
    {
        $definitions = [
            [
                'sponsor' => 'Musikhaus Weber',
                'sponsorship_key' => 'Musikhaus Weber-0',
                'user_offset' => 0,
                'contact_date' => '-21 days',
                'type' => SponsoringContact::TYPE_MEETING,
                'summary' => 'Quartalsgespräch zur Sichtbarkeit beim Sommerkonzert.',
                'follow_up_date' => '+3 days',
                'follow_up_done' => 0,
            ],
            [
                // Urheber und zuständige Person fallen im Seed ohnehin
                // auseinander; dieser Eintrag stellt den Fall beim ersten
                // Sponsor der Liste hin, wo man ihn in Dev auch sucht: die
                // Wiedervorlage steht auf der Übersicht der zuständigen
                // Person, sie darf sie abhaken, und die Zusammenfassung
                // bleibt trotzdem fremd.
                'sponsor' => 'Musikhaus Weber',
                'sponsorship_key' => 'Musikhaus Weber-0',
                'user_offset' => 1,
                'contact_date' => '-5 days',
                'type' => SponsoringContact::TYPE_CALL,
                'summary' => 'Rückruf zur Logoplatzierung, Entscheidung liegt bei der zuständigen Person.',
                'follow_up_date' => '+5 days',
                'follow_up_done' => 0,
            ],
            [
                'sponsor' => 'Kulturstiftung am Fluss',
                'sponsorship_key' => 'Kulturstiftung am Fluss-0',
                'user_offset' => 1,
                'contact_date' => '-10 days',
                'type' => SponsoringContact::TYPE_EMAIL,
                'summary' => 'Finale Unterlagen für Förderentscheidung übermittelt.',
                'follow_up_date' => '-1 day',
                'follow_up_done' => 0,
            ],
            [
                'sponsor' => 'Druckerei Klangfarbe',
                'sponsorship_key' => 'Druckerei Klangfarbe-0',
                'user_offset' => 2,
                'contact_date' => '-14 days',
                'type' => SponsoringContact::TYPE_CALL,
                'summary' => 'Telefonat zu Druckkontingent und Lieferterminen geführt.',
                'follow_up_date' => '+5 days',
                'follow_up_done' => 0,
            ],
            [
                'sponsor' => 'ProAudio Salzburg',
                'sponsorship_key' => 'ProAudio Salzburg-0',
                'user_offset' => 3,
                'contact_date' => '-5 days',
                'type' => SponsoringContact::TYPE_EMAIL,
                'summary' => 'Angebotsanfrage für Technikpartnerschaft versendet.',
                'follow_up_date' => '+9 days',
                'follow_up_done' => 0,
            ],
            [
                'sponsor' => 'Bankhaus Fortschritt',
                'sponsorship_key' => 'Bankhaus Fortschritt-0',
                'user_offset' => 4,
                'contact_date' => '-35 days',
                'type' => SponsoringContact::TYPE_MEETING,
                'summary' => 'Budgetgespräch mit Hinweis auf spätere Erinnerung.',
                'follow_up_date' => '-7 days',
                'follow_up_done' => 0,
            ],
            [
                'sponsor' => 'Hotel Harmonie',
                'sponsorship_key' => 'Hotel Harmonie-0',
                'user_offset' => 5,
                'contact_date' => '-8 days',
                'type' => SponsoringContact::TYPE_CALL,
                'summary' => 'Zimmerkontingent für Herbstprojekt mündlich zugesagt.',
                'follow_up_date' => '+4 days',
                'follow_up_done' => 1,
            ],
            [
                'sponsor' => 'Barbara Singer',
                'sponsorship_key' => 'Barbara Singer-0',
                'user_offset' => 6,
                'contact_date' => '-18 days',
                'type' => SponsoringContact::TYPE_LETTER,
                'summary' => 'Persönliches Dankschreiben mit Konzertfotos versendet.',
                'follow_up_date' => null,
                'follow_up_done' => 0,
            ],
            [
                'sponsor' => 'Martin Reiter',
                'sponsorship_key' => 'Martin Reiter-0',
                'user_offset' => 7,
                'contact_date' => '-3 days',
                'type' => SponsoringContact::TYPE_OTHER,
                'summary' => 'Kurzes Gespräch nach Probe, Interesse an Privatförderung bekräftigt.',
                'follow_up_date' => '+11 days',
                'follow_up_done' => 0,
            ],
            [
                'sponsor' => 'Bäckerei Morgenstern',
                'sponsorship_key' => 'Bäckerei Morgenstern-0',
                'user_offset' => 8,
                'contact_date' => '-60 days',
                'type' => SponsoringContact::TYPE_EMAIL,
                'summary' => 'Archivnotiz zum Ende der früheren Kooperation ergänzt.',
                'follow_up_date' => null,
                'follow_up_done' => 1,
            ],
            [
                'sponsor' => 'Eventagentur Taktvoll',
                'sponsorship_key' => 'Eventagentur Taktvoll-0',
                'user_offset' => 9,
                'contact_date' => '-6 days',
                'type' => SponsoringContact::TYPE_MEETING,
                'summary' => 'Abstimmung zum Bühnenbranding für das Herbstprojekt.',
                'follow_up_date' => '+2 days',
                'follow_up_done' => 0,
            ],
            [
                'sponsor' => 'Eventagentur Taktvoll',
                'sponsorship_key' => 'Eventagentur Taktvoll-1',
                'user_offset' => 10,
                'contact_date' => '-2 days',
                'type' => SponsoringContact::TYPE_EMAIL,
                'summary' => 'Zusätzliche Kooperationsidee für Sommergala angefragt.',
                'follow_up_date' => '+12 days',
                'follow_up_done' => 0,
            ],
            [
                'sponsor' => 'Musikhaus Weber',
                'sponsorship_key' => null,
                'user_offset' => 11,
                'contact_date' => '-90 days',
                'type' => SponsoringContact::TYPE_LETTER,
                'summary' => 'Jahresrückblick postalisch an Geschäftsführung übermittelt.',
                'follow_up_date' => null,
                'follow_up_done' => 1,
            ],
        ];

        $activeUserCount = count($activeUsers);

        foreach ($definitions as $definition) {
            if (!isset($sponsors[$definition['sponsor']])) {
                continue;
            }

            $sponsor = $sponsors[$definition['sponsor']];
            $sponsorship = $definition['sponsorship_key'] !== null
                ? ($sponsorships[$definition['sponsorship_key']] ?? null)
                : null;
            $user = $activeUserCount > 0
                ? $activeUsers[$definition['user_offset'] % $activeUserCount]
                : null;

            $contactDate = (new DateTimeImmutable())->modify($definition['contact_date'])->format('Y-m-d');
            $followUpDate = $definition['follow_up_date'] !== null
                ? (new DateTimeImmutable())->modify($definition['follow_up_date'])->format('Y-m-d')
                : null;

            $contact = SponsoringContact::updateOrCreate(
                [
                    'sponsor_id' => $sponsor->id,
                    'contact_date' => $contactDate,
                    'type' => $definition['type'],
                    'summary' => $definition['summary'],
                ],
                [
                    'sponsorship_id' => $sponsorship?->id,
                    'user_id' => $user?->id,
                    'follow_up_date' => $followUpDate,
                    'follow_up_done' => $definition['follow_up_done'],
                ]
            );

            if ($contact->wasRecentlyCreated) {
                $this->report['counts']['sponsoring_contacts']++;
            }
        }
    }

    private function seedSponsorAttachments(array $sponsors, array $sponsorships): void
    {
        $this->seedSponsorLogoAttachments($sponsors);

        // Die Verträge tragen jetzt echte Dateiinhalte statt Text mit
        // PDF-Etikett - sonst bliebe der Rahmen im Vorschau-Modal leer. Das
        // Angebot ist bewusst ein Word-Dokument: an ihm sieht man in Dev, dass
        // ein nicht darstellbarer Anhang keinen Vorschau-Knopf bekommt.
        $definitions = [
            [
                'sponsorship_key' => 'Musikhaus Weber-0',
                'base_name' => 'vertrag-musikhaus-weber',
                'fixture' => DevSeedAttachmentFixtures::pdf('Sponsoringvertrag Musikhaus Weber'),
            ],
            [
                'sponsorship_key' => 'Kulturstiftung am Fluss-0',
                'base_name' => 'förderantrag-kulturstiftung',
                'fixture' => DevSeedAttachmentFixtures::pdf('Förderantrag Kulturstiftung am Fluss'),
            ],
            [
                'sponsorship_key' => 'Barbara Singer-0',
                'base_name' => 'dankesschreiben-barbara-singer',
                'fixture' => DevSeedAttachmentFixtures::text(
                    'Vielen Dank für Ihre Unterstützung des Chorprojekts.'
                ),
            ],
            [
                'sponsorship_key' => 'Eventagentur Taktvoll-0',
                'base_name' => 'branding-briefing-taktvoll',
                'fixture' => DevSeedAttachmentFixtures::pdf('Branding-Briefing Eventagentur Taktvoll'),
            ],
            [
                'sponsorship_key' => 'Eventagentur Taktvoll-1',
                'base_name' => 'angebot-sommergala',
                'fixture' => DevSeedAttachmentFixtures::wordDocument('Angebot Sommergala Sponsoring'),
            ],
        ];

        foreach ($definitions as $definition) {
            $sponsorship = $sponsorships[$definition['sponsorship_key']] ?? null;
            if (!$sponsorship instanceof Sponsorship) {
                continue;
            }

            $fixture = $definition['fixture'];
            $originalName = $definition['base_name'] . '.' . $fixture['extension'];
            $storedFilename = bin2hex(random_bytes(8)) . '_' . $originalName;

            $attachment = $this->seedAttachment(
                [
                    'entity_type' => Sponsorship::ENTITY_TYPE,
                    'entity_id' => $sponsorship->id,
                    'original_name' => $originalName,
                ],
                [
                    'filename' => $storedFilename,
                    'mime_type' => $fixture['mime_type'],
                    'file_size' => strlen($fixture['content']),
                ],
                $fixture['content']
            );

            if ($attachment->wasRecentlyCreated) {
                $this->report['counts']['sponsor_attachments']++;
            }
        }
    }

    /**
     * Anhänge am Sponsor selbst. Logos und Mediadaten gehören zu keiner
     * einzelnen Vereinbarung und tauchen zusammen mit den Verträgen in der
     * zentralen Anhang-Übersicht auf.
     */
    private function seedSponsorLogoAttachments(array $sponsors): void
    {
        // Logos sind jetzt echte Bilddateien - vorher trugen sie Text mit der
        // Endung .txt und hießen trotzdem "Logo". Die Mediadaten bleiben ein
        // PDF, das Sponsorenporträt ist bewusst ein Word-Dokument ohne Vorschau.
        $definitions = [
            [
                'sponsor' => 'Musikhaus Weber',
                'base_name' => 'logo-musikhaus-weber',
                'fixture' => DevSeedAttachmentFixtures::png('Logo Musikhaus Weber'),
                'entity_type' => Sponsor::LOGO_ENTITY_TYPE,
            ],
            // Zweite Variante desselben Logos, wie sie Grafikbüros mitschicken.
            [
                'sponsor' => 'Musikhaus Weber',
                'base_name' => 'logo-musikhaus-weber-druckvorlage',
                'fixture' => DevSeedAttachmentFixtures::pdf('Logo Musikhaus Weber - Druckvorlage'),
                'entity_type' => Sponsor::LOGO_ENTITY_TYPE,
            ],
            [
                'sponsor' => 'Bankhaus Fortschritt',
                'base_name' => 'logo-bankhaus-fortschritt',
                'fixture' => DevSeedAttachmentFixtures::png('Logo Bankhaus Fortschritt'),
                'entity_type' => Sponsor::LOGO_ENTITY_TYPE,
            ],
            [
                'sponsor' => 'Kulturstiftung am Fluss',
                'base_name' => 'mediadaten-kulturstiftung',
                'fixture' => DevSeedAttachmentFixtures::pdf('Mediadaten Kulturstiftung am Fluss'),
                'entity_type' => Sponsor::ENTITY_TYPE,
            ],
            [
                'sponsor' => 'Eventagentur Taktvoll',
                'base_name' => 'sponsorenportraet-taktvoll', // naming:ascii
                'fixture' => DevSeedAttachmentFixtures::wordDocument('Sponsorenporträt Eventagentur Taktvoll'),
                'entity_type' => Sponsor::ENTITY_TYPE,
            ],
        ];

        foreach ($definitions as $definition) {
            $sponsor = $sponsors[$definition['sponsor']] ?? null;
            if (!$sponsor instanceof Sponsor) {
                continue;
            }

            $fixture = $definition['fixture'];
            $originalName = $definition['base_name'] . '.' . $fixture['extension'];

            // Logo-Dateien hängen als eigener Typ am Sponsor, getrennt von
            // Mediadaten und Porträt; die übrigen Sponsoren mit Logo-Bedarf
            // bleiben ohne, damit "Logo fehlt" etwas zeigt.
            $attachment = $this->seedAttachment(
                [
                    'entity_type' => $definition['entity_type'],
                    'entity_id' => $sponsor->id,
                    'original_name' => $originalName,
                ],
                [
                    'filename' => bin2hex(random_bytes(8)) . '_' . $originalName,
                    'mime_type' => $fixture['mime_type'],
                    'file_size' => strlen($fixture['content']),
                ],
                $fixture['content']
            );

            if ($attachment->wasRecentlyCreated) {
                $this->report['counts']['sponsor_logo_attachments']++;
            }
        }
    }

    private function seedSongs(array $activeUsers): array
    {
        $definitions = [
            ['title' => 'Ave Verum', 'composer' => 'W. A. Mozart', 'arranger' => null, 'publisher' => 'Chor Verlag'],
            ['title' => 'Dona Nobis Pacem', 'composer' => 'Traditional', 'arranger' => 'M. Leitner', 'publisher' => null],
            ['title' => 'Cantate Domino', 'composer' => 'K. Jenkins', 'arranger' => null, 'publisher' => 'Musica Nova'],
            ['title' => 'Hallelujah', 'composer' => 'L. Cohen', 'arranger' => 'A. Huber', 'publisher' => 'Harmony Print'],
            ['title' => 'Gaudete', 'composer' => 'Traditional', 'arranger' => null, 'publisher' => null],
            ['title' => 'Abendlied', 'composer' => 'J. Rheinberger', 'arranger' => null, 'publisher' => 'Edition Klang'],
            [
                'title' => 'O Magnum Mysterium',
                'composer' => 'T. L. de Victoria',
                'arranger' => null,
                'publisher' => 'Chor Verlag'
            ],
            ['title' => 'Shenandoah', 'composer' => 'Traditional', 'arranger' => 'B. Eder', 'publisher' => null],
        ];

        // Dauer in Sekunden; Gaudete und Shenandoah bleiben bewusst ohne, damit
        // der Programmplaner "nicht angegeben" und die offene Summe zeigt.
        $durations = [
            'Ave Verum' => 180,
            'Dona Nobis Pacem' => 150,
            'Cantate Domino' => 225,
            'Hallelujah' => 270,
            'Abendlied' => 210,
            'O Magnum Mysterium' => 255,
        ];

        $songs = [];
        $activeUserCount = count($activeUsers);

        foreach ($definitions as $index => $definition) {
            $createdBy = $activeUserCount > 0 ? $activeUsers[$index % $activeUserCount] : null;

            $song = Song::firstOrCreate(
                ['title' => $definition['title']],
                [
                    'composer' => $definition['composer'],
                    'arranger' => $definition['arranger'],
                    'publisher' => $definition['publisher'],
                    'duration_seconds' => $durations[$definition['title']] ?? null,
                    'created_by_user_id' => $createdBy?->id,
                ]
            );

            if ($song->wasRecentlyCreated) {
                $this->report['counts']['songs']++;
            }

            $songs[] = $song;
        }

        return $songs;
    }

    private function seedCategories(): array
    {
        $definitions = [
            ['name' => 'Sakral', 'sort_order' => 1],
            ['name' => 'Klassik', 'sort_order' => 2],
            ['name' => 'Volksmusik', 'sort_order' => 3],
            ['name' => 'Pop / Rock', 'sort_order' => 4],
            ['name' => 'Weihnachten', 'sort_order' => 5],
            ['name' => 'Weltlich', 'sort_order' => 6],
        ];

        $categories = [];
        foreach ($definitions as $definition) {
            $category = Category::firstOrCreate(
                ['name' => $definition['name']],
                ['sort_order' => $definition['sort_order']]
            );
            if ($category->wasRecentlyCreated) {
                $this->report['counts']['repertoire_categories']++;
            }
            $categories[$category->name] = $category;
        }

        return $categories;
    }

    private function seedSongCategoryAssignments(array $songs, array $categories): void
    {
        $map = [
            'Ave Verum'          => ['Sakral', 'Klassik'],
            'Dona Nobis Pacem'   => ['Sakral'],
            'Cantate Domino'     => ['Sakral', 'Klassik'],
            'Hallelujah'         => ['Pop / Rock', 'Weltlich'],
            'Gaudete'            => ['Sakral', 'Weihnachten'],
            'Abendlied'          => ['Klassik', 'Weltlich'],
            'O Magnum Mysterium' => ['Sakral', 'Weihnachten', 'Klassik'],
            'Shenandoah'         => ['Volksmusik', 'Weltlich'],
        ];

        foreach ($songs as $song) {
            $catNames = $map[$song->title] ?? [];
            $catIds = array_values(array_filter(array_map(
                fn(string $n) => isset($categories[$n]) ? (int) $categories[$n]->id : null,
                $catNames
            )));
            if (count($catIds) > 0) {
                $result = $song->categories()->syncWithoutDetaching($catIds);
                $this->report['counts']['song_category_assignments'] += count($result['attached'] ?? []);
            }
        }
    }

    private function seedProjectSongAssignments(array $songs, array $projects): void
    {
        if (count($songs) === 0 || count($projects) === 0) {
            return;
        }

        $songCount = count($songs);

        foreach ($projects as $projectIndex => $project) {
            $assignCount = max(3, (int) round($songCount * (0.6 + ($projectIndex % 3) * 0.05)));
            $assignCount = min($assignCount, $songCount);
            // Am Ende der Liste geht es vorn weiter, sonst bekommt ein spätes Projekt nur den Rest.
            $offset = $projectIndex % $songCount;
            $rotated = array_merge(array_slice($songs, $offset), array_slice($songs, 0, $offset));
            $subset = array_slice($rotated, 0, $assignCount);

            foreach ($subset as $song) {
                if (!ProjectSongAssignment::where('project_id', $project->id)->where('song_id', $song->id)->exists()) {
                    ProjectSongAssignment::create([
                        'project_id' => $project->id,
                        'song_id' => $song->id,
                        'note' => null,
                    ]);
                    $this->report['counts']['project_song_assignments']++;
                }
            }
        }
    }

    /**
     * Legt einen Seed-Anhang an oder aktualisiert ihn, auf demselben Weg wie ein
     * Upload: Datei in den Speicher der Dateiablage, Zeile mit `local`.
     *
     * `$match` null legt immer neu an. Mit `$match` wird eine vorhandene Zeile
     * aktualisiert (`$updateExisting`, wie bisher updateOrCreate) oder stehen
     * gelassen (wie bisher firstOrCreate). Beim Aktualisieren bekommt sie eine
     * neue Datei, die alte wird entfernt.
     *
     * `$allowLegacy`: Gibt es noch keinen Anhang in der Datenbank, wird dieser
     * bewusst dort angelegt (BLOB, `database`) - so bleiben
     * `bin/move_attachments_to_disk.php` und das Lesen alter Dumps in ddev
     * ausprobierbar. Eine schon vorhandene Altbestand-Zeile bleibt in der
     * Datenbank.
     *
     * @param array<string, mixed>|null $match
     * @param array<string, mixed> $values
     */
    private function seedAttachment(
        ?array $match,
        array $values,
        string $content,
        bool $updateExisting = true,
        bool $allowLegacy = false
    ): Attachment {
        $existing = $match === null ? null : Attachment::query()->where($match)->first();
        if ($existing !== null && !$updateExisting) {
            return $existing;
        }

        $columns = array_merge($match ?? [], $values);
        $legacy = $allowLegacy && (
            ($existing !== null && $existing->storage_driver === Attachment::DRIVER_DATABASE)
            || ($existing === null && !Attachment::query()->where('storage_driver', Attachment::DRIVER_DATABASE)->exists())
        );

        if ($legacy) {
            $columns += [
                'storage_driver' => Attachment::DRIVER_DATABASE,
                'storage_path' => null,
                'sha256' => null,
                'file_content' => $content,
            ];
        } else {
            $source = (string) tempnam(sys_get_temp_dir(), 'seed-attachment-');
            file_put_contents($source, $content);
            try {
                $stored = (new AttachmentStore($this->fileStorage))->store($source);
            } finally {
                unlink($source);
            }
            $columns = array_merge($columns, [
                'storage_driver' => Attachment::DRIVER_LOCAL,
                'storage_path' => $stored['storage_path'],
                'sha256' => $stored['sha256'],
            ]);
        }

        if ($existing === null) {
            return Attachment::create($columns);
        }

        $oldDriver = (string) $existing->storage_driver;
        $oldPath = $existing->storage_path;
        $existing->forceFill($columns);
        if (!$legacy) {
            $existing->file_content = null;
        }
        $existing->save();
        if ($oldPath !== null && $oldPath !== $existing->storage_path) {
            (new AttachmentStore($this->fileStorage))->deleteFile($oldDriver, $oldPath);
        }

        return $existing;
    }

    private function seedSongAttachments(array $songs, int $targetCount): void
    {
        if (count($songs) === 0 || $targetCount <= 0) {
            return;
        }

        $created = 0;
        $attempt = 0;
        $maxAttempts = ($targetCount * 5) + count($songs);

        while ($created < $targetCount && $attempt < $maxAttempts) {
            $songIndex = $attempt % count($songs);
            $song = $songs[$songIndex];
            $slot = (int) floor($attempt / count($songs)) + 1;

            // Vier Typen reihum: PDF, Bild und Text sind im Vorschau-Modal
            // darstellbar, das Word-Dokument bewusst nicht. So ist in Dev
            // sofort beides zu sehen - mit Vorschau-Knopf und ohne.
            // Die Rotation läuft über Lied und Platz zusammen (forSong()):
            // Über die laufende Nummer allein bekam bei 8 Liedern jedes Lied
            // in jeder Runde denselben Typ, und keines im laufenden Projekt
            // hatte ein PDF für die Gruppe "Noten" auf dem Probenmaterial.
            //
            // Die vier Anhang-Stellen legen mit updateOrCreate an, nicht mit
            // firstOrCreate. Der Schlüssel ist der Dateiname, und der bleibt
            // gleich: eine bestehende Zeile aus einem früheren Lauf behielte
            // sonst für immer ihren alten Inhalt - also genau die Textdatei mit
            // PDF-Etikett, deretwegen die Vorschau in Dev leer blieb.
            $fixture = DevSeedAttachmentFixtures::forSong(
                $songIndex,
                $slot,
                'Notenblatt Song ' . $song->id . ' (Version ' . $slot . ')'
            );
            $originalName = sprintf('notenblatt-%d-%02d.%s', $song->id, $slot, $fixture['extension']);

            // Der erste Lied-Anhang bleibt bewusst Altbestand in der Datenbank
            // (allowLegacy) - siehe seedAttachment().
            $attachment = $this->seedAttachment(
                [
                    'entity_type' => Song::ENTITY_TYPE,
                    'entity_id' => $song->id,
                    'original_name' => $originalName,
                ],
                [
                    'filename' => sprintf('seed-song-%d-%02d.%s', $song->id, $slot, $fixture['extension']),
                    'mime_type' => $fixture['mime_type'],
                    'file_size' => strlen($fixture['content']),
                ],
                $fixture['content'],
                true,
                true
            );

            if ($attachment->wasRecentlyCreated) {
                $created++;
                $this->report['counts']['song_attachments']++;
            }

            $attempt++;
        }
    }

    /**
     * Übungsaufnahmen am Lied. Ohne sie bleibt der Abspieler auf der
     * Download-Seite in Dev unsichtbar - er erscheint nur zu einem Anhang mit
     * Audio-Typ, und die übrigen Seed-Anhänge sind PDF-Notenblätter.
     *
     * Der Inhalt ist eine echte, abspielbare MPEG-1-Layer-III-Datei (siehe
     * silentMp3()), kein Platzhaltertext: Der Abspieler und die
     * Bereichsanforderungen von streamAttachment() lassen sich sonst nicht
     * wirklich ausprobieren.
     */
    private function seedSongAudioAttachments(array $songs, int $targetCount): void
    {
        if (count($songs) === 0 || $targetCount <= 0) {
            return;
        }

        $content = $this->silentMp3(120);
        $created = 0;

        foreach ($songs as $song) {
            if ($created >= $targetCount) {
                break;
            }

            $originalName = sprintf('probeaufnahme-%d.mp3', $song->id);

            $attachment = $this->seedAttachment(
                [
                    'entity_type' => Song::ENTITY_TYPE,
                    'entity_id' => $song->id,
                    'original_name' => $originalName,
                ],
                [
                    'filename' => sprintf('seed-song-audio-%d.mp3', $song->id),
                    'mime_type' => 'audio/mpeg',
                    'file_size' => strlen($content),
                ],
                $content,
                false
            );

            if ($attachment->wasRecentlyCreated) {
                $created++;
                $this->report['counts']['song_audio_attachments']++;
            }
        }
    }

    /**
     * MIDI-Begleitung an den ersten Liedern - dieselben Lieder wie die
     * Probeaufnahmen, damit eine Seite beide Abspieler nebeneinander zeigt.
     * Der Inhalt ist eine echte, abspielbare Datei (DevSeedAttachmentFixtures::midi()).
     */
    private function seedSongMidiAttachments(array $songs, int $targetCount): void
    {
        if (count($songs) === 0 || $targetCount <= 0) {
            return;
        }

        $fixture = DevSeedAttachmentFixtures::midi();
        $created = 0;

        foreach ($songs as $song) {
            if ($created >= $targetCount) {
                break;
            }

            $attachment = $this->seedAttachment(
                [
                    'entity_type' => Song::ENTITY_TYPE,
                    'entity_id' => $song->id,
                    'original_name' => sprintf('begleitung-%d.mid', $song->id),
                ],
                [
                    'filename' => sprintf('seed-song-midi-%d.mid', $song->id),
                    'mime_type' => $fixture['mime_type'],
                    'file_size' => strlen($fixture['content']),
                ],
                $fixture['content'],
                false
            );

            if ($attachment->wasRecentlyCreated) {
                $created++;
                $this->report['counts']['song_midi_attachments']++;
            }
        }
    }

    /**
     * Baut eine stille MP3-Datei aus $frameCount gleichen MPEG-1-Layer-III-Rahmen.
     *
     * Kopf `FF FB 90 64`: MPEG-1, Layer III, ohne Fehlerschutz, 128 kbit/s,
     * 44,1 kHz, Stereo. Daraus ergibt sich die feste Rahmenlänge
     * 144 * 128000 / 44100 = 417 Byte; die restlichen 413 Byte bleiben null,
     * was als Stille abgespielt wird. Rund 26 ms je Rahmen.
     */
    private function silentMp3(int $frameCount): string
    {
        $frame = "\xFF\xFB\x90\x64" . str_repeat("\x00", 413);

        return str_repeat($frame, max(1, $frameCount));
    }

    private function seedSongLinkResources(array $songs, int $targetCount): void
    {
        if (count($songs) === 0 || $targetCount <= 0) {
            return;
        }

        $catalog = [
            [
                'title' => 'Übe-Track',
                'description' => 'Audio-Probe für zu Hause',
                'url' => 'https://example.test/audio',
            ],
            [
                'title' => 'MIDI-Referenz',
                'description' => 'MIDI-Link für Einsinghilfe',
                'url' => 'https://example.test/midi',
            ],
            [
                'title' => 'Aufführungsvideo',
                'description' => 'Video einer früheren Aufführung',
                'url' => 'https://example.test/video',
            ],
        ];

        $created = 0;
        $attempt = 0;
        $maxAttempts = ($targetCount * 5) + count($songs);

        while ($created < $targetCount && $attempt < $maxAttempts) {
            $song = $songs[$attempt % count($songs)];
            $entry = $catalog[$attempt % count($catalog)];
            $slot = (int) floor($attempt / count($songs)) + 1;

            $resource = SongResource::firstOrCreate(
                [
                    'song_id' => $song->id,
                    'resource_type' => SongResource::TYPE_LINK,
                    'title' => $entry['title'] . ' ' . $song->title . ' ' . $slot,
                ],
                [
                    'description' => $entry['description'],
                    'url' => $entry['url'] . '/' . $song->id . '/' . $slot,
                ]
            );

            if ($resource->wasRecentlyCreated) {
                $created++;
                $this->report['counts']['song_link_resources']++;
            }

            $attempt++;
        }
    }

    private function seedSheetArchives(array $songs): void
    {
        if (count($songs) === 0) {
            return;
        }

        $definitions = [
            'Ave Verum' => [
                'archive_number' => 'ARCH-AV-001',
                'location' => 'Notenschrank A / Fach 2',
                'line_items' => [
                    ['voice_category' => 'Sopran', 'count' => 8],
                    ['voice_category' => 'Alt', 'count' => 8],
                    ['voice_category' => 'Tenor', 'count' => 6],
                    ['voice_category' => 'Bass', 'count' => 6],
                ],
            ],
            'Cantate Domino' => [
                'archive_number' => 'ARCH-CD-014',
                'location' => 'Notenarchiv West / Box 1',
                'line_items' => [
                    ['voice_category' => 'Sopran', 'count' => 10],
                    ['voice_category' => 'Alt', 'count' => 10],
                    ['voice_category' => 'Tenor', 'count' => 7],
                    ['voice_category' => 'Bass', 'count' => 7],
                ],
            ],
            'Hallelujah' => [
                'archive_number' => 'ARCH-HL-021',
                'location' => 'Regal B / Mappe Pop',
                'line_items' => [
                    ['voice_category' => 'Sopran', 'count' => 12],
                    ['voice_category' => 'Alt', 'count' => 12],
                    ['voice_category' => 'Tenor', 'count' => 9],
                    ['voice_category' => 'Bass', 'count' => 9],
                ],
            ],
            'O Magnum Mysterium' => [
                'archive_number' => 'ARCH-OM-008',
                'location' => 'Kirchenmusik / Fach 4',
                'line_items' => [
                    ['voice_category' => 'Sopran', 'count' => 7],
                    ['voice_category' => 'Alt', 'count' => 7],
                    ['voice_category' => 'Tenor', 'count' => 5],
                    ['voice_category' => 'Bass', 'count' => 5],
                ],
            ],
            'Shenandoah' => [
                'archive_number' => 'ARCH-SH-019',
                'location' => 'Archiv Nord / Folk-Mappe',
                'line_items' => [
                    ['voice_category' => 'Sopran', 'count' => 9],
                    ['voice_category' => 'Alt', 'count' => 9],
                    ['voice_category' => 'Tenor', 'count' => 8],
                    ['voice_category' => 'Bass', 'count' => 8],
                ],
            ],
        ];

        foreach ($songs as $song) {
            $definition = $definitions[$song->title] ?? null;
            if ($definition === null) {
                continue;
            }

            $archive = SheetArchive::updateOrCreate(
                ['song_id' => $song->id],
                [
                    'archive_number' => $definition['archive_number'],
                    'location' => $definition['location'],
                ]
            );

            if ($archive->wasRecentlyCreated) {
                $this->report['counts']['sheet_archives']++;
            }

            $archive->lineItems()->delete();
            foreach ($definition['line_items'] as $sortOrder => $lineItem) {
                $createdLineItem = SheetArchiveLineItem::create([
                    'sheet_archive_id' => $archive->id,
                    'voice_category' => $lineItem['voice_category'],
                    'count' => (int) $lineItem['count'],
                    'sort_order' => $sortOrder,
                ]);

                if ($createdLineItem->exists) {
                    $this->report['counts']['sheet_archive_line_items']++;
                }
            }
        }
    }

    private function seedTasks(array $projects, array $activeUsers): array
    {
        if (count($projects) === 0 || count($activeUsers) === 0) {
            $this->report['warnings'][] = 'Missing projects or active users for task seed.';
            return [];
        }

        $taskTemplates = [
            ['name' => 'Saalreservierung', 'description' => '<p>Reservierung für die Hauptprobe bestätigen.</p>'],
            ['name' => 'Programmheft finalisieren', 'description' => '<p>Programmheft inklusive Sponsorlogos abstimmen.</p>'],
            ['name' => 'Notenmaterial verteilen', 'description' => '<p>Aktualisierte Stimmen als PDF bereitstellen.</p>'],
            ['name' => 'Generalprobe koordinieren', 'description' => '<p>Ablauf, Einsingzeit und Technikslot planen.</p>'],
            ['name' => 'Social-Media-Ankündigung', 'description' => '<p>Beitragsreihe für Konzertwoche vorbereiten.</p>'],
        ];
        $statuses = Task::STATUSES;
        $priorities = Task::PRIORITIES;

        $tasks = [];
        $userCount = count($activeUsers);
        $taskNumber = 0;

        foreach ($projects as $projectIndex => $project) {
            $baseDate = $project->start_date
                ? new DateTimeImmutable((string) $project->start_date)
                : (new DateTimeImmutable())->modify('-30 days');

            foreach ($taskTemplates as $templateIndex => $template) {
                $creator = $activeUsers[($projectIndex + $templateIndex) % $userCount];

                // Keine bis drei Zugewiesene, damit im Dev sowohl unbesetzte als
                // auch gemeinsam betreute Aufgaben vorkommen. Die Reihe beginnt
                // beim ersten aktiven Mitglied - ihm gehört der Abo-Link aus dem
                // Bericht, und ohne eigene Aufgaben bliebe der Aufgaben-Feed leer.
                $assigneeCount = ($taskNumber + 1) % 4;
                $assigneeIds = [];
                for ($offset = 0; $offset < $assigneeCount; $offset++) {
                    $assigneeIds[] = $activeUsers[($taskNumber + $offset) % $userCount]->id;
                }
                $assigneeIds = array_values(array_unique($assigneeIds));
                $taskNumber++;

                $startDate = $baseDate->modify('+' . ($templateIndex * 5) . ' days')->format('Y-m-d');
                $endDate = $baseDate->modify('+' . (($templateIndex * 5) + 14) . ' days')->format('Y-m-d');

                $task = Task::updateOrCreate(
                    [
                        'project_id' => $project->id,
                        'name' => $template['name'] . ' - ' . $project->name,
                    ],
                    [
                        'description' => $template['description'],
                        'start_date' => $startDate,
                        'end_date' => $endDate,
                        'status' => $statuses[($projectIndex + $templateIndex) % count($statuses)],
                        'priority' => $priorities[($projectIndex + $templateIndex) % count($priorities)],
                        'created_by' => $creator->id,
                        'created_at' => $baseDate->modify('+' . $templateIndex . ' days')->format('Y-m-d H:i:s'),
                        'updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                    ]
                );

                if ($task->wasRecentlyCreated) {
                    $this->report['counts']['tasks']++;
                }

                $syncResult = $task->assignees()->sync($assigneeIds);
                $this->report['counts']['task_assignees'] += count($syncResult['attached']);

                $tasks[] = $task;
            }
        }

        return $tasks;
    }

    private function seedTaskActivities(array $tasks, array $activeUsers): void
    {
        if (count($tasks) === 0 || count($activeUsers) === 0) {
            return;
        }

        $templates = [
            ['action' => 'created', 'description' => 'Aufgabe erstellt.'],
            ['action' => 'updated', 'description' => 'Status und Priorität aktualisiert.'],
        ];
        $userCount = count($activeUsers);

        foreach ($tasks as $taskIndex => $task) {
            foreach ($templates as $templateIndex => $template) {
                $activity = Activity::updateOrCreate(
                    [
                        'entity_type' => Task::ENTITY_TYPE,
                        'entity_id' => $task->id,
                        'action' => $template['action'],
                        'description' => $template['description'],
                    ],
                    [
                        'user_id' => $activeUsers[($taskIndex + $templateIndex) % $userCount]->id,
                        'created_at' => (new DateTimeImmutable())
                            ->modify('-' . (($taskIndex % 6) + $templateIndex + 1) . ' days')
                            ->format('Y-m-d H:i:s'),
                    ]
                );

                if ($activity->wasRecentlyCreated) {
                    $this->report['counts']['task_activities']++;
                }
            }
        }
    }

    private function seedTaskComments(array $tasks, array $activeUsers): void
    {
        if (count($tasks) === 0 || count($activeUsers) === 0) {
            return;
        }

        $commentTexts = [
            'Rückfrage zur finalen Besetzung offen.',
            'Noten in aktualisierter Version hochgeladen.',
            'Termin mit Technikteam wurde bestätigt.',
            'Bitte Feedback bis Ende der Woche geben.',
        ];
        $userCount = count($activeUsers);

        foreach ($tasks as $taskIndex => $task) {
            $commentCount = ($taskIndex % 3 === 0) ? 2 : 1;
            for ($i = 0; $i < $commentCount; $i++) {
                $text = $commentTexts[($taskIndex + $i) % count($commentTexts)];
                $timestamp = (new DateTimeImmutable())
                    ->modify('-' . (($taskIndex % 10) + $i + 1) . ' days')
                    ->format('Y-m-d H:i:s');

                $comment = Comment::updateOrCreate(
                    [
                        'entity_type' => Task::ENTITY_TYPE,
                        'entity_id' => $task->id,
                        'user_id' => $activeUsers[($taskIndex + $i + 2) % $userCount]->id,
                        'comment' => $text,
                    ],
                    [
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ]
                );

                if ($comment->wasRecentlyCreated) {
                    $this->report['counts']['task_comments']++;
                }
            }
        }
    }

    private function seedTaskAttachments(array $tasks, int $targetCount): void
    {
        if (count($tasks) === 0 || $targetCount <= 0) {
            return;
        }

        $created = 0;
        $attempt = 0;
        $maxAttempts = ($targetCount * 5) + count($tasks);

        while ($created < $targetCount && $attempt < $maxAttempts) {
            $task = $tasks[$attempt % count($tasks)];
            $slot = (int) floor($attempt / count($tasks)) + 1;

            // Rotation über $attempt, siehe seedSongAttachments(): über $slot
            // bekäme das Aufgabenmodul nie einen nicht darstellbaren Anhang.
            $fixture = DevSeedAttachmentFixtures::forSlot($attempt + 1, 'Anhang zu Aufgabe ' . $task->id);
            $originalName = sprintf('task-anhang-%d-%02d.%s', $task->id, $slot, $fixture['extension']);

            $attachment = $this->seedAttachment(
                [
                    'entity_type' => Task::ENTITY_TYPE,
                    'entity_id' => $task->id,
                    'original_name' => $originalName,
                ],
                [
                    'filename' => sprintf('seed-task-%d-%02d.%s', $task->id, $slot, $fixture['extension']),
                    'mime_type' => $fixture['mime_type'],
                    'file_size' => strlen($fixture['content']),
                ],
                $fixture['content']
            );

            if ($attachment->wasRecentlyCreated) {
                $created++;
                $this->report['counts']['task_attachments']++;
            }

            $attempt++;
        }
    }

    private function pickLocation(): string
    {
        $locations = [
            'Pfarrsaal Zentrum',
            'Aula Musikschule',
            'Kulturhaus Saal 1',
            'Stadthalle Probebühne',
            'Pfarrkirche St. Martin',
        ];

        return $locations[array_rand($locations)];
    }

    private function buildVoiceQueue(int $activeTarget): array
    {
        $queue = [];
        $totalTarget = array_sum(self::TARGET_VOICE_DISTRIBUTION);
        $fractions = [];
        $allocated = 0;

        foreach (self::TARGET_VOICE_DISTRIBUTION as $voice => $weight) {
            $scaled = ($activeTarget * $weight) / $totalTarget;
            $count = (int) floor($scaled);
            $fractions[$voice] = $scaled - $count;
            $allocated += $count;
            $queue = array_merge($queue, array_fill(0, $count, $voice));
        }

        $remaining = $activeTarget - $allocated;
        if ($remaining > 0) {
            arsort($fractions);
            $voicesByRemainder = array_keys($fractions);
            for ($i = 0; $i < $remaining; $i++) {
                $queue[] = $voicesByRemainder[$i % count($voicesByRemainder)];
            }
        }

        return $this->shuffled($queue);
    }

    private function buildMemberNameForVoice(int $index, ?string $voiceGroup, array &$usedFullNames): array
    {
        $femaleFirstNames = [
            'Anna',
            'Lena',
            'Mia',
            'Sofia',
            'Clara',
            'Nora',
            'Leonie',
            'Emma',
            'Paula',
            'Ida',
            'Johanna',
            'Franziska',
            'Nina',
            'Selina',
            'Tanja',
            'Bianca',
            'Marlene',
            'Verena',
            'Patricia',
            'Aurelia',
            'Helena',
            'Carina',
            'Elisa',
            'Nadine',
            'Barbara',
            'Sandra',
            'Melanie',
            'Christine',
        ];

        $maleFirstNames = [
            'Jonas',
            'Lukas',
            'Noah',
            'David',
            'Felix',
            'Simon',
            'Paul',
            'Milan',
            'Jakob',
            'Ben',
            'Leon',
            'Marvin',
            'Samuel',
            'Victor',
            'Valentin',
            'Richard',
            'Gregor',
            'Konrad',
            'Benedikt',
            'Lorenz',
            'Tobias',
            'Moritz',
            'Nils',
            'Florian',
            'Sebastian',
            'Fabian',
            'Jan',
            'Adrian',
            'Maxim',
            'Philipp',
            'Andreas',
            'Christian',
            'Rene',
            'Daniel',
            'Martin',
            'Robert',
            'Thomas',
            'Stefan',
            'Harald',
            'Michael',
            'Dominik',
            'Kevin',
            'Marcel',
            'Raphael',
            'Georg',
            'Oliver',
            'Matthias',
            'Alexander',
            'Manuel',
            'Patrick',
        ];

        $lastNames = [
            'Sopranelli',
            'Altmann',
            'Tenorini',
            'Bassberger',
            'Notenstein',
            'Klanghofer',
            'Taktler',
            'Dirigentl',
            'Stimmig',
            'Chorwitz',
            'Melodner',
            'Harmonikus',
            'Fortissimo',
            'Pianissimo',
            'Crescendo',
            'Decrescendo',
            'Vibratoff',
            'Legato',
            'Staccato',
            'Partiturer',
            'Einklang',
            'Mehrstimm',
            'Kanoner',
            'Rhythmer',
            'Notenschlag',
            'Taktstock',
            'Stimmenreich',
            'Chorowski',
            'Akkordl',
            'Fermater',
            'Finale',
            'Zwischenton',
            'Langklang',
            'Kurznote',
            'Vogel',
            'Singer',
            'Saitenklang',
            'Notenstein',
            'Taktmann',
            'Klangwald',
            'Morgenstern',
            'Tonreich',
            'Notenwald',
            'Schallberger',
            'Refrain',
            'Klanghofer',
            'Stimmgold',
            'Harmonisch',
            'Zwischenton',
            'Finale',
        ];

        if ($voiceGroup === 'Sopran' || $voiceGroup === 'Alt') {
            $firstNames = $femaleFirstNames;
        } elseif ($voiceGroup === 'Tenor' || $voiceGroup === 'Bass') {
            $firstNames = $maleFirstNames;
        } else {
            $firstNames = array_merge($femaleFirstNames, $maleFirstNames);
        }

        $firstBase = ($index * 7 + 11) % count($firstNames);
        $lastBase = ($index * 13 + 5) % count($lastNames);

        for ($attempt = 0; $attempt < count($lastNames) * 2; $attempt++) {
            $firstName = $firstNames[($firstBase + $attempt) % count($firstNames)];
            $lastName = $lastNames[($lastBase + ($attempt * 3)) % count($lastNames)];

            if ($index % 17 === 0) {
                $lastName .= '-Lenz';
            }

            if ($index % 23 === 0) {
                $lastName = 'von ' . $lastName;
            }

            $full = strtolower($firstName . '|' . $lastName);
            if (!isset($usedFullNames[$full])) {
                $usedFullNames[$full] = true;
                return [
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                ];
            }
        }

        $firstName = $firstNames[$firstBase];
        $lastName = $lastNames[$lastBase] . '-' . sprintf('%02d', $index);
        $usedFullNames[strtolower($firstName . '|' . $lastName)] = true;

        return [
            'first_name' => $firstName,
            'last_name' => $lastName,
        ];
    }

    private function buildProjectName(int $year, string $semester): string
    {
        $springTitles = [
            'Luft und Liebe',
            'Kaffeekantate Reloaded',
            'Über den Wolkenchor',
            'Frische Noten auf Rezept',
            'Singen bis der Frühling klatscht',
            'Tonleiter mit Aussicht',
        ];

        $autumnTitles = [
            'Kerzen, Keks und Koloratur',
            'Nebelklang und Nachtigall',
            'Herbstwind in 4 Stimmen',
            'Leise rieselt der Groove',
            'Lametta und Legato',
            'Finale mit Punsch',
        ];

        $pool = $semester === 'FS' ? $springTitles : $autumnTitles;
        $title = $pool[$year % count($pool)];

        return sprintf('%s %d - %s', $semester, $year, $title);
    }

    private function buildProjectDescription(string $semester): string
    {
        if ($semester === 'FS') {
            return 'Semesterprojekt mit Konzertschwerpunkt, Registerarbeit und einer großen Portion Frühlingsenergie.';
        }

        return 'Herbstprojekt mit Bühnenpräsenz, Adventsprogramm und charmantem Finale im Dezember.';
    }

    private function shuffled(array $items): array
    {
        $copy = $items;
        shuffle($copy);
        return $copy;
    }

    private function randomDate(DateTimeImmutable $start, DateTimeImmutable $end): DateTimeImmutable
    {
        $startTs = $start->getTimestamp();
        $endTs = $end->getTimestamp();
        $randomTs = mt_rand($startTs, $endTs);
        return (new DateTimeImmutable())->setTimestamp($randomTs);
    }

    /**
     * Zielgruppen-Zeilen und Termine einer Vorlage. Projekt und Rolle werden je
     * eine eigene Zeile (wie früher je eine Quelle), Termine bleiben Termine.
     *
     * @param array<int, string> $sourceTypes 'project', 'role', 'event'
     * @param array<int, Project> $projects
     */
    private function seedNewsletterTemplateAudience(
        NewsletterTemplate $template,
        array $sourceTypes,
        array $projects
    ): void {
        $project = $projects[0] ?? null;
        $event = Event::query()->orderBy('starts_at', 'desc')->first();
        $role = Role::query()->orderBy('name')->first();

        $sets = [];
        $eventIds = [];
        foreach ($sourceTypes as $sourceType) {
            if ($sourceType === 'project' && $project !== null) {
                $sets[] = ['project' => [(int) $project->id]];
            } elseif ($sourceType === 'role' && $role !== null) {
                $sets[] = ['role' => [(int) $role->id]];
            } elseif ($sourceType === 'event' && $event !== null) {
                $eventIds[] = (int) $event->id;
            }
        }

        (new NewsletterTemplatePersistence())->updateTemplate($template, [], ['sets' => $sets, 'event_ids' => $eventIds]);
        $this->report['counts']['audience_filters_newsletter_templates'] += count($sets);
        $this->report['counts']['newsletter_template_recipient_sources'] += count($eventIds);
    }

    /**
     * Entwurf an eine ganze Stimmgruppe - eine Zielgruppe, die es vor den
     * Zielgruppen-Filtern beim Newsletter nicht gab.
     *
     * @param array<int, User> $activeUsers
     */
    private function seedVoiceGroupNewsletter(array $activeUsers): void
    {
        $alto = VoiceGroup::query()->where('name', 'like', 'Alt%')->orderBy('id')->first();
        $author = $activeUsers[0] ?? null;
        if ($alto === null || $author === null) {
            return;
        }

        $draft = Newsletter::create([
            'project_id' => null,
            'title' => 'Info an die Altstimmen',
            'content_html' => '<p>Liebe Altstimmen, bitte bringt zur nächsten Probe eure Noten mit.</p>',
            'status' => Newsletter::STATUS_DRAFT,
            'created_by' => (int) $author->id,
        ]);
        $this->report['counts']['newsletters']++;

        (new NewsletterRecipientService())->setAudience($draft, [['voice_group' => [(int) $alto->id]]], []);
        $this->report['counts']['audience_filters_newsletters']++;
    }

    /**
     * Zwei Dateien an einem Newsletter, eine je Zustellweg.
     *
     * Nur so zeigt der Dev-Stand beide Seiten: Der Probenplan hängt an der Mail,
     * das Konzertprogramm steht als Link darin. Die Angabe in `file_size` ist
     * dabei bewusst größer als der abgelegte Inhalt - der Link-Fall soll
     * sichtbar sein, ohne vier Megabyte Platzhalter in die Datenbank zu
     * schreiben.
     */
    private function seedNewsletterAttachments(Newsletter $newsletter): void
    {
        $files = [
            ['Probenplan.pdf', NewsletterAttachmentService::MODE_ATTACH, 40 * 1024],
            ['Konzertprogramm.pdf', NewsletterAttachmentService::MODE_LINK, 4 * 1024 * 1024],
        ];

        foreach ($files as [$name, $mode, $size]) {
            $fixture = DevSeedAttachmentFixtures::pdf('Anhang zum Newsletter: ' . $name);

            // Auf die angegebene Größe aufgefüllt: Auf der Platte muss
            // file_size zur Datei passen (Backup-Manifest, Content-Length), und
            // die Größe entscheidet hier über Anhängen oder Verlinken.
            $content = str_pad($fixture['content'], $size, ' ');
            $this->seedAttachment(null, [
                'entity_type' => NewsletterAttachmentService::ENTITY_TYPE,
                'entity_id' => (int) $newsletter->id,
                'filename' => EntityAttachmentService::storedName($name),
                'original_name' => $name,
                'mime_type' => $fixture['mime_type'],
                'file_size' => strlen($content),
                'delivery_mode' => $mode,
            ], $content);

            $this->report['counts']['newsletter_attachments']++;
        }
    }

    private function seedNewsletters(array $projects, array $activeUsers): void
    {
        $templateDefinitions = [
            [
                'name' => 'Event-Ankündigung',
                'category' => 'event',
                'default_title' => 'Einladung zu unserem nächsten Konzert',
                'source_types' => ['event'],
                'content_html' => '<h2>Kommender Auftritt</h2>' .
                    '<p>Liebe Sängerinnen und Sänger,</p>' .
                    '<p>wir heißen euch herzlich zu unserem kommenden Konzert willkommen!</p>' .
                    '<p><strong>Datum: [EVENT_STARTS_AT]</strong><br>' .
                    '<strong>Uhrzeit: [EVENT_TIME]</strong><br>' .
                    '<strong>Ort: [EVENT_LOCATION]</strong></p>' .
                    '<p>Wir freuen uns auf euer Erscheinen!</p>',
            ],
            [
                'name' => 'Newsletter Standard',
                'category' => 'general',
                'default_title' => 'Neuigkeiten aus dem Chor',
                'source_types' => ['project'],
                'content_html' => '<h2>Newsletter</h2>' .
                    '<p>{{anrede}},</p>' .
                    '<p>hier sind die wichtigsten Neuigkeiten zu {{projekt}}:</p>' .
                    '<ul><li>Informationen</li><li>Ankündigungen</li><li>Sonstiges</li></ul>' .
                    '<p>Deine Stimmgruppe: {{stimmgruppe}}</p>' .
                    '<p>{{archiv_link}}</p>',
            ],
            [
                'name' => 'Nachbericht',
                'category' => 'report',
                'default_title' => 'Rückblick auf unser Konzert',
                'source_types' => [
                    'project',
                    'role',
                ],
                'content_html' => '<h2>Ein großartiger Erfolg!</h2>' .
                    '<p>Unser Konzert war ein voller Erfolg. Vielen Dank an alle Beteiligten!</p>' .
                    '<p>Weitere Bilder finden Sie auf unserer Website.</p>',
            ],
        ];

        $adminUser = $activeUsers[0] ?? null;

        foreach ($templateDefinitions as $templateDef) {
            $template = NewsletterTemplate::updateOrCreate(
                ['name' => $templateDef['name'], 'project_id' => null],
                [
                    'description' => 'Vordefinierte Vorlage',
                    'default_title' => $templateDef['default_title'],
                    'content_html' => $templateDef['content_html'],
                    'project_id' => null,
                    'category' => $templateDef['category'],
                    'created_by' => $adminUser->id ?? 1,
                ]
            );

            if ($template->wasRecentlyCreated) {
                $this->report['counts']['newsletter_templates']++;
            }

            $this->seedNewsletterTemplateAudience($template, $templateDef['source_types'], $projects);
        }

        $this->seedVoiceGroupNewsletter($activeUsers);

        // Create sent newsletters for each project
        foreach ($projects as $project) {
            if (count($project->users) === 0) {
                continue;
            }

            // 2-3 gesendete Newsletter pro Projekt
            $sentCount = mt_rand(2, 3);
            for ($i = 0; $i < $sentCount; $i++) {
                $createdUser = $activeUsers[$i % count($activeUsers)] ?? $activeUsers[0];
                $sentDate = (new DateTimeImmutable())->modify('-' . ($sentCount - $i) * 7 . ' days');

                // Der erste versendete Newsletter je Projekt trägt einen Platzhalter im
                // Betreff: Nur so zeigt sich im Dev-Stand, dass Archiv-Liste und Vorschau
                // denselben aufgelösten Betreff anzeigen wie die zugestellte Mail.
                $sentTitle = $i === 0
                    ? 'Probenplan für {{vorname}}: ' . $project->name
                    : 'Newsletter ' . $project->name . ' #' . ($i + 1);

                $newsletter = Newsletter::create([
                    'project_id' => $project->id,
                    'title' => $sentTitle,
                    'content_html' => '<h2>Newsletter {{projekt}}</h2>' .
                        '<p>{{anrede}},</p>' .
                        '<p>aktuelle Informationen zum Projekt, versendet am {{datum}}.</p>' .
                        '<p>Deine Stimmgruppe: {{stimmgruppe}}</p>' .
                        '<p>{{archiv_link}}</p>',
                    'status' => Newsletter::STATUS_SENT,
                    'created_by' => $createdUser->id,
                    'locked_by' => null,
                    'locked_at' => null,
                    'sent_at' => $sentDate->format('Y-m-d H:i:s'),
                ]);

                $this->report['counts']['newsletters']++;

                // Nur am ersten versendeten Newsletter je Projekt: So steht im
                // Dev-Stand ein Archiv-Eintrag, dessen Mail beide Zustellwege
                // zeigt - und an dem sich die Sperre nach dem Versand ablesen
                // lässt.
                if ($i === 0) {
                    $this->seedNewsletterAttachments($newsletter);
                }

                (new AudienceFilterService())
                    ->create(['project' => [(int) $project->id]], 'newsletter_id', (int) $newsletter->id);
                $this->report['counts']['audience_filters_newsletters']++;

                // Add recipients from project members
                $recipients = $project->users()->pluck('user_id')->toArray();
                $newsletter->recipient_count = count($recipients);
                $newsletter->save();

                foreach ($recipients as $userId) {
                    NewsletterRecipient::create([
                        'newsletter_id' => $newsletter->id,
                        'user_id' => $userId,
                        'status' => NewsletterRecipient::STATUS_SENT,
                    ]);
                    $this->report['counts']['newsletter_recipients']++;

                    // Add to archive
                    $user = User::find((int) $userId);
                    if ($user) {
                        NewsletterArchive::create([
                            'newsletter_id' => $newsletter->id,
                            'user_id' => $userId,
                            'email' => $user->email,
                            'sent_at' => $sentDate->format('Y-m-d H:i:s'),
                        ]);
                        $this->report['counts']['newsletter_archive']++;
                    }
                }
            }

            // 1 Draft pro Projekt
            $draftUser = $activeUsers[(0 + 1) % count($activeUsers)];
            $draft = Newsletter::create([
                'project_id' => $project->id,
                'title' => 'Entwurf für {{vorname}}: Probenplan',
                'content_html' => '<h2>Editierbar</h2>' .
                    '<p>{{anrede}}, dieser Entwurf zeigt Platzhalter im Betreff und im Text.</p>' .
                    '<p>Angelegt von {{absender}} in {{app_name}}.</p>',
                'status' => Newsletter::STATUS_DRAFT,
                'created_by' => $draftUser->id,
                'locked_by' => null,
                'locked_at' => null,
            ]);

            $this->report['counts']['newsletters']++;

            $this->seedNewsletterAttachments($draft);

            (new AudienceFilterService())->create(['project' => [(int) $project->id]], 'newsletter_id', (int) $draft->id);
            $this->report['counts']['audience_filters_newsletters']++;

            $recipients = $project->users()->pluck('user_id')->toArray();
            $draft->recipient_count = count($recipients);
            $draft->save();

            foreach ($recipients as $userId) {
                NewsletterRecipient::create([
                    'newsletter_id' => $draft->id,
                    'user_id' => $userId,
                    'status' => NewsletterRecipient::STATUS_PENDING,
                ]);
                $this->report['counts']['newsletter_recipients']++;
            }
        }

        // Projektlose Newsletter: seit der Entkopplung braucht ein Rundschreiben
        // kein Projekt mehr, sondern nur Empfänger.
        $announcementAuthor = $activeUsers[0] ?? null;
        if ($announcementAuthor === null) {
            return;
        }

        // Die Rolle muss nachweislich aktive Mitglieder haben, sonst bekommt der
        // Rollen-Newsletter stillschweigend 0 Empfänger und kein Archiv.
        $boardRole = Role::query()
            ->whereHas('users', function ($query) {
                $query->where('is_active', 1);
            })
            ->orderBy('id')
            ->first();
        $singleRecipients = array_slice($activeUsers, 0, 3);

        $generalDraft = Newsletter::create([
            'project_id' => null,
            'title' => 'Entwurf: Vereinsweite Ankündigung',
            'content_html' => '<h2>Vereinsweite Ankündigung</h2>'
                . '<p>{{anrede}},</p>'
                . '<p>dieses Rundschreiben geht an einzelne Mitglieder, nicht an ein Projekt.</p>'
                . '<p>Deine Stimmgruppe: {{stimmgruppe}}</p>'
                . '<p>Weitere Informationen folgen in Kürze.</p>',
            'status' => Newsletter::STATUS_DRAFT,
            'created_by' => $announcementAuthor->id,
            'locked_by' => null,
            'locked_at' => null,
        ]);
        $this->report['counts']['newsletters']++;

        foreach ($singleRecipients as $recipient) {
            (new AudienceFilterService())->create(['user' => [(int) $recipient->id]], 'newsletter_id', (int) $generalDraft->id);
            $this->report['counts']['audience_filters_newsletters']++;

            NewsletterRecipient::create([
                'newsletter_id' => $generalDraft->id,
                'user_id' => $recipient->id,
                'status' => NewsletterRecipient::STATUS_PENDING,
            ]);
            $this->report['counts']['newsletter_recipients']++;
        }

        // Fallback-Pfade der Platzhalter live prüfbar machen: ohne Vornamen wird
        // {{anrede}} zu "Hallo" statt "Hallo Vorname"; ohne Stimmgruppe wird
        // {{stimmgruppe}} zu "ohne Stimmgruppe".
        $fallbackMember = User::updateOrCreate(
            ['email' => 'placeholder_fallback@example.test'],
            [
                'password' => PasswordHasher::hash('test1234'),
                'first_name' => '',
                'last_name' => 'Ohnevorname',
                'is_active' => 1,
            ]
        );

        if ($fallbackMember->wasRecentlyCreated) {
            $this->report['counts']['users']++;
        }

        (new AudienceFilterService())->create(['user' => [(int) $fallbackMember->id]], 'newsletter_id', (int) $generalDraft->id);
        $this->report['counts']['audience_filters_newsletters']++;

        NewsletterRecipient::create([
            'newsletter_id' => $generalDraft->id,
            'user_id' => $fallbackMember->id,
            'status' => NewsletterRecipient::STATUS_PENDING,
        ]);
        $this->report['counts']['newsletter_recipients']++;

        $generalDraft->recipient_count = count($singleRecipients) + 1;
        $generalDraft->save();

        if ($boardRole === null) {
            $this->report['warnings'][] = 'Keine Rolle mit aktiven Mitgliedern gefunden, '
                . 'Rollen-Newsletter wurde übersprungen.';
            return;
        }

        $sentAt = (new DateTimeImmutable())->modify('-3 days');
        $roleNewsletter = Newsletter::create([
            'project_id' => null,
            'title' => 'Rundschreiben an eine Rolle',
            'content_html' => '<h2>Information für Funktionsträger</h2>'
                . '<p>Dieses Rundschreiben ging an alle Mitglieder einer Rolle.</p>',
            'status' => Newsletter::STATUS_SENT,
            'created_by' => $announcementAuthor->id,
            'locked_by' => null,
            'locked_at' => null,
            'sent_at' => $sentAt->format('Y-m-d H:i:s'),
        ]);
        $this->report['counts']['newsletters']++;

        (new AudienceFilterService())->create(['role' => [(int) $boardRole->id]], 'newsletter_id', (int) $roleNewsletter->id);
        $this->report['counts']['audience_filters_newsletters']++;

        $roleUserIds = User::query()
            ->whereHas('roles', function ($query) use ($boardRole) {
                $query->where('role_id', $boardRole->id);
            })
            ->where('is_active', 1)
            ->pluck('id')
            ->all();

        foreach ($roleUserIds as $userId) {
            NewsletterRecipient::create([
                'newsletter_id' => $roleNewsletter->id,
                'user_id' => $userId,
                'status' => NewsletterRecipient::STATUS_SENT,
            ]);
            $this->report['counts']['newsletter_recipients']++;

            $recipientUser = User::find((int) $userId);
            if ($recipientUser) {
                NewsletterArchive::create([
                    'newsletter_id' => $roleNewsletter->id,
                    'user_id' => $userId,
                    'email' => $recipientUser->email,
                    'sent_at' => $sentAt->format('Y-m-d H:i:s'),
                ]);
                $this->report['counts']['newsletter_archive']++;
            }
        }

        $roleNewsletter->recipient_count = count($roleUserIds);
        $roleNewsletter->save();

        // Entwurf mit der Quelle "Zielgruppe eines Termins". Bewusst ein
        // bevorstehender Termin: Genau dieser Fall ging vor Lauf 22 nicht, weil
        // die Quelle über die Anwesenheitsliste auflöste und die bei einem
        // Termin in der Zukunft noch leer ist. Die Testdaten zeigen jetzt den
        // üblichen Anlass - die Vorab-Info zur nächsten Probe.
        $audienceEvent = Event::query()
            ->where('starts_at', '>', (new DateTimeImmutable())->format('Y-m-d H:i:s'))
            ->orderBy('starts_at')
            ->first()
            ?? Event::query()->orderByDesc('starts_at')->first();

        if ($audienceEvent === null) {
            $this->report['warnings'][] = 'Kein Termin gefunden, '
                . 'Newsletter-Entwurf mit Quelle "Zielgruppe eines Termins" wurde übersprungen.';
            return;
        }

        // Deckt sich mit NewsletterRecipientService::resolveFor(), damit
        // recipient_count der tatsächlich aufgelösten Personenzahl entspricht.
        $eventAudienceUserIds = (new EventAudienceService())->eligibleUsersQuery($audienceEvent)->pluck('id')->all();

        if ($eventAudienceUserIds === []) {
            $this->report['warnings'][] = 'Die Zielgruppe des gewählten Termins ist leer, '
                . 'Newsletter-Entwurf mit Quelle "Zielgruppe eines Termins" wurde übersprungen.';
            return;
        }

        $eventDraft = Newsletter::create([
            'project_id' => null,
            'title' => 'Entwurf: Infos zu ' . $audienceEvent->title,
            'content_html' => '<h2>Infos vorab</h2>'
                . '<p>Dieser Entwurf richtet sich an alle, für die "' . $audienceEvent->title . '" gilt.</p>',
            'status' => Newsletter::STATUS_DRAFT,
            'created_by' => $announcementAuthor->id,
            'locked_by' => null,
            'locked_at' => null,
        ]);
        $this->report['counts']['newsletters']++;

        NewsletterRecipientSource::create([
            'newsletter_id' => $eventDraft->id,
            'source_type' => NewsletterRecipientSource::TYPE_EVENT_ATTENDEES,
            'reference_id' => $audienceEvent->id,
        ]);
        $this->report['counts']['newsletter_recipient_sources']++;

        foreach ($eventAudienceUserIds as $userId) {
            NewsletterRecipient::create([
                'newsletter_id' => $eventDraft->id,
                'user_id' => $userId,
                'status' => NewsletterRecipient::STATUS_PENDING,
            ]);
            $this->report['counts']['newsletter_recipients']++;
        }

        $eventDraft->recipient_count = count($eventAudienceUserIds);
        $eventDraft->save();
    }
}
