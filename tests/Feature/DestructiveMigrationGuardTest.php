<?php

declare(strict_types=1);

namespace Tests\Feature;

use AddChannelToUserNotificationSettings;
use AddNewsletterRecipientSources;
use AllowLockEntriesInFinanceJournal;
use AllowMultipleTaskAssignees;
use CreateFinanceGroupAssignments;
use AllowNewslettersWithoutProject;
use CreateFinanceAccounts;
use CreateGrantTables;
use CreateFinanceGroupsAndLink;
use DropEventsProjectId;
use DropTypeFromEvents;
use AddStorageColumnsToAttachments;
use KeepNewslettersWhenTheirCreatorIsDeleted;
use KeepTasksWhenTheirCreatorIsDeleted;
use MoveFileSharesToAudienceFilters;
use MoveSponsorLogosToOwnAttachments;
use RequireFileSizeOnAttachments;
use RequireAttachmentContentMatchingItsDriver;
use RequireKnownAttachmentStorageDriver;
use RequireKnownAttendanceStatus;
use RequireKnownEventSeriesFrequency;
use RequireKnownSongResourceType;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;
use UseEnglishTaskStatusValues;

require_once dirname(__DIR__, 2) . '/db/migrations/20260513220000_add_newsletter_recipient_sources.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20261002090100_move_file_shares_to_audience_filters.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20260621120000_create_finance_groups_and_link.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20260815140000_create_finance_accounts.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20261218101000_create_grant_tables.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20260830120000_allow_multiple_task_assignees.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20261122120000_create_finance_group_assignments.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20261122130000_drop_group_columns_from_finances.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20260722130000_drop_events_project_id.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20260811190000_allow_newsletters_without_project.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20260826120000_allow_lock_entries_in_finance_journal.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20261005090100_add_channel_to_user_notification_settings.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20261022120000_require_known_attendance_status.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20261023124000_move_sponsor_logos_to_own_attachments.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20261022130000_use_english_task_status_values.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20261029120000_require_known_song_resource_type.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20261210030000_require_known_event_series_frequency.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20261101120000_require_file_size_on_attachments.php';
require_once dirname(__DIR__, 2) . '/db/migrations/20261112120000_drop_type_from_events.php';
require_once dirname(__DIR__, 2)
    . '/db/migrations/20261123140000_keep_tasks_when_their_creator_is_deleted.php';
require_once dirname(__DIR__, 2)
    . '/db/migrations/20261201120000_add_storage_columns_to_attachments.php';
require_once dirname(__DIR__, 2)
    . '/db/migrations/20261207120000_require_known_attachment_storage_driver.php';
require_once dirname(__DIR__, 2)
    . '/db/migrations/20261207121000_require_attachment_content_matching_its_driver.php';
require_once dirname(__DIR__, 2)
    . '/db/migrations/20261207122000_keep_newsletters_when_their_creator_is_deleted.php';

/**
 * Einige Migrationen führen einen Schritt aus, der Daten unwiederbringlich
 * beseitigt: manche werfen im `up()` eine Spalte weg, deren Inhalt vorher
 * woandershin umgeschrieben wurde, andere müssten im `down()` Zeilen loswerden,
 * die in den engeren Schlüssel oder die engere Spalte nicht mehr passen.
 *
 * Eine Zahl stand hier früher; sie veraltete mit jeder neuen Migration, ohne
 * dass es auffiel. Welche Abfragen bewacht sind, sagt jetzt allein die Liste
 * der `use`-Zeilen darüber.
 *
 * In beiden Fällen ist der Wert danach fort, und nachholen lässt sich das nicht,
 * weil Phinx den Lauf bereits in `phinxlog` verbucht hat. Die Zählung davor ist
 * deshalb der eigentliche Schutz, und sie ist nur so viel wert, wie sie wirklich
 * findet. Der Test lässt sie gegen Wegwerf-Tabellen laufen, in denen jeweils
 * genau eine Zeile betroffen ist und eine unbedenkliche danebensteht.
 */
final class DestructiveMigrationGuardTest extends TestCase
{
    private const EVENTS_TABLE = 'test_guard_events';
    private const AUDIENCE_TABLE = 'test_guard_event_audience_sources';
    private const BUDGET_TABLE = 'test_guard_budget_categories';
    private const NEWSLETTERS_TABLE = 'test_guard_newsletters';
    private const RECIPIENT_SOURCES_TABLE = 'test_guard_newsletter_recipient_sources';
    private const FILTERS_TABLE = 'test_guard_audience_filters';
    private const FOLDER_SHARES_TABLE = 'test_guard_file_folder_shares';
    private const FILE_SHARES_TABLE = 'test_guard_file_shares';
    private const REVISIONS_TABLE = 'test_guard_finance_revisions';
    private const SETTINGS_TABLE = 'test_guard_user_notification_settings';
    private const ASSIGNEES_TABLE = 'test_guard_task_assignees';
    private const GROUP_ASSIGNMENTS_TABLE = 'test_guard_finance_group_assignments';
    private const GROUPS_TABLE = 'test_guard_finance_groups';
    private const FINANCES_TABLE = 'test_guard_finances';
    private const ACCOUNTS_TABLE = 'test_guard_finance_accounts';
    private const ATTENDANCE_TABLE = 'test_guard_attendance';
    private const TASKS_TABLE = 'test_guard_tasks';
    private const SONG_RESOURCES_TABLE = 'test_guard_song_resources';
    private const EVENT_SERIES_TABLE = 'test_guard_event_series';
    private const TYPE_EVENTS_TABLE = 'test_guard_type_events';
    private const ATTACHMENTS_TABLE = 'test_guard_attachments';
    private const NEWSLETTER_TEMPLATES_TABLE = 'test_guard_newsletter_templates';

    private const SCRATCH_TABLES = [
        self::AUDIENCE_TABLE,
        self::EVENTS_TABLE,
        self::BUDGET_TABLE,
        self::RECIPIENT_SOURCES_TABLE,
        self::FOLDER_SHARES_TABLE,
        self::FILE_SHARES_TABLE,
        self::FILTERS_TABLE,
        self::NEWSLETTERS_TABLE,
        self::NEWSLETTER_TEMPLATES_TABLE,
        self::REVISIONS_TABLE,
        self::SETTINGS_TABLE,
        self::ASSIGNEES_TABLE,
        self::GROUP_ASSIGNMENTS_TABLE,
        self::GROUPS_TABLE,
        self::FINANCES_TABLE,
        self::ACCOUNTS_TABLE,
        self::ATTENDANCE_TABLE,
        self::TASKS_TABLE,
        self::SONG_RESOURCES_TABLE,
        self::EVENT_SERIES_TABLE,
        self::ATTACHMENTS_TABLE,
        self::TYPE_EVENTS_TABLE,
    ];

    /**
     * Die Wegwerf-Tabellen entstehen einmal je Klasse, nicht je Test: fünfzehn
     * CREATE und dreißig DROP vor jedem der Tests kosteten zusammen rund eine
     * Viertelsekunde - für Tests, die jeweils nur ein oder zwei der Tabellen
     * anfassen. Zwischen den Tests leert tearDown() nur, was belegt wurde.
     */
    public static function setUpBeforeClass(): void
    {
        Bootstrap::setupTestDatabase();
        self::dropScratchTables();

        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                project_id int(11) DEFAULT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::EVENTS_TABLE
        ));

        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                event_id int(11) NOT NULL,
                source_type varchar(32) NOT NULL,
                reference_id int(11) NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::AUDIENCE_TABLE
        ));

        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                group_name varchar(255) NOT NULL DEFAULT \'\',
                finance_group_id int(11) DEFAULT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::BUDGET_TABLE
        ));

        // Dieselbe Wegwerf-Tabelle trägt beide Newsletter-Prüfungen:
        // 20260811190000 zählt über project_id, 20261207122000 über created_by.
        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                project_id int(11) DEFAULT NULL,
                created_by int(11) DEFAULT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::NEWSLETTERS_TABLE
        ));

        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                created_by int(11) DEFAULT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::NEWSLETTER_TEMPLATES_TABLE
        ));

        Capsule::connection()->statement(sprintf(
            "CREATE TABLE %s (
                id int(11) unsigned NOT NULL AUTO_INCREMENT,
                newsletter_id int(11) NOT NULL,
                source_type enum('project_members','event_attendees','role','user') NOT NULL,
                reference_id int(11) NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
            self::RECIPIENT_SOURCES_TABLE
        ));

        // audience_filters trägt an dieser Stelle des Rückbaus keine
        // Besitzerspalte mehr - 20261004090000 hat sie weggenommen. Genau
        // deshalb zählt die Prüfung über die Freigaben, nicht über den Besitzer.
        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) unsigned NOT NULL AUTO_INCREMENT,
                created_at datetime NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::FILTERS_TABLE
        ));

        foreach ([self::FOLDER_SHARES_TABLE, self::FILE_SHARES_TABLE] as $shareTable) {
            Capsule::connection()->statement(sprintf(
                'CREATE TABLE %s (
                    id int(11) unsigned NOT NULL AUTO_INCREMENT,
                    audience_filter_id int(11) unsigned DEFAULT NULL,
                    PRIMARY KEY (id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
                $shareTable
            ));
        }

        Capsule::connection()->statement(sprintf(
            "CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                finance_id int(11) DEFAULT NULL,
                action enum('create','update','reverse','lock') NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
            self::REVISIONS_TABLE
        ));

        Capsule::connection()->statement(sprintf(
            "CREATE TABLE %s (
                user_id int(11) NOT NULL,
                notification_type varchar(64) NOT NULL,
                channel varchar(16) NOT NULL DEFAULT 'mail',
                PRIMARY KEY (user_id, notification_type, channel)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
            self::SETTINGS_TABLE
        ));

        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                task_id int(11) NOT NULL,
                user_id int(11) NOT NULL,
                PRIMARY KEY (task_id, user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::ASSIGNEES_TABLE
        ));

        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                name varchar(255) NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::GROUPS_TABLE
        ));

        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                group_name varchar(255) DEFAULT NULL,
                finance_group_id int(11) DEFAULT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::FINANCES_TABLE
        ));

        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                finance_id int(11) NOT NULL,
                finance_group_id int(11) NOT NULL,
                PRIMARY KEY (finance_id, finance_group_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::GROUP_ASSIGNMENTS_TABLE
        ));

        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                name varchar(100) NOT NULL,
                iban varchar(34) DEFAULT NULL,
                opening_balance decimal(10,2) NOT NULL DEFAULT 0.00,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::ACCOUNTS_TABLE
        ));

        // Bewusst varchar und nicht ENUM: Die Prüfung soll gerade den Wert
        // finden, den das ENUM nicht mehr zulassen würde.
        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                status varchar(50) NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::ATTENDANCE_TABLE
        ));

        // Gleiche Begründung wie oben: varchar, damit die Prüfung die Art
        // findet, die das ENUM nicht mehr zulassen würde.
        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                resource_type varchar(32) NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::SONG_RESOURCES_TABLE
        ));

        // Gleiche Begründung wie oben: varchar, damit die Prüfung den Takt
        // findet, den das ENUM nicht mehr zulassen würde.
        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                frequency varchar(20) NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::EVENT_SERIES_TABLE
        ));

        // Dieselbe Wegwerf-Tabelle trägt alle Anhang-Prüfungen: 20261101120000
        // zählt über file_size, 20261023124000 über entity_type/entity_id,
        // 20261201120000 und 20261207120000 über storage_driver, 20261207121000
        // über das Zusammenspiel von Treiber, storage_path und file_content.
        // `entity_type`/`entity_id` haben deshalb einen Vorgabewert, damit das
        // Insert der Größen-Prüfung sie nicht nennen muss; `file_content` und
        // `storage_path` sind nullbar wie in der echten Tabelle seit
        // 20261201120000.
        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                entity_type varchar(50) NOT NULL DEFAULT \'sponsor\',
                entity_id int(11) NOT NULL DEFAULT 0,
                file_size int(11) DEFAULT NULL,
                storage_driver varchar(20) NOT NULL DEFAULT \'database\',
                storage_path varchar(80) DEFAULT NULL,
                file_content longblob DEFAULT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::ATTACHMENTS_TABLE
        ));

        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                status varchar(32) NOT NULL,
                priority varchar(32) NOT NULL,
                created_by int(11) DEFAULT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::TASKS_TABLE
        ));

        Capsule::connection()->statement(sprintf(
            'CREATE TABLE %s (
                id int(11) NOT NULL AUTO_INCREMENT,
                event_type_id int(11) DEFAULT NULL,
                type varchar(255) NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci',
            self::TYPE_EVENTS_TABLE
        ));
    }

    public static function tearDownAfterClass(): void
    {
        self::dropScratchTables();
    }

    protected function setUp(): void
    {
        Bootstrap::setupTestDatabase();
    }

    /**
     * TRUNCATE statt DELETE, damit auch der Zähler für AUTO_INCREMENT wieder bei 1
     * beginnt - mehrere Tests verlassen sich auf die vergebenen Schlüssel.
     */
    protected function tearDown(): void
    {
        foreach (self::SCRATCH_TABLES as $table) {
            $used = Capsule::connection()->selectOne(sprintf('SELECT EXISTS (SELECT 1 FROM %s) AS used', $table));
            if ((int) $used->used === 1) {
                Capsule::connection()->statement('TRUNCATE TABLE ' . $table);
            }
        }

        parent::tearDown();
    }

    public function testEventGuardFindsTheTerminWithoutAudienceSource(): void
    {
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (id, project_id) VALUES (1, 7), (2, 8), (3, NULL)',
            self::EVENTS_TABLE
        ));
        // Nur Termin 1 ist umgeschrieben; Termin 2 hat zwar eine Zeile, aber für
        // ein anderes Projekt, und Termin 3 hatte nie ein Projekt.
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (event_id, source_type, reference_id)
             VALUES (1, 'project_members', 7), (2, 'project_members', 99), (2, 'role', 8)",
            self::AUDIENCE_TABLE
        ));

        $this->assertSame(1, $this->countFrom(DropEventsProjectId::ORPHANED_EVENTS_SQL, [
            'event_audience_sources' => self::AUDIENCE_TABLE,
            'events' => self::EVENTS_TABLE,
        ]));
    }

    public function testEventGuardStaysQuietWhenEveryTerminIsRewritten(): void
    {
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (id, project_id) VALUES (1, 7), (2, NULL)',
            self::EVENTS_TABLE
        ));
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (event_id, source_type, reference_id) VALUES (1, 'project_members', 7)",
            self::AUDIENCE_TABLE
        ));

        $this->assertSame(0, $this->countFrom(DropEventsProjectId::ORPHANED_EVENTS_SQL, [
            'event_audience_sources' => self::AUDIENCE_TABLE,
            'events' => self::EVENTS_TABLE,
        ]));
    }

    public function testBudgetGuardFindsTheCategoryWithoutFinanceGroup(): void
    {
        // Zeile 1 ist umgeschrieben, Zeile 2 blieb liegen, Zeile 3 trug nie einen
        // Gruppennamen und verliert deshalb auch nichts.
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (group_name, finance_group_id) VALUES ('Miete', 4), ('Noten', NULL), ('', NULL)",
            self::BUDGET_TABLE
        ));

        $this->assertSame(1, $this->countFrom(
            CreateFinanceGroupsAndLink::ORPHANED_BUDGET_CATEGORIES_SQL,
            ['budget_categories' => self::BUDGET_TABLE]
        ));
    }

    public function testBudgetGuardStaysQuietWhenEveryCategoryIsLinked(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (group_name, finance_group_id) VALUES ('Miete', 4), ('', NULL)",
            self::BUDGET_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            CreateFinanceGroupsAndLink::ORPHANED_BUDGET_CATEGORIES_SQL,
            ['budget_categories' => self::BUDGET_TABLE]
        ));
    }

    public function testNewsletterGuardFindsTheProjectlessNewsletter(): void
    {
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (project_id) VALUES (3), (NULL)',
            self::NEWSLETTERS_TABLE
        ));

        $this->assertSame(1, $this->countFrom(
            AllowNewslettersWithoutProject::PROJECTLESS_NEWSLETTERS_SQL,
            ['newsletters' => self::NEWSLETTERS_TABLE]
        ));
    }

    public function testNewsletterGuardStaysQuietWhenEveryNewsletterHasAProject(): void
    {
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (project_id) VALUES (3), (4)',
            self::NEWSLETTERS_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            AllowNewslettersWithoutProject::PROJECTLESS_NEWSLETTERS_SQL,
            ['newsletters' => self::NEWSLETTERS_TABLE]
        ));
    }

    /**
     * Der Rückbau von 20260513220000 schreibt je Newsletter **eine**
     * Terminquelle nach `newsletters.event_id` zurück und wirft die Tabelle
     * danach weg. Die Prüfung darf deshalb nicht alle Zeilen zählen, sondern
     * genau die, für die das alte Modell keinen Platz hat.
     */
    public function testRecipientSourceGuardFindsOnlyWhatTheOldModelCannotHold(): void
    {
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (id, project_id) VALUES (1, 7), (2, 8)',
            self::NEWSLETTERS_TABLE
        ));

        // Newsletter 1: die Projektquelle passt zu project_id 7 und ist
        // herzuleiten; die erste Terminquelle kommt in event_id unter, die
        // zweite nicht; "role" kennt das alte Modell nicht.
        // Newsletter 2: die Projektquelle nennt ein anderes Projekt als
        // project_id 8 - eine spätere Angabe, die verloren ginge -, und "user"
        // kennt das alte Modell ebenso wenig wie "role".
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (newsletter_id, source_type, reference_id) VALUES
                (1, 'project_members', 7),
                (1, 'event_attendees', 41),
                (1, 'event_attendees', 42),
                (1, 'role', 3),
                (2, 'project_members', 9),
                (2, 'user', 12)",
            self::RECIPIENT_SOURCES_TABLE
        ));

        $this->assertSame(4, $this->countFrom(
            AddNewsletterRecipientSources::UNRESTORABLE_SOURCES_SQL,
            [
                'newsletter_recipient_sources' => self::RECIPIENT_SOURCES_TABLE,
                'newsletters' => self::NEWSLETTERS_TABLE,
            ],
            'dropped'
        ));
    }

    public function testRecipientSourceGuardStaysQuietWhenEverySourceFitsBack(): void
    {
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (id, project_id) VALUES (1, 7), (2, 8)',
            self::NEWSLETTERS_TABLE
        ));

        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (newsletter_id, source_type, reference_id) VALUES
                (1, 'project_members', 7),
                (1, 'event_attendees', 41),
                (2, 'project_members', 8)",
            self::RECIPIENT_SOURCES_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            AddNewsletterRecipientSources::UNRESTORABLE_SOURCES_SQL,
            [
                'newsletter_recipient_sources' => self::RECIPIENT_SOURCES_TABLE,
                'newsletters' => self::NEWSLETTERS_TABLE,
            ],
            'dropped'
        ));
    }

    /**
     * Der Rückbau von 20261002090100 endet mit `DELETE FROM audience_filters`
     * ohne WHERE. Die Prüfung davor darf nicht die Freigabe-Filter zählen - die
     * sollen weg -, sondern genau die, auf die keine Freigabe zeigt.
     */
    public function testFilterGuardFindsOnlyTheFiltersNoSharePointsTo(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (id, created_at) VALUES (1, '2026-11-16 00:00:00'), (2, '2026-11-16 00:00:00'),
                (3, '2026-11-16 00:00:00'), (4, '2026-11-16 00:00:00')",
            self::FILTERS_TABLE
        ));

        // Filter 1 hängt an einer Ordnerfreigabe, Filter 2 an einer
        // Dateifreigabe - beide gehören dieser Migration und dürfen weg.
        // Filter 3 und 4 gehören jemand anderem: Deren Besitzer hat beim
        // Rückbau nicht geräumt, und das DELETE nähme sie still mit.
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (audience_filter_id) VALUES (1), (NULL)',
            self::FOLDER_SHARES_TABLE
        ));
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (audience_filter_id) VALUES (2)',
            self::FILE_SHARES_TABLE
        ));

        $this->assertSame(2, $this->countFrom(
            MoveFileSharesToAudienceFilters::FOREIGN_FILTERS_SQL,
            [
                'audience_filters' => self::FILTERS_TABLE,
                'file_folder_shares' => self::FOLDER_SHARES_TABLE,
                'file_shares' => self::FILE_SHARES_TABLE,
            ],
            'dropped'
        ));
    }

    public function testFilterGuardStaysQuietWhenEveryFilterBelongsToAShare(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (id, created_at) VALUES (1, '2026-11-16 00:00:00'), (2, '2026-11-16 00:00:00')",
            self::FILTERS_TABLE
        ));

        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (audience_filter_id) VALUES (1)',
            self::FOLDER_SHARES_TABLE
        ));
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (audience_filter_id) VALUES (2)',
            self::FILE_SHARES_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            MoveFileSharesToAudienceFilters::FOREIGN_FILTERS_SQL,
            [
                'audience_filters' => self::FILTERS_TABLE,
                'file_folder_shares' => self::FOLDER_SHARES_TABLE,
                'file_shares' => self::FILE_SHARES_TABLE,
            ],
            'dropped'
        ));
    }

    /**
     * Der Rückbau von 20261005090100 nimmt die Spalte `channel` zurück. Was an
     * der Glocke hängt, hat im alten Schlüssel keinen Platz - bisher wurde es
     * dafür still gelöscht, obwohl es Entscheidungen von Mitgliedern sind.
     */
    public function testBellSettingGuardFindsTheSettingThatIsNotAboutMail(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (user_id, notification_type, channel) VALUES
             (1, 'task_comment', 'mail'), (1, 'task_comment', 'in_app')",
            self::SETTINGS_TABLE
        ));

        $this->assertSame(1, $this->countFrom(
            AddChannelToUserNotificationSettings::BELL_SETTINGS_SQL,
            ['user_notification_settings' => self::SETTINGS_TABLE],
            'bell_settings'
        ));
    }

    public function testBellSettingGuardStaysQuietWhenEverySettingIsAboutMail(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (user_id, notification_type, channel) VALUES
             (1, 'task_comment', 'mail'), (2, 'event_cancelled', 'mail')",
            self::SETTINGS_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            AddChannelToUserNotificationSettings::BELL_SETTINGS_SQL,
            ['user_notification_settings' => self::SETTINGS_TABLE],
            'bell_settings'
        ));
    }

    public function testJournalGuardFindsBothTheLockEntryAndTheEntryWithoutBooking(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (finance_id, action) VALUES
             (5, 'create'), (NULL, 'lock'), (NULL, 'update')",
            self::REVISIONS_TABLE
        ));

        $this->assertSame(2, $this->countFrom(
            AllowLockEntriesInFinanceJournal::UNFITTING_REVISIONS_SQL,
            ['finance_revisions' => self::REVISIONS_TABLE]
        ));
    }

    public function testJournalGuardStaysQuietWhenEveryEntryFitsTheNarrowerColumn(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (finance_id, action) VALUES (5, 'create'), (6, 'reverse')",
            self::REVISIONS_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            AllowLockEntriesInFinanceJournal::UNFITTING_REVISIONS_SQL,
            ['finance_revisions' => self::REVISIONS_TABLE]
        ));
    }

    /**
     * Der Rückbau von 20260830120000 schreibt je Aufgabe **eine** Zuweisung
     * zurück. Die Prüfung darf deshalb nicht alle Zeilen zählen, sondern genau
     * die, für die in `tasks.assigned_to` kein Platz ist.
     */
    public function testAssigneeGuardFindsOnlyTheSurplusAssignments(): void
    {
        // Aufgabe 1 hat drei Zugewiesene: zwei davon fallen weg. Aufgabe 2 hat
        // genau einen und verliert nichts.
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (task_id, user_id) VALUES (1, 4), (1, 7), (1, 9), (2, 5)',
            self::ASSIGNEES_TABLE
        ));

        $this->assertSame(2, $this->countFrom(
            AllowMultipleTaskAssignees::SURPLUS_ASSIGNEES_SQL,
            ['task_assignees' => self::ASSIGNEES_TABLE],
            'dropped'
        ));
    }

    public function testAssigneeGuardStaysQuietWhenEveryTaskHasOneAssignee(): void
    {
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (task_id, user_id) VALUES (1, 4), (2, 5), (3, 6)',
            self::ASSIGNEES_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            AllowMultipleTaskAssignees::SURPLUS_ASSIGNEES_SQL,
            ['task_assignees' => self::ASSIGNEES_TABLE],
            'dropped'
        ));
    }

    /**
     * Der Rückbau von 20261122120000 lässt nur die Gruppe stehen, die noch in
     * `finances.finance_group_id` steht. Jede weitere Zuordnung einer Buchung
     * wäre mit dem DROP TABLE weg.
     */
    public function testFinanceGroupAssignmentGuardFindsOnlyTheSurplusAssignments(): void
    {
        // Buchung 1 hat Gruppe 3 in der Spalte und zusätzlich 5 und 7 - zwei
        // fallen weg. Buchung 2 hat nur ihre Spaltengruppe.
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (id, finance_group_id) VALUES (1, 3), (2, 4)',
            self::FINANCES_TABLE
        ));
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (finance_id, finance_group_id) VALUES (1, 3), (1, 5), (1, 7), (2, 4)',
            self::GROUP_ASSIGNMENTS_TABLE
        ));

        $this->assertSame(2, $this->countFrom(
            CreateFinanceGroupAssignments::SURPLUS_ASSIGNMENTS_SQL,
            ['finance_group_assignments' => self::GROUP_ASSIGNMENTS_TABLE, 'finances' => self::FINANCES_TABLE],
            'dropped'
        ));
    }

    /**
     * 20261122130000 entfernt `finances.group_name` und `finance_group_id`. Vorher
     * muss jede Gruppe, die dort stand, eine Zuordnung haben - über die ID oder,
     * wo sie fehlt, über den Namen.
     */
    public function testUnmigratedGroupGuardFindsTheBookingWithoutAssignment(): void
    {
        Capsule::connection()->insert(sprintf("INSERT INTO %s (id, name) VALUES (3, 'Konzert'), (4, 'Reise')", self::GROUPS_TABLE));
        // 1: per ID zugeordnet, 2: per Namen zugeordnet, 3: ID ohne Zuordnung,
        // 4: Name ohne Zuordnung, 5: ohne Gruppe, 6: Name ohne passende Gruppe,
        // 7: leerer Name (benennt keine Gruppe).
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (id, group_name, finance_group_id) VALUES
                (1, 'Konzert', 3), (2, 'Reise', NULL), (3, 'Konzert', 3), (4, 'reise', NULL), (5, NULL, NULL),
                (6, 'Verwaist', NULL), (7, '', NULL)",
            self::FINANCES_TABLE
        ));
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (finance_id, finance_group_id) VALUES (1, 3), (2, 4)',
            self::GROUP_ASSIGNMENTS_TABLE
        ));

        $this->assertSame(3, $this->countFrom(
            \DropGroupColumnsFromFinances::UNMIGRATED_GROUPS_SQL,
            [
                'finance_group_assignments' => self::GROUP_ASSIGNMENTS_TABLE,
                'finance_groups' => self::GROUPS_TABLE,
                'finances' => self::FINANCES_TABLE,
            ],
            'unmigrated'
        ));
    }

    public function testUnmigratedGroupGuardStaysQuietWhenEveryGroupIsAssigned(): void
    {
        Capsule::connection()->insert(sprintf("INSERT INTO %s (id, name) VALUES (3, 'Konzert')", self::GROUPS_TABLE));
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (id, group_name, finance_group_id) VALUES (1, 'Konzert', 3), (2, NULL, NULL)",
            self::FINANCES_TABLE
        ));
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (finance_id, finance_group_id) VALUES (1, 3)',
            self::GROUP_ASSIGNMENTS_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            \DropGroupColumnsFromFinances::UNMIGRATED_GROUPS_SQL,
            [
                'finance_group_assignments' => self::GROUP_ASSIGNMENTS_TABLE,
                'finance_groups' => self::GROUPS_TABLE,
                'finances' => self::FINANCES_TABLE,
            ],
            'unmigrated'
        ));
    }

    public function testFinanceGroupAssignmentGuardStaysQuietWhenEveryAssignmentFitsTheColumn(): void
    {
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (id, finance_group_id) VALUES (1, 3), (2, NULL)',
            self::FINANCES_TABLE
        ));
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (finance_id, finance_group_id) VALUES (1, 3)',
            self::GROUP_ASSIGNMENTS_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            CreateFinanceGroupAssignments::SURPLUS_ASSIGNMENTS_SQL,
            ['finance_group_assignments' => self::GROUP_ASSIGNMENTS_TABLE, 'finances' => self::FINANCES_TABLE],
            'dropped'
        ));
    }

    /**
     * Der Rückbau von 20260621120000 schreibt die Gruppennamen nach
     * budget_categories.group_name zurück, und finances.group_name stand
     * ohnehin daneben. Nur eine Gruppe, die in keiner der beiden Spalten
     * vorkommt, ist nach dem DROP TABLE nirgends mehr benannt.
     */
    public function testFinanceGroupGuardFindsOnlyTheGroupThatIsNamedNowhere(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (name) VALUES ('Miete'), ('Noten'), ('Reise')",
            self::GROUPS_TABLE
        ));
        // "Miete" überlebt in der Budget-Kategorie, "Noten" im Spiegelfeld der
        // Buchung - nur "Reise" wäre weg.
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (group_name, finance_group_id) VALUES ('Miete', 1)",
            self::BUDGET_TABLE
        ));
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (group_name) VALUES ('Noten')",
            self::FINANCES_TABLE
        ));

        $this->assertSame(1, $this->countFrom(
            CreateFinanceGroupsAndLink::VANISHING_FINANCE_GROUPS_SQL,
            [
                'finance_groups' => self::GROUPS_TABLE,
                'budget_categories' => self::BUDGET_TABLE,
                'finances' => self::FINANCES_TABLE,
            ],
            'vanishing'
        ));
    }

    public function testFinanceGroupGuardStaysQuietWhenEveryGroupIsNamedSomewhere(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (name) VALUES ('Miete'), ('Noten')",
            self::GROUPS_TABLE
        ));
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (group_name, finance_group_id) VALUES ('Miete', 1)",
            self::BUDGET_TABLE
        ));
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (group_name) VALUES ('Noten')",
            self::FINANCES_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            CreateFinanceGroupsAndLink::VANISHING_FINANCE_GROUPS_SQL,
            [
                'finance_groups' => self::GROUPS_TABLE,
                'budget_categories' => self::BUDGET_TABLE,
                'finances' => self::FINANCES_TABLE,
            ],
            'vanishing'
        ));
    }

    /**
     * Der Rückbau von 20260815140000 darf die beiden unberührten Vorgabekonten
     * mitnehmen - sie stammen aus dem eigenen `up()`. Alles andere ist Eingabe.
     */
    public function testAccountGuardFindsTheAccountsThatAreNotUntouchedDefaults(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (name, iban, opening_balance) VALUES
             ('Barkassa', NULL, '0.00'),
             ('Bankkonto', 'AT611904300234573201', '0.00'),
             ('Projektkonto', NULL, '0.00'),
             ('Bankkonto', NULL, '150.00')",
            self::ACCOUNTS_TABLE
        ));

        // Unberührt ist nur die Barkassa; die anderen drei tragen eine IBAN,
        // einen eigenen Namen oder einen geänderten Anfangsstand.
        $this->assertSame(3, $this->countFrom(
            CreateFinanceAccounts::USER_OWNED_ACCOUNTS_SQL,
            ['finance_accounts' => self::ACCOUNTS_TABLE],
            'rows_left'
        ));
    }

    public function testAccountGuardStaysQuietForTheUntouchedDefaults(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (name, iban, opening_balance) VALUES
             ('Barkassa', NULL, '0.00'), ('Bankkonto', NULL, '0.00')",
            self::ACCOUNTS_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            CreateFinanceAccounts::USER_OWNED_ACCOUNTS_SQL,
            ['finance_accounts' => self::ACCOUNTS_TABLE],
            'rows_left'
        ));
    }

    /**
     * 20261218101000: Der Rückbau darf nur die unberührten Startposten
     * mitnehmen; ein eigener oder umbenannter Posten muss ihn aufhalten.
     * Läuft gegen die echte Tabelle `grant_items` und räumt hinterher auf.
     */
    public function testGrantItemGuardFindsOnlyTheCustomItem(): void
    {
        $connection = Capsule::connection();
        $this->assertSame(0, $this->countFrom(CreateGrantTables::customItemsSql(), [], 'rows_left'));

        $connection->insert("INSERT INTO grant_items (name, sort_order, is_active) VALUES ('Eigener Posten', 999, 1)");
        try {
            $this->assertSame(1, $this->countFrom(CreateGrantTables::customItemsSql(), [], 'rows_left'));
        } finally {
            $connection->delete("DELETE FROM grant_items WHERE name = 'Eigener Posten'");
        }
    }

    /**
     * 20261022120000 verengt `attendance.status` von varchar auf ein ENUM. Ein
     * Wert, den das ENUM nicht kennt, wird vom ALTER zur leeren Zeichenkette -
     * die Erfassung wäre dann still weg.
     */
    public function testAttendanceGuardFindsTheStatusOutsideTheEnum(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (status) VALUES ('present'), ('unknown'), ('anwesend')",
            self::ATTENDANCE_TABLE
        ));

        $this->assertSame(1, $this->countFrom(
            RequireKnownAttendanceStatus::UNKNOWN_STATUSES_SQL,
            ['attendance' => self::ATTENDANCE_TABLE],
            'unknown_statuses'
        ));
    }

    public function testAttendanceGuardStaysQuietWhenEveryStatusIsKnown(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (status) VALUES ('present'), ('excused'), ('unexcused'), ('unknown')",
            self::ATTENDANCE_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            RequireKnownAttendanceStatus::UNKNOWN_STATUSES_SQL,
            ['attendance' => self::ATTENDANCE_TABLE],
            'unknown_statuses'
        ));
    }

    /**
     * 20261029120000 verengt `song_resources.resource_type` auf ein ENUM mit
     * dem einzigen Wert `link`. Jede andere Art würde das ALTER zur leeren
     * Zeichenkette machen, und die Quelle hinge danach an keiner Art mehr.
     */
    public function testSongResourceGuardFindsTheTypeOutsideTheEnum(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (resource_type) VALUES ('link'), ('link'), ('lnik')",
            self::SONG_RESOURCES_TABLE
        ));

        $this->assertSame(1, $this->countFrom(
            RequireKnownSongResourceType::UNKNOWN_TYPES_SQL,
            ['song_resources' => self::SONG_RESOURCES_TABLE],
            'unknown_types'
        ));
    }

    public function testSongResourceGuardStaysQuietWhenEveryTypeIsKnown(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (resource_type) VALUES ('link'), ('link')",
            self::SONG_RESOURCES_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            RequireKnownSongResourceType::UNKNOWN_TYPES_SQL,
            ['song_resources' => self::SONG_RESOURCES_TABLE],
            'unknown_types'
        ));
    }

    /**
     * 20261210030000 verengt `event_series.frequency` auf ein ENUM mit den vier
     * Takten. Ein anderer Takt würde vom ALTER zur leeren Zeichenkette, und die
     * Serie hinge danach an keinem Takt mehr.
     */
    public function testEventSeriesGuardFindsTheFrequencyOutsideTheEnum(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (frequency) VALUES ('weekly'), ('monthly'), ('monthy')",
            self::EVENT_SERIES_TABLE
        ));

        $this->assertSame(1, $this->countFrom(
            RequireKnownEventSeriesFrequency::UNKNOWN_FREQUENCIES_SQL,
            ['event_series' => self::EVENT_SERIES_TABLE],
            'unknown_frequencies'
        ));
    }

    public function testEventSeriesGuardStaysQuietWhenEveryFrequencyIsKnown(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (frequency) VALUES ('daily'), ('weekly'), ('monthly'), ('yearly')",
            self::EVENT_SERIES_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            RequireKnownEventSeriesFrequency::UNKNOWN_FREQUENCIES_SQL,
            ['event_series' => self::EVENT_SERIES_TABLE],
            'unknown_frequencies'
        ));
    }

    /**
     * 20261101120000 macht `attachments.file_size` zur Pflicht. Der Nachtrag trägt
     * die echte Länge des BLOBs ein und lässt eine gespeicherte Größe stehen; bleibt
     * trotzdem eine Zeile leer, schlägt die Prüfung vor dem ALTER an.
     */
    public function testAttachmentBackfillStoresTheRealLengthAndKeepsRecordedSizes(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (file_size, file_content) VALUES (NULL, 'abcde'), (1000, 'xy')",
            self::ATTACHMENTS_TABLE
        ));
        $tables = ['attachments' => self::ATTACHMENTS_TABLE];

        $this->assertSame(1, $this->countFrom(RequireFileSizeOnAttachments::MISSING_SIZES_SQL, $tables, 'missing_sizes'));

        $ids = Capsule::connection()->select(strtr(RequireFileSizeOnAttachments::MISSING_SIZE_IDS_SQL, $tables));
        $this->assertCount(1, $ids, 'Nur die Zeile ohne Größe wird angefasst.');
        foreach ($ids as $row) {
            Capsule::connection()->update(sprintf(
                strtr(RequireFileSizeOnAttachments::FILL_SIZE_SQL, $tables),
                (int) $row->id
            ));
        }

        $sizes = Capsule::table(self::ATTACHMENTS_TABLE)->orderBy('id')->pluck('file_size')->all();
        $this->assertSame([5, 1000], array_map('intval', $sizes));
        $this->assertSame(0, $this->countFrom(RequireFileSizeOnAttachments::MISSING_SIZES_SQL, $tables, 'missing_sizes'));
    }

    /**
     * 20261023124000 macht Sponsoren-Logos zu eigenen Anhängen und entfernt
     * `sponsors.logo_attachment_id`. Der Rückbau kennt nur ein Logo je Sponsor;
     * hat einer mehrere, gäbe es keine richtige Wahl, welches "das" Logo ist,
     * und die übrigen verlören ihre Kennzeichnung. Genau das zählt die Prüfung
     * im `down()`.
     *
     * Gezählt werden Sponsoren, nicht Anhänge: Zwei überzählige Logos bei einem
     * Sponsor sind ein Fall, nicht zwei. Deshalb steht die Zahl 1 hier, obwohl
     * drei Logo-Zeilen in der Tabelle liegen.
     */
    public function testSponsorLogoGuardFindsOnlyTheSponsorWithSeveralLogos(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (entity_type, entity_id, file_content) VALUES
                ('sponsor_logo', 1, 'a'),
                ('sponsor_logo', 1, 'b'),
                ('sponsor_logo', 2, 'c'),
                ('sponsor', 1, 'd'),
                ('sponsor', 1, 'e')",
            self::ATTACHMENTS_TABLE
        ));

        $this->assertSame(1, $this->countFrom(
            MoveSponsorLogosToOwnAttachments::SPONSORS_WITH_SEVERAL_LOGOS_SQL,
            ['attachments' => self::ATTACHMENTS_TABLE],
            'rows_left'
        ));
    }

    /**
     * Die Gegenprobe. Wichtig ist hier die zweite Hälfte: Mehrere Anhänge
     * desselben Sponsors, die *keine* Logos sind, dürfen nicht anschlagen -
     * sonst blockierte jeder Sponsor mit zwei Mediadaten-Dateien den Rückbau.
     */
    public function testSponsorLogoGuardStaysQuietWhenEverySponsorHasAtMostOneLogo(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (entity_type, entity_id, file_content) VALUES
                ('sponsor_logo', 1, 'a'),
                ('sponsor_logo', 2, 'b'),
                ('sponsor', 1, 'c'),
                ('sponsor', 1, 'd')",
            self::ATTACHMENTS_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            MoveSponsorLogosToOwnAttachments::SPONSORS_WITH_SEVERAL_LOGOS_SQL,
            ['attachments' => self::ATTACHMENTS_TABLE],
            'rows_left'
        ));
    }

    /**
     * Die Liste der IDs darf den BLOB nicht nennen - sonst liest schon sie jeden
     * Anhang, auch wenn nichts nachzutragen ist.
     */
    public function testAttachmentBackfillFindsItsRowsWithoutNamingTheBlob(): void
    {
        $this->assertStringNotContainsString('file_content', RequireFileSizeOnAttachments::MISSING_SIZE_IDS_SQL);
        $this->assertStringNotContainsString('file_content', RequireFileSizeOnAttachments::MISSING_SIZES_SQL);
    }

    /**
     * 20261022130000 schreibt Zustand und Dringlichkeit der Aufgaben auf
     * englische Bezeichner um. Was die Zuordnung nicht kennt, überlebt das
     * UPDATE unverändert und wird vom folgenden ENUM zur leeren Zeichenkette.
     *
     * Die Prüfung deckt beide Richtungen ab - deutsche und englische Werte
     * gelten als abgebildet -, weil dieselbe Abfrage auch im `down()` läuft.
     */
    public function testTaskGuardFindsTheUnmappedStatusAndPriority(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (status, priority) VALUES
             ('Offen', 'Mittel'), ('done', 'high'), ('Wartet', 'Mittel'), ('Offen', 'Dringend')",
            self::TASKS_TABLE
        ));

        $this->assertSame(2, $this->countFrom(
            UseEnglishTaskStatusValues::UNMAPPED_TASKS_SQL,
            ['tasks' => self::TASKS_TABLE],
            'unmapped_rows'
        ));
    }

    public function testTaskGuardStaysQuietForBothSpellings(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (status, priority) VALUES
             ('Offen', 'Niedrig'), ('In Bearbeitung', 'Mittel'), ('Abgeschlossen', 'Hoch'),
             ('open', 'low'), ('in_progress', 'medium'), ('blocked', 'high'), ('done', 'low')",
            self::TASKS_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            UseEnglishTaskStatusValues::UNMAPPED_TASKS_SQL,
            ['tasks' => self::TASKS_TABLE],
            'unmapped_rows'
        ));
    }

    /**
     * 20261123140000 macht `tasks.created_by` nullbar, damit eine Aufgabe die
     * Löschung ihres Erstellers überlebt. Ihr `down()` verengt die Spalte wieder
     * auf NOT NULL - die Prüfung davor findet genau die Aufgaben, die dann
     * keinen Platz mehr hätten.
     */
    public function testCreatorlessTaskGuardFindsTheTaskWithoutACreator(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (status, priority, created_by) VALUES
             ('open', 'low', 7), ('open', 'low', NULL), ('done', 'high', NULL)",
            self::TASKS_TABLE
        ));

        $this->assertSame(2, $this->countFrom(
            KeepTasksWhenTheirCreatorIsDeleted::CREATORLESS_TASKS_SQL,
            ['tasks' => self::TASKS_TABLE],
            'rows_left'
        ));
    }

    /**
     * 20261201120000 legt Anhänge auf die Platte. Sein down() stellt
     * `file_content` wieder auf NOT NULL und entfernt `storage_path` - jeder
     * Anhang, der nicht mehr in der Datenbank liegt, wäre danach unerreichbar.
     */
    public function testAttachmentsOffDatabaseGuardFindsAttachmentsOnDisk(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (file_size, file_content, storage_driver) VALUES
             (3, 'abc', 'database'), (0, '', 'local'), (0, '', 'local')",
            self::ATTACHMENTS_TABLE
        ));

        $this->assertSame(2, $this->countFrom(
            AddStorageColumnsToAttachments::OFF_DATABASE_SQL,
            ['attachments' => self::ATTACHMENTS_TABLE],
            'off_database'
        ));
    }

    /**
     * 20261207120000 macht `storage_driver` zu einem ENUM. Ein Wert außerhalb
     * der beiden würde beim ALTER zur leeren Zeichenkette - die Prüfung davor
     * findet genau die Zeilen, die das träfe.
     */
    public function testUnknownStorageDriverGuardFindsTheForeignDriver(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (file_size, file_content, storage_driver, storage_path) VALUES
             (3, 'abc', 'database', NULL), (0, NULL, 'local', 'ab/cd/ff'),
             (0, NULL, 's3', 'ab/cd/ee'), (0, NULL, '', NULL)",
            self::ATTACHMENTS_TABLE
        ));

        $this->assertSame(2, $this->countFrom(
            RequireKnownAttachmentStorageDriver::UNKNOWN_DRIVERS_SQL,
            ['attachments' => self::ATTACHMENTS_TABLE],
            'unknown_drivers'
        ));
    }

    public function testUnknownStorageDriverGuardStaysQuietForTheTwoKnownDrivers(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (file_size, file_content, storage_driver, storage_path) VALUES
             (3, 'abc', 'database', NULL), (0, NULL, 'local', 'ab/cd/ff')",
            self::ATTACHMENTS_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            RequireKnownAttachmentStorageDriver::UNKNOWN_DRIVERS_SQL,
            ['attachments' => self::ATTACHMENTS_TABLE],
            'unknown_drivers'
        ));
    }

    /**
     * 20261207121000 sichert zu, dass der Inhalt dort liegt, wo der Treiber ihn
     * ansagt. Die Prüfung davor findet beide Richtungen: die Zeile auf der
     * Platte ohne Pfad und die in der Datenbank ohne BLOB.
     */
    public function testContentMismatchGuardFindsBothEmptyShapes(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (file_size, file_content, storage_driver, storage_path) VALUES
             (3, 'abc', 'database', NULL), (0, NULL, 'local', 'ab/cd/ff'),
             (0, NULL, 'local', NULL), (0, NULL, 'database', NULL)",
            self::ATTACHMENTS_TABLE
        ));

        $this->assertSame(2, $this->countFrom(
            RequireAttachmentContentMatchingItsDriver::MISMATCHED_ROWS_SQL,
            ['attachments' => self::ATTACHMENTS_TABLE],
            'mismatched'
        ));
    }

    /**
     * Eine Zeile auf der Platte ohne Prüfsumme ist keine Abweichung: Die Zählung
     * darf sie nicht mitnehmen, sonst blockierte sie eine Umstellung, die
     * `FileBackupService` ausdrücklich verkraftet.
     */
    public function testContentMismatchGuardStaysQuietForRowsWithTheirContentInPlace(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (file_size, file_content, storage_driver, storage_path) VALUES
             (3, 'abc', 'database', NULL), (0, NULL, 'local', 'ab/cd/ff')",
            self::ATTACHMENTS_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            RequireAttachmentContentMatchingItsDriver::MISMATCHED_ROWS_SQL,
            ['attachments' => self::ATTACHMENTS_TABLE],
            'mismatched'
        ));
    }

    /**
     * 20261207122000 macht `created_by` von Newsletter und Vorlage nullbar,
     * damit beide die Löschung ihres Verfassers überleben. Ihr `down()` verengt
     * die Spalten wieder auf NOT NULL - die Prüfungen davor finden genau die
     * Zeilen, die dann keinen Platz mehr hätten.
     */
    public function testAuthorlessNewsletterGuardsFindTheRowsWithoutAnAuthor(): void
    {
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (created_by) VALUES (7), (NULL), (NULL)',
            self::NEWSLETTERS_TABLE
        ));
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (created_by) VALUES (7), (NULL)',
            self::NEWSLETTER_TEMPLATES_TABLE
        ));

        $this->assertSame(2, $this->countFrom(
            KeepNewslettersWhenTheirCreatorIsDeleted::AUTHORLESS_NEWSLETTERS_SQL,
            ['newsletters' => self::NEWSLETTERS_TABLE],
            'rows_left'
        ));
        $this->assertSame(1, $this->countFrom(
            KeepNewslettersWhenTheirCreatorIsDeleted::AUTHORLESS_TEMPLATES_SQL,
            ['newsletter_templates' => self::NEWSLETTER_TEMPLATES_TABLE],
            'rows_left'
        ));
    }

    public function testAuthorlessNewsletterGuardsStayQuietWhenEveryRowHasAnAuthor(): void
    {
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (created_by) VALUES (7), (9)',
            self::NEWSLETTERS_TABLE
        ));
        Capsule::connection()->insert(sprintf(
            'INSERT INTO %s (created_by) VALUES (7)',
            self::NEWSLETTER_TEMPLATES_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            KeepNewslettersWhenTheirCreatorIsDeleted::AUTHORLESS_NEWSLETTERS_SQL,
            ['newsletters' => self::NEWSLETTERS_TABLE],
            'rows_left'
        ));
        $this->assertSame(0, $this->countFrom(
            KeepNewslettersWhenTheirCreatorIsDeleted::AUTHORLESS_TEMPLATES_SQL,
            ['newsletter_templates' => self::NEWSLETTER_TEMPLATES_TABLE],
            'rows_left'
        ));
    }

    public function testAttachmentsOffDatabaseGuardStaysQuietWhileEverythingIsInTheDatabase(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (file_size, file_content) VALUES (3, 'abc'), (2, 'xy')",
            self::ATTACHMENTS_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            AddStorageColumnsToAttachments::OFF_DATABASE_SQL,
            ['attachments' => self::ATTACHMENTS_TABLE],
            'off_database'
        ));
    }

    public function testCreatorlessTaskGuardStaysQuietWhenEveryTaskHasACreator(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (status, priority, created_by) VALUES
             ('open', 'low', 7), ('done', 'high', 9)",
            self::TASKS_TABLE
        ));

        $this->assertSame(0, $this->countFrom(
            KeepTasksWhenTheirCreatorIsDeleted::CREATORLESS_TASKS_SQL,
            ['tasks' => self::TASKS_TABLE],
            'rows_left'
        ));
    }

    /**
     * `events.type` fällt, weil der Name in `event_types.name` steht. Verloren
     * geht er nur dort, wo keine Terminart hängt - das Nachtragen im up() hat
     * dann keine gefunden.
     */
    public function testTypeTextGuardFindsTheTerminWithoutEventType(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (id, event_type_id, type)
             VALUES (1, NULL, 'Hausprobe'), (2, 5, 'Probe'), (3, NULL, ''), (4, NULL, '   ')",
            self::TYPE_EVENTS_TABLE
        ));

        // Nur Termin 1 verliert etwas: Termin 2 hängt an einer Terminart,
        // Termin 3 und 4 tragen gar keinen Namen.
        $this->assertSame(1, $this->countFrom(DropTypeFromEvents::ORPHANED_TYPE_TEXTS, [
            'events' => self::TYPE_EVENTS_TABLE,
        ]));
    }

    public function testTypeTextGuardStaysQuietWhenEveryTerminHasItsEventType(): void
    {
        Capsule::connection()->insert(sprintf(
            "INSERT INTO %s (id, event_type_id, type)
             VALUES (1, 5, 'Probe'), (2, 6, 'Veralteter Name'), (3, NULL, '')",
            self::TYPE_EVENTS_TABLE
        ));

        // Termin 2 trägt bewusst einen veralteten Text neben einer vorhandenen
        // Terminart - genau der Fehler, den Lauf 72 behoben hat. Er zählt nicht
        // als Verlust, der gültige Name steht in `event_types.name`.
        $this->assertSame(0, $this->countFrom(DropTypeFromEvents::ORPHANED_TYPE_TEXTS, [
            'events' => self::TYPE_EVENTS_TABLE,
        ]));
    }

    /**
     * Dieselbe Anweisung wie in der Migration, nur auf den Wegwerf-Tabellen.
     *
     * @param array<string, string> $tableMap
     */
    private function countFrom(string $sql, array $tableMap, string $column = 'orphaned'): int
    {
        $row = Capsule::connection()->selectOne(strtr($sql, $tableMap));

        return (int) $row->{$column};
    }

    private static function dropScratchTables(): void
    {
        foreach (self::SCRATCH_TABLES as $table) {
            Capsule::connection()->statement('DROP TABLE IF EXISTS ' . $table);
        }
    }
}
