<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\Role;
use App\Queries\ProjectQuery;
use App\Queries\SponsoringQuery;
use App\Queries\UserQuery;
use App\Services\NameFormatterService;
use App\Services\VoiceGroupListRows;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Collection;
use App\Models\Project;
use App\Models\VoiceGroup;
use App\Models\VoiceGroupList;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Listenabfragen reichen ihre User-Modelle unverändert an die View-Schicht durch.
 * Sie dürfen deshalb nur die Spalten laden, die eine Liste wirklich braucht -
 * insbesondere nie den Passwort-Hash.
 */
class UserColumnExposureFeatureTest extends TestCase
{
    private int $projectId = 0;
    private int $sopranId = 0;
    private string $memberEmail = '';

    /** @var array<string, int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Bootstrap::getCapsule()?->connection()->beginTransaction();

        $this->sopranId = (int) VoiceGroup::where('name', 'Sopran')->firstOrFail()->id;

        $project = Project::create(['name' => 'Adventkonzert ' . bin2hex(random_bytes(4))]);
        $this->projectId = (int) $project->id;

        $people = [
            'mitglied' => ['Anna', 'Alt', 1, true, true],
            'ohneProjekt' => ['Berta', 'Bass', 1, false, true],
            'archiviert' => ['Clara', 'Chor', 0, false, false],
        ];

        // Eine Person mit Sponsoring-Recht: ohne sie liefert
        // SponsoringQuery::getAssignableUsers() keine Zeile zum Prüfen.
        $sponsoringRole = Role::create([
            'name' => 'Sponsoring ' . bin2hex(random_bytes(4)),
            'hierarchy_level' => 10,
            'can_create_own_sponsorships' => 1,
        ]);

        foreach ($people as $key => [$firstName, $lastName, $isActive, $inProject, $inVoiceGroup]) {
            $email = strtolower($key) . '_' . bin2hex(random_bytes(4)) . '@example.test';
            $user = User::create([
                'email' => $email,
                // Der Hash darf in keiner Listenabfrage auftauchen - genau das prüft die Klasse.
                'password' => '$2y$12$souldneverleavethequerylayer',
                'first_name' => $firstName,
                'last_name' => $lastName,
                'is_active' => $isActive,
            ]);
            $this->userIds[$key] = (int) $user->id;

            if ($key === 'mitglied') {
                $this->memberEmail = $email;
                $user->last_project_id = $this->projectId;
                $user->save();
                $user->roles()->attach($sponsoringRole->id);
            }

            if ($inProject) {
                Capsule::table('project_users')->insert([
                    'user_id' => $user->id,
                    'project_id' => $this->projectId,
                ]);
            }

            if ($inVoiceGroup) {
                Capsule::table('user_voice_groups')->insert([
                    'user_id' => $user->id,
                    'voice_group_id' => $this->sopranId,
                    'sub_voice_id' => null,
                ]);
            }
        }
    }

    protected function tearDown(): void
    {
        $connection = Bootstrap::getCapsule()?->connection();
        if ($connection !== null && $connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * @return array<string, Collection>
     */
    private function listResults(): array
    {
        $userQuery = new UserQuery(new NameFormatterService());
        $projectQuery = new ProjectQuery(new NameFormatterService());
        $sponsoringQuery = new SponsoringQuery(new NameFormatterService());

        return [
            'UserQuery::getActiveUsers' => $userQuery->getActiveUsers(),
            'UserQuery::getArchivedUsers' => $userQuery->getArchivedUsers(),
            // Die Mitgliederliste des stimmgruppen-beschränkten Rechts. Sie
            // kam nach diesem Wächter dazu und stand bis hierher nicht darin -
            // dieselbe Lücke, durch die vorher die Personenauswahl des
            // Sponsorings gefallen ist.
            'UserQuery::getUsersForVoiceGroups' => $userQuery->getUsersForVoiceGroups([$this->sopranId]),
            // Die Empfängervorschau des Newsletters. Sie stand als private
            // Methode im NewsletterController und reichte die ganze Zeile an
            // eine Auswahlliste von newsletters/edit.twig weiter - dieselbe
            // Lücke wie vorher bei der Personenauswahl des Sponsorings.
            'UserQuery::getUsersByIds' => $userQuery->getUsersByIds(array_values($this->userIds)),
            'ProjectQuery::getProjectMembers' => $projectQuery->getProjectMembers($this->projectId),
            'ProjectQuery::getUsersNotInProject' => $projectQuery->getUsersNotInProject($this->projectId),
            // Die Besetzung der Auswertungstabelle. Sie stand als
            // `User::where('is_active', 1)` im EvaluationController und erreichte
            // keine Vorlage - aber auch keinen Wächter.
            'ProjectQuery::getMembersWithAttendances'
                => $projectQuery->getMembersWithAttendances($this->projectId),
            'ProjectQuery::getUsersNotInProjectForVoiceGroups'
                => $projectQuery->getUsersNotInProjectForVoiceGroups($this->projectId, [$this->sopranId]),
            // Die Personenauswahl des Sponsorings. Sie stand als private Methode
            // in den Controllern und fiel damit durch diesen Wächter hindurch,
            // obwohl die Regel für sie genauso gilt.
            'SponsoringQuery::getAssignableUsers' => $sponsoringQuery->getAssignableUsers(),
            // Die Zeilen einer Stimmgruppen-Liste. Sie kommen nicht aus
            // src/Queries, sondern aus einem Dienst - und fielen damit durch
            // diesen Wächter hindurch, obwohl seine Regel wörtlich für sie
            // gilt: voice_group_lists/show.twig bekommt die User-Modelle
            // unverändert. Dieselbe Lücke wie vorher bei der Personenauswahl
            // des Sponsorings und der Empfängervorschau des Newsletters.
            'VoiceGroupListRows::members' => $this->voiceGroupListRowUsers(),
        ];
    }

    /**
     * Die Mitglieder-Modelle hinter den Zeilen einer Stimmgruppen-Liste.
     *
     * Der Dienst liefert `['user' => User, 'sub_voice_name' => ?string]` je Zeile;
     * geprüft wird das Modell darin.
     *
     * @return Collection<int, User>
     */
    private function voiceGroupListRowUsers(): Collection
    {
        $list = VoiceGroupList::create([
            'voice_group_id' => $this->sopranId,
            'title' => 'Spaltenprüfung ' . bin2hex(random_bytes(4)),
        ]);

        $rows = (new VoiceGroupListRows())->members($list);

        return new Collection(array_map(static fn (array $row): User => $row['user'], $rows));
    }

    public function testListQueriesNeverLoadThePasswordHash(): void
    {
        foreach ($this->listResults() as $label => $users) {
            $this->assertGreaterThan(0, $users->count(), $label . ' liefert keine Mitglieder zum Prüfen.');

            foreach ($users as $user) {
                $this->assertArrayNotHasKey(
                    'password',
                    $user->getAttributes(),
                    $label . ' lädt den Passwort-Hash in die View-Schicht.'
                );
            }
        }
    }

    public function testListQueriesStillProvideTheColumnsTheViewsNeed(): void
    {
        foreach ($this->listResults() as $label => $users) {
            foreach ($users as $user) {
                foreach (['id', 'email', 'first_name', 'last_name', 'is_active'] as $column) {
                    $this->assertArrayHasKey(
                        $column,
                        $user->getAttributes(),
                        $label . ' lädt die von den Listen benötigte Spalte ' . $column . ' nicht.'
                    );
                }
            }
        }
    }

    public function testListColumnsExcludeTheSensitiveOnes(): void
    {
        $this->assertNotContains('password', User::LIST_COLUMNS);
        $this->assertContains('id', User::LIST_COLUMNS, 'Ohne id lassen sich keine Relationen zuordnen.');
    }

    /**
     * Genau ein Lookup darf den Hash laden, und das ist der Login.
     */
    public function testOnlyTheLoginLookupStillLoadsThePasswordHash(): void
    {
        $userQuery = new UserQuery(new NameFormatterService());

        $byEmail = $userQuery->findByEmail($this->memberEmail);
        $this->assertNotNull($byEmail);
        $this->assertArrayHasKey(
            'password',
            $byEmail->getAttributes(),
            'findByEmail() ist der Login-Pfad und braucht den Hash weiterhin.'
        );
    }

    /**
     * Die Detailmasken laden seit der Antwort auf Lauf 74 jede Spalte außer dem
     * Hash. Der Test hielt vorher das Gegenteil fest - "Listen eng, Detailmasken
     * vollständig" war die bewusste Grenze, bis die Entscheidung fiel, sie eine
     * Spalte weiter zu ziehen.
     */
    public function testTheDetailLookupLoadsEveryColumnButThePasswordHash(): void
    {
        $userQuery = new UserQuery(new NameFormatterService());

        $user = $userQuery->findIncludingArchived($this->userIds['mitglied']);
        $this->assertNotNull($user);

        $attributes = $user->getAttributes();

        $this->assertArrayNotHasKey(
            'password',
            $attributes,
            'Die Detailmasken brauchen den Hash nicht - der Passwortwechsel holt '
                . 'sich seine Zeile selbst (ProfileController::updatePassword()).'
        );

        foreach (User::DETAIL_COLUMNS as $column) {
            $this->assertArrayHasKey(
                $column,
                $attributes,
                'Die Detailmasken zeigen und bearbeiten ' . $column . '.'
            );
        }
    }

    /**
     * Der Wächter über die Aufzählung selbst: DETAIL_COLUMNS plus `password`
     * müssen die Tabelle `users` genau abdecken.
     *
     * Ohne ihn wäre die Aufzählung eine Momentaufnahme. Eine Migration, die eine
     * Spalte ergänzt, läuft hier auf und verlangt eine Entscheidung - gehört die
     * neue Spalte in die Detailmasken oder nicht? - statt sie lautlos aus ihnen
     * herauszuhalten oder lautlos in sie hineinzutragen.
     */
    public function testDetailColumnsCoverTheWholeTable(): void
    {
        $rows = Capsule::connection()->select(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            ['users']
        );

        $inTable = array_map(static fn ($row): string => (string) $row->COLUMN_NAME, $rows);
        sort($inTable);

        $classified = [...User::DETAIL_COLUMNS, 'password'];
        sort($classified);

        $this->assertSame(
            $inTable,
            $classified,
            'users hat eine Spalte, die weder in User::DETAIL_COLUMNS steht noch '
                . 'der Passwort-Hash ist. Jede Spalte braucht eine Entscheidung.'
        );
    }

    /**
     * Die Gegenseite der Spaltenauswahl: Die Detailmasken laden bewusst jede
     * Spalte (findIncludingArchived(), siehe
     * testAuthenticationLookupsStillLoadThePasswordHash()). Die Grenze lautet
     * also "Listen eng, Detailmasken vollständig" - und damit steht der Hash
     * als Eigenschaft im Modell, das in die Vorlage geht.
     *
     * `$hidden` hält ihn nur aus `toArray()`/`toJson()` heraus. Ein `{{
     * user.password }}` läuft über `__get()` und gibt ihn aus, ohne dass
     * irgendein Wächter widerspricht. Heute schreibt das keine Vorlage; dieser
     * Test hält den Zustand fest, statt ihn dem Zufall zu überlassen.
     */
    public function testNoTemplateReadsThePasswordAttribute(): void
    {
        $forbidden = ['.password', "['password']", '["password"]'];
        $root = dirname(__DIR__, 2) . '/templates';
        $offenders = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'twig') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            foreach ($forbidden as $needle) {
                if (!str_contains($source, $needle)) {
                    continue;
                }
                $offenders[] = substr($file->getPathname(), strlen($root) + 1) . ': ' . $needle;
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'Der Passwort-Hash steckt in den Modellen der Detailmasken. Keine Vorlage '
                . 'darf ihn auslesen: ' . implode(', ', $offenders)
        );
    }

    public function testRelationsStillResolveOnTheReducedSelection(): void
    {
        $members = (new ProjectQuery(new NameFormatterService()))->getProjectMembers($this->projectId);

        $this->assertCount(1, $members);
        $this->assertSame($this->userIds['mitglied'], (int) $members->first()->id);
        $this->assertSame('Sopran', $members->first()->voiceGroups->first()->name);
    }

    /**
     * Der Wächter über die Aufzählung in listResults().
     *
     * Die Aufzählung oben nennt die geprüften Abfragen beim Namen, und genau das
     * war dreimal die Lücke: Die Personenauswahl des Sponsorings, die
     * Empfängervorschau des Newsletters und VoiceGroupListRows standen erst nicht
     * darin und luden bis dahin die ganze Zeile samt Passwort-Hash. Jedes Mal fiel
     * es erst in einem Review-Lauf auf, nicht in einem Testlauf.
     *
     * Dieselbe Begründung wie beim Wächter über DETAIL_COLUMNS weiter unten: Ohne
     * ihn wäre die Aufzählung eine Momentaufnahme. Wer eine Mitglieder-Abfrage
     * ergänzt, läuft hier auf und muss sie eintragen.
     *
     * Erkannt wird an zwei Merkmalen, weil eines allein jeweils eine Lücke lässt:
     * am Docblock `@return Collection<int, User>` - der sagt die Absicht - und
     * daran, dass der Rumpf überhaupt über `User::` lädt. Eine neue Methode ohne
     * Docblock fällt damit nicht durch, und eine, die ihre Mitglieder über eine
     * Beziehung statt über das Modell holt, ebenso wenig.
     */
    public function testEveryUserListQueryIsNamedInTheEnumeration(): void
    {
        $covered = array_keys($this->listResults());
        $missing = [];

        foreach (self::userListQueryMethods() as $method) {
            if (!in_array($method, $covered, true)) {
                $missing[] = $method;
            }
        }

        $this->assertSame(
            [],
            $missing,
            'Diese Abfragen reichen User-Modelle an die View-Schicht, stehen aber nicht '
                . 'in listResults() und werden damit von keinem Wächter geprüft: '
                . implode(', ', $missing)
        );
    }

    /**
     * Die Gegenrichtung: Die Aufzählung nennt keine Abfrage, die es nicht mehr gibt.
     *
     * Eine gestrichene Methode führt sonst zu einem Fehler, der nach einem kaputten
     * Test aussieht statt nach einer erledigten Aufräumarbeit. Dienste außerhalb von
     * src/Queries bleiben außen vor - VoiceGroupListRows steht bewusst mit in der
     * Aufzählung.
     *
     * @return void
     */
    public function testTheEnumerationNamesNoQueryThatIsGone(): void
    {
        $known = self::userListQueryMethods();
        $stale = [];

        foreach (array_keys($this->listResults()) as $label) {
            if (
                !str_starts_with($label, 'UserQuery::')
                && !str_starts_with($label, 'ProjectQuery::')
                && !str_starts_with($label, 'SponsoringQuery::')
            ) {
                continue;
            }
            if (!in_array($label, $known, true)) {
                $stale[] = $label;
            }
        }

        $this->assertSame(
            [],
            $stale,
            'listResults() nennt Abfragen, die keine Mitgliederliste mehr liefern: '
                . implode(', ', $stale)
        );
    }

    /**
     * Alle öffentlichen Methoden in src/Queries, die eine Sammlung von
     * User-Modellen liefern, als `Klasse::methode`.
     *
     * @return list<string>
     */
    private static function userListQueryMethods(): array
    {
        $found = [];

        foreach (glob(dirname(__DIR__, 2) . '/src/Queries/*.php') ?: [] as $file) {
            $class = 'App\\Queries\\' . basename($file, '.php');
            if (!class_exists($class)) {
                continue;
            }

            $reflection = new \ReflectionClass($class);
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class || $method->isStatic()) {
                    continue;
                }

                $returnType = $method->getReturnType();
                if (!$returnType instanceof \ReflectionNamedType) {
                    continue;
                }
                if (!str_ends_with($returnType->getName(), '\\Collection')) {
                    continue;
                }

                if (!self::returnsUsers($method)) {
                    continue;
                }

                $found[] = $reflection->getShortName() . '::' . $method->getName();
            }
        }

        sort($found);

        return $found;
    }

    /**
     * Ob diese Methode Mitglieder liefert - am Docblock oder am Rumpf erkannt.
     */
    private static function returnsUsers(\ReflectionMethod $method): bool
    {
        $doc = (string) $method->getDocComment();
        if (preg_match('/@return\\s+\\\\?(?:[A-Za-z\\\\]+\\\\)?Collection<[^,>]+,\\s*\\\\?(?:App\\\\Models\\\\)?User>/', $doc) === 1) {
            return true;
        }

        $file = (string) $method->getFileName();
        $lines = file($file) ?: [];
        $body = implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));

        return str_contains($body, 'User::');
    }
}
