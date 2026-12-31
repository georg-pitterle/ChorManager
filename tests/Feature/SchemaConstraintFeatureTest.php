<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Prüft die Zusicherungen aus den Migrationen 20260825120000 bis 20260825120200
 * direkt am Schema. Die drei Punkte kamen aus dem Review von db/migrations:
 *
 * - calendar_subscription_tokens hing ohne Fremdschlüssel an users und sammelte
 *   nach gelöschten Mitgliedern Karteileichen.
 * - Die beiden Zielgruppen-Tabellen ließen doppelte Quellen zu; verhindert hat
 *   das bisher nur die Anwendung.
 * - finances.payment_date war unindiziert, obwohl Kassabericht und
 *   Jahres-Kennzahlen darüber filtern.
 */
final class SchemaConstraintFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
    }

    public function testCalendarSubscriptionTokensCascadeOnUserDelete(): void
    {
        $foreignKey = $this->foreignKeyFor('calendar_subscription_tokens', 'user_id');

        $this->assertNotNull(
            $foreignKey,
            'calendar_subscription_tokens.user_id braucht einen Fremdschlüssel auf users.'
        );
        $this->assertSame('users', $foreignKey['REFERENCED_TABLE_NAME']);
        $this->assertSame('id', $foreignKey['REFERENCED_COLUMN_NAME']);
        $this->assertSame(
            'CASCADE',
            $this->deleteRuleFor((string) $foreignKey['CONSTRAINT_NAME']),
            'Ein gelöschtes Mitglied muss sein Kalender-Token mitnehmen.'
        );
    }

    /**
     * Aus dem Review von db/migrations (Lauf 20): users.last_project_id war die
     * letzte Spalte im Schema, die auf eine andere Tabelle zeigt, ohne es der
     * Datenbank zu sagen. SET NULL statt CASCADE - ein gelöschtes Projekt nimmt
     * die Erinnerung an die Auswahl mit, nicht das Mitglied.
     */
    public function testUsersLoseOnlyTheirSelectionWhenAProjectIsDeleted(): void
    {
        $foreignKey = $this->foreignKeyFor('users', 'last_project_id');

        $this->assertNotNull(
            $foreignKey,
            'users.last_project_id braucht einen Fremdschlüssel auf projects.'
        );
        $this->assertSame('projects', $foreignKey['REFERENCED_TABLE_NAME']);
        $this->assertSame('id', $foreignKey['REFERENCED_COLUMN_NAME']);
        $this->assertSame(
            'SET NULL',
            $this->deleteRuleFor((string) $foreignKey['CONSTRAINT_NAME']),
            'Ein gelöschtes Projekt darf das Mitglied nicht mitnehmen, nur seine Auswahl.'
        );
    }

    /**
     * Aus dem Review von db/migrations (Lauf 118): `user_notifications.comment_id`
     * zeigte auf `comments.id`, ohne es der Datenbank zu sagen. Dass ein
     * gelöschter Kommentar seine Glocken-Einträge mitnimmt, hing allein an der
     * Anwendung - und der Eintrag trägt die erste Zeile des Kommentars als Text.
     * Ein zweiter Löschweg hätte ihn dort lesbar stehen lassen, obwohl die Zeile
     * in `comments` längst weg ist.
     *
     * CASCADE und nicht SET NULL: Ohne seinen Kommentar hat der Eintrag keinen
     * Inhalt mehr, auf den sein Link zeigt - genau das tut
     * `InAppNotificationStore::deleteForComment()` heute schon.
     */
    public function testNotificationsFollowTheirDeletedComment(): void
    {
        $foreignKey = $this->foreignKeyFor('user_notifications', 'comment_id');

        $this->assertNotNull(
            $foreignKey,
            'user_notifications.comment_id braucht einen Fremdschlüssel auf comments.'
        );
        $this->assertSame('comments', $foreignKey['REFERENCED_TABLE_NAME']);
        $this->assertSame('id', $foreignKey['REFERENCED_COLUMN_NAME']);
        $this->assertSame(
            'CASCADE',
            $this->deleteRuleFor((string) $foreignKey['CONSTRAINT_NAME']),
            'Ein gelöschter Kommentar muss seinen Glocken-Eintrag mitnehmen.'
        );
    }

    /**
     * Die Zusicherung von oben an der Datenbank selbst: Ein Eintrag ohne seinen
     * Kommentar darf nicht entstehen, und ein gelöschter Kommentar nimmt ihn mit.
     */
    public function testTheDatabaseItselfRemovesTheNotificationWithTheComment(): void
    {
        $userId = (int) Capsule::table('users')->insertGetId([
            'first_name' => 'Glocke',
            'last_name' => 'Kaskade',
            // naming:ascii
            'email' => 'glocke.kaskade.' . uniqid('', false) . '@chor.local',
            'password' => 'x',
        ]);
        $commentId = (int) Capsule::table('comments')->insertGetId([
            'entity_type' => 'event',
            'entity_id' => 1,
            'user_id' => $userId,
            'comment' => 'Versehentlich geschrieben',
        ]);
        Capsule::table('user_notifications')->insert([
            'user_id' => $userId,
            'notification_type' => 'comment_added',
            'title' => 'Neue Bemerkung',
            'body' => 'Versehentlich geschrieben',
            'link' => '/events/1',
            'entity_type' => 'event',
            'entity_id' => 1,
            'comment_id' => $commentId,
            'created_at' => '2026-12-28 00:00:00',
        ]);

        Capsule::table('comments')->where('id', $commentId)->delete();
        $left = Capsule::table('user_notifications')->where('comment_id', $commentId)->count();

        // Aufräumen vor der Zusicherung: Ein roter Lauf dürfte sonst seine Zeilen
        // stehen lassen, und der Leck-Wächter der Suite meldete den Folgefehler
        // statt der Ursache.
        Capsule::table('user_notifications')->where('comment_id', $commentId)->delete();
        Capsule::table('users')->where('id', $userId)->delete();

        $this->assertSame(0, $left, 'Der Glocken-Eintrag muss mit seinem Kommentar verschwinden.');
    }

    public function testAudienceFilterConditionsRejectDuplicates(): void
    {
        $this->assertTrue(
            $this->hasUniqueIndex('audience_filter_conditions', ['audience_filter_id', 'category', 'reference_id']),
            'Derselbe Wert darf in einer Zielgruppen-Zeile nur einmal stehen.'
        );
    }

    public function testNewsletterRecipientSourcesRejectDuplicates(): void
    {
        $this->assertTrue(
            $this->hasUniqueIndex(
                'newsletter_recipient_sources',
                ['newsletter_id', 'source_type', 'reference_id']
            ),
            'Dieselbe Empfängerquelle darf an einem Newsletter nur einmal hängen.'
        );
    }

    /**
     * Je Person genau ein Kalender-Abo und ein Noten-Ordner-Token.
     *
     * Beide Dienste legen beim Erneuern die alte Zeile weg und eine neue an, und
     * genau eine Zeile je Person ist die Zusage, auf der sie beruhen: Ein
     * erneuertes Token sperrt jedes Gerät aus, auf dem noch das alte steht - das
     * ist der Weg, ein verlorenes Tablet loszuwerden. Gehalten hat diese Zusage
     * bis hierher allein der Code (`PersonalAccessTokenService`); zwei
     * gleichzeitige Erneuerungen konnten zwei Zeilen hinterlassen, und dann gelten
     * zwei Token parallel.
     *
     * Aufgefallen in Review-Lauf 120, entschieden in der Nacharbeit zu Lauf 121
     * (Antwort 3a). Die Spalte trug vorher nur einen gewöhnlichen Index, der allein
     * den Fremdschlüssel bedient hat.
     *
     * @param string $table
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('personalAccessTokenTableProvider')]
    public function testPersonalAccessTokensAreUniquePerUser(string $table): void
    {
        $this->assertTrue(
            $this->hasUniqueIndex($table, ['user_id']),
            $table . '.user_id braucht einen eindeutigen Index: je Person gibt es genau eine Zeile.'
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function personalAccessTokenTableProvider(): array
    {
        return [
            'Kalender-Abo' => ['calendar_subscription_tokens'],
            'Noten-Ordner' => ['webdav_access_tokens'],
        ];
    }

    public function testFinancesArePayableByDateWithoutFullScan(): void
    {
        $this->assertTrue(
            $this->hasIndexStartingWith('finances', 'payment_date'),
            'finances.payment_date trägt Kassabericht und Jahres-Kennzahlen und braucht einen Index.'
        );
    }

    /**
     * Ein Index deckt jede führende Teilmenge seiner Spalten mit ab. Steht
     * daneben noch ein eigener Index auf genau diesen führenden Spalten,
     * beantwortet er keine Abfrage mehr, die der längere nicht auch
     * beantwortet - er kostet nur bei jedem Schreibvorgang Pflege und Platz.
     *
     * Dreimal ist das Paar schon entstanden, ohne dass es jemandem auffiel:
     * 20260901120000 hat es für die drei Quellen-Tabellen aufgeräumt,
     * 20260914120000 für sub_voices.voice_group_id, 20260916120000 für
     * song_resources.song_id. Der Test zieht die Regel für das ganze Schema
     * nach, damit die vierte Wiederholung auffällt, bevor sie eingespielt wird.
     *
     * Eindeutige Indizes bleiben außen vor: sie tragen eine Zusicherung, die
     * ein längerer Index gerade nicht mitliefert.
     */
    public function testNoIndexIsAProperPrefixOfAnother(): void
    {
        $redundant = [];

        foreach ($this->tableNames() as $table) {
            $indexes = $this->indexColumns($table, false);
            $uniqueNames = array_keys($this->indexColumns($table, true));

            foreach ($indexes as $name => $columns) {
                if (in_array($name, $uniqueNames, true)) {
                    continue;
                }

                foreach ($indexes as $otherName => $otherColumns) {
                    if ($name === $otherName || count($otherColumns) <= count($columns)) {
                        continue;
                    }

                    if (array_slice($otherColumns, 0, count($columns)) === $columns) {
                        $redundant[] = sprintf(
                            '%s.%s (%s) wird von %s (%s) mitgedeckt',
                            $table,
                            $name,
                            implode(', ', $columns),
                            $otherName,
                            implode(', ', $otherColumns)
                        );
                        break;
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $redundant,
            "Überflüssige Indizes:\n" . implode("\n", $redundant)
        );
    }

    /**
     * @return list<string>
     */
    private function tableNames(): array
    {
        $rows = Capsule::connection()->select(
            'SELECT TABLE_NAME
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_TYPE = ?
             ORDER BY TABLE_NAME',
            ['BASE TABLE']
        );

        $tables = [];
        foreach ($rows as $row) {
            $tables[] = (string) ((array) $row)['TABLE_NAME'];
        }

        return $tables;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function foreignKeyFor(string $table, string $column): ?array
    {
        $row = Capsule::connection()->selectOne(
            'SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_NAME = ?
               AND REFERENCED_TABLE_NAME IS NOT NULL
             LIMIT 1',
            [$table, $column]
        );

        return $row === null ? null : (array) $row;
    }

    private function deleteRuleFor(string $constraint): string
    {
        $row = Capsule::connection()->selectOne(
            'SELECT DELETE_RULE
             FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE()
               AND CONSTRAINT_NAME = ?
             LIMIT 1',
            [$constraint]
        );

        return $row === null ? '' : (string) ((array) $row)['DELETE_RULE'];
    }

    /**
     * @param list<string> $columns
     */
    private function hasUniqueIndex(string $table, array $columns): bool
    {
        foreach ($this->indexColumns($table, true) as $indexed) {
            if ($indexed === $columns) {
                return true;
            }
        }

        return false;
    }

    private function hasIndexStartingWith(string $table, string $column): bool
    {
        foreach ($this->indexColumns($table, false) as $indexed) {
            if (($indexed[0] ?? null) === $column) {
                return true;
            }
        }

        return false;
    }

    /**
     * Spalten je Index, in Index-Reihenfolge.
     *
     * @return array<string, list<string>>
     */
    private function indexColumns(string $table, bool $uniqueOnly): array
    {
        $rows = Capsule::connection()->select(
            'SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
             ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$table]
        );

        $indexes = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            if ($uniqueOnly && (int) $row['NON_UNIQUE'] !== 0) {
                continue;
            }
            $indexes[(string) $row['INDEX_NAME']][] = (string) $row['COLUMN_NAME'];
        }

        return $indexes;
    }
}
