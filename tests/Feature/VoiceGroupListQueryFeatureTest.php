<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Project;
use App\Models\VoiceGroup;
use App\Models\VoiceGroupList;
use App\Queries\VoiceGroupListQuery;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Die Abfragen der Stimmgruppenlisten stehen in der Abfrageschicht.
 *
 * Die Übersicht zeigt nur Listen der eigenen Stimmgruppen, nach Titel sortiert; ein
 * leerer Kreis von Stimmgruppen ergibt ohne Abfrage eine leere Antwort.
 */
final class VoiceGroupListQueryFeatureTest extends TestCase
{
    use VoiceGroupListFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testListsAreSortedByTitleAndScopedToTheGroups(): void
    {
        $suffix = bin2hex(random_bytes(3));
        $own = VoiceGroup::create(['name' => 'Eigene ' . $suffix]);
        $foreign = VoiceGroup::create(['name' => 'Fremde ' . $suffix]);
        VoiceGroupList::create(['voice_group_id' => $own->id, 'title' => 'Beta']);
        VoiceGroupList::create(['voice_group_id' => $own->id, 'title' => 'Alpha']);
        VoiceGroupList::create(['voice_group_id' => $foreign->id, 'title' => 'Fremd']);

        $lists = (new VoiceGroupListQuery())->listsForVoiceGroups([(int) $own->id]);

        self::assertSame(['Alpha', 'Beta'], $lists->pluck('title')->all());
    }

    public function testNoGroupsMeansNoLists(): void
    {
        self::assertCount(0, (new VoiceGroupListQuery())->listsForVoiceGroups([]));
        self::assertSame([], (new VoiceGroupListQuery())->voiceGroupsByName([]));
    }

    public function testVoiceGroupsAreKeyedByName(): void
    {
        $group = VoiceGroup::create(['name' => 'Schlüssel ' . bin2hex(random_bytes(3))]);

        $byName = (new VoiceGroupListQuery())->voiceGroupsByName([(int) $group->id]);

        self::assertSame([$group->name], array_keys($byName));
    }

    /**
     * Die Projektauswahl einer Liste steht in derselben Reihenfolge wie jede andere
     * Projektliste - zuletzt gestartet oben, bei gleichem Datum nach Name. Geprüft
     * wird gegen Project::scopeChronological() selbst: Schreibt die Abfrage die
     * Reihenfolge ab, statt den Scope zu rufen, laufen die beiden auseinander, sobald
     * eine Seite geändert wird.
     */
    public function testTheProjectChoiceFollowsTheSharedProjectOrder(): void
    {
        $group = $this->makeVoiceGroup();
        $member = $this->makeMember($group);

        $early = $this->makeProject([$member]);
        $early->update(['name' => 'B-Projekt', 'start_date' => '2027-01-01']);
        $late = $this->makeProject([$member]);
        $late->update(['name' => 'A-Projekt', 'start_date' => '2027-09-01']);
        $sameDay = $this->makeProject([$member]);
        $sameDay->update(['name' => 'A-Projekt zuerst', 'start_date' => '2027-09-01']);

        $ids = [(int) $early->id, (int) $late->id, (int) $sameDay->id];

        $actual = (new VoiceGroupListQuery())->allowedProjects([(int) $group->id])
            ->pluck('id')
            ->map(static fn($id): int => (int) $id)
            ->filter(static fn(int $id): bool => in_array($id, $ids, true))
            ->values()
            ->all();
        $expected = Project::query()->whereIn('projects.id', $ids)->chronological()
            ->pluck('id')
            ->map(static fn($id): int => (int) $id)
            ->all();

        self::assertSame($expected, $actual);
    }

    /**
     * Das bisherige Projekt einer Liste bleibt wählbar, auch wenn kein Mitglied der
     * Stimmgruppe mehr darin mitwirkt - sonst verlöre eine Bearbeitung den Bezug.
     */
    public function testTheCurrentProjectStaysSelectableWithoutAnyMemberLeft(): void
    {
        $group = $this->makeVoiceGroup();
        $this->makeMember($group);
        $foreign = $this->makeProject();

        $withoutIt = (new VoiceGroupListQuery())->allowedProjects([(int) $group->id])
            ->pluck('id')
            ->map(static fn($id): int => (int) $id)
            ->all();
        $withIt = (new VoiceGroupListQuery())->allowedProjects([(int) $group->id], (int) $foreign->id)
            ->pluck('id')
            ->map(static fn($id): int => (int) $id)
            ->all();

        self::assertNotContains((int) $foreign->id, $withoutIt);
        self::assertContains((int) $foreign->id, $withIt);
    }

    /**
     * Ohne eigene Stimmgruppe bleibt das bisherige Projekt der Liste wählbar.
     *
     * Die Methode verspricht im Kopf, das bisherige Projekt mitzuliefern, "damit eine
     * Bearbeitung es nicht verliert" - der Kurzschluss auf die leere Stimmgruppenliste
     * hielt dieses Versprechen nicht und gab auch dann nichts zurück, wenn ein Projekt
     * benannt war. Keine der drei Aufrufstellen trifft das heute, aber eine Zusicherung,
     * die nur deshalb hält, weil niemand die Methode direkt aufruft, ist keine -
     * derselbe Grund wie in ProjectQuery::getAccessibleProjects().
     */
    public function testTheCurrentProjectSurvivesAnEmptyVoiceGroupList(): void
    {
        $project = $this->makeProject();

        $query = new VoiceGroupListQuery();

        self::assertCount(0, $query->allowedProjects([]));
        self::assertSame(
            [(int) $project->id],
            $query->allowedProjects([], (int) $project->id)
                ->pluck('id')
                ->map(static fn($id): int => (int) $id)
                ->all()
        );
    }

    /**
     * Gezählt wird die Mitwirkung aktiver Mitglieder. Ein Projekt, in dem von
     * dieser Stimmgruppe nur ein archiviertes Mitglied steht, ist nicht wählbar.
     *
     * Die Zeilen einer Liste sind die aktiven Mitglieder der Stimmgruppe -
     * VoiceGroupListRows::members() filtert auf `users.is_active = 1`. Zählte die
     * Auswahl archivierte mit, bot sie ein Projekt an, dessen Liste danach leer
     * bleibt: Das Formular verspricht "nur die Projektmitglieder der Stimmgruppe"
     * und liefert niemanden. Dieselbe Lage wie bei SponsoringQuery, wo Angebot und
     * Gegenprobe aus einer Quelle kommen müssen - hier sind es Angebot und
     * Zeilenaufbau.
     *
     * Die zweite Hälfte des Tests hält die Gegenrichtung fest: Ein Projekt, in
     * dem neben dem archivierten noch ein aktives Mitglied steht, bleibt wählbar.
     * Ohne sie wäre auch ein Filter grün, der zu viel wegnimmt.
     */
    public function testOnlyActiveMembersMakeAProjectSelectable(): void
    {
        $group = $this->makeVoiceGroup();
        $archived = $this->makeMember($group, null, false);
        $active = $this->makeMember($group);

        $archivedOnly = $this->makeProject([$archived]);
        $mixed = $this->makeProject([$archived, $active]);

        $allowed = (new VoiceGroupListQuery())->allowedProjects([(int) $group->id])
            ->pluck('id')
            ->map(static fn($id): int => (int) $id)
            ->all();

        self::assertNotContains((int) $archivedOnly->id, $allowed);
        self::assertContains((int) $mixed->id, $allowed);
    }

    /**
     * Die Aufteilung nach Stimmgruppe sagt dasselbe wie die Auswahl, gegen die beim
     * Speichern geprüft wird.
     *
     * Der Dialog "Neue Liste" bietet die Projekte aller zugänglichen Stimmgruppen an
     * und engt sein Projektfeld auf die gewählte Gruppe ein; geprüft wird beim
     * Speichern mit allowedProjects([$gruppe]). Angebot und Gegenprobe sind damit zwei
     * Formulierungen derselben Frage - genau die Lage, die
     * SponsoringResponsibilityFeatureTest::testBothFormsOfTheSponsoringAccessRuleAgree()
     * für das Sponsoring zusammenhält. Hier hält sie dieser Test: Jede Gruppe bekommt
     * aus der Aufteilung genau die Projekte, die ihre eigene Abfrage auch liefert, in
     * derselben Reihenfolge.
     */
    public function testTheSplitByVoiceGroupAgreesWithTheCheckedChoice(): void
    {
        $sopran = $this->makeVoiceGroup('Sopran');
        $bass = $this->makeVoiceGroup('Bass');
        $sopranMember = $this->makeMember($sopran);
        $bassMember = $this->makeMember($bass);
        $archivedSopran = $this->makeMember($sopran, null, false);

        $sopranOnly = $this->makeProject([$sopranMember]);
        $bassOnly = $this->makeProject([$bassMember]);
        $both = $this->makeProject([$sopranMember, $bassMember]);
        $archivedOnly = $this->makeProject([$archivedSopran]);

        $groupIds = [(int) $sopran->id, (int) $bass->id];
        $query = new VoiceGroupListQuery();

        $union = $query->allowedProjects($groupIds)
            ->pluck('id')
            ->map(static fn($id): int => (int) $id)
            ->all();
        $byProject = $query->voiceGroupIdsByProject($groupIds);

        self::assertNotContains((int) $archivedOnly->id, $union);
        self::assertArrayNotHasKey((int) $archivedOnly->id, $byProject);

        foreach ($groupIds as $groupId) {
            $offered = array_values(array_filter(
                $union,
                static fn(int $projectId): bool => in_array($groupId, $byProject[$projectId] ?? [], true)
            ));
            $checked = $query->allowedProjects([$groupId])
                ->pluck('id')
                ->map(static fn($id): int => (int) $id)
                ->all();

            self::assertSame($checked, $offered, 'Angebot und Gegenprobe der Gruppe ' . $groupId);
        }

        self::assertSame([(int) $sopran->id], $byProject[(int) $sopranOnly->id]);
        self::assertSame([(int) $bass->id], $byProject[(int) $bassOnly->id]);
        self::assertSame($groupIds, $byProject[(int) $both->id]);
    }

    /**
     * Ohne Stimmgruppen gibt es nichts aufzuteilen - und keine Abfrage.
     */
    public function testNoGroupsMeansNoSplit(): void
    {
        self::assertSame([], (new VoiceGroupListQuery())->voiceGroupIdsByProject([]));
    }

    /**
     * Die Stimmgruppen je Projekt stehen aufsteigend und nicht in der Laune des
     * Treibers: Die Vorlage schreibt sie in ein data-Attribut, und ein Test, der
     * sich auf die Reihenfolge der Datenbank verlässt, ist nur zufällig grün.
     */
    public function testTheVoiceGroupsOfAProjectComeSortedAndWithoutDuplicates(): void
    {
        $first = $this->makeVoiceGroup('Erste');
        $second = $this->makeVoiceGroup('Zweite');
        // Zwei Mitglieder derselben Gruppe im selben Projekt: Die Gruppe darf trotzdem
        // nur einmal dastehen.
        $project = $this->makeProject([
            $this->makeMember($second),
            $this->makeMember($second),
            $this->makeMember($first),
        ]);

        $byProject = (new VoiceGroupListQuery())
            ->voiceGroupIdsByProject([(int) $second->id, (int) $first->id]);

        self::assertSame([(int) $first->id, (int) $second->id], $byProject[(int) $project->id]);
    }

    /**
     * Die beiden Bedingungen - Mitwirkung einer der Stimmgruppen ODER das bisherige
     * Projekt - stehen in einer Klammer.
     *
     * Ungeklammert hing das ODER an der Spitze der UND-Kette. Dass das bisher nichts
     * kaputt machte, lag allein daran, dass Project::scopeChronological() nur sortiert:
     * Sobald dort oder an der Aufrufkette eine Bedingung dazukommt, bricht das ODER aus
     * und jedes Projekt wird wählbar - genau der Fall, den
     * ProjectQuery::findCurrentProjectId() mit "Die Klammer ist tragend" festhält.
     * Geprüft wird deshalb die Form der Abfrage selbst: Ein Verhaltenstest zeigt den
     * Ausbruch erst, wenn die zweite Bedingung schon eingebaut ist.
     */
    public function testBothConditionsStayInsideOneGroup(): void
    {
        $group = $this->makeVoiceGroup();
        $project = $this->makeProject();

        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        (new VoiceGroupListQuery())->allowedProjects([(int) $group->id], (int) $project->id);
        $connection->disableQueryLog();

        $log = $connection->getQueryLog();
        $sql = (string) (end($log)['query'] ?? '');

        self::assertMatchesRegularExpression(
            '/where \\(exists \\(.+\\) or `projects`\\.`id` = \\?\\)/is',
            $sql
        );
    }
}
