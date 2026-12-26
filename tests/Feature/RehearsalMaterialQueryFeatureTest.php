<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Song;
use App\Models\User;
use App\Queries\RehearsalMaterialQuery;
use App\Util\PasswordHasher;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Das Probenmaterial einer Person: die Abfrage hinter der Download-Seite und hinter
 * der Dateiliste von "Offline üben".
 *
 * Geprüft wurde sie bis hierher nur über ihren Quelltext
 * (DownloadFeatureTest::testRehearsalMaterialLoadsSongLinkResources). Dass sie
 * genau die eigenen Projekte liefert, jedes einmal, und in derselben Reihenfolge
 * wie jede andere Projektliste, stand damit in keinem Test - obwohl beide
 * Aufrufer dasselbe Ergebnis zeigen müssen und der eine davon es an ein Gerät
 * ausliefert.
 */
final class RehearsalMaterialQueryFeatureTest extends TestCase
{
    private int $ownProjectId = 0;

    private int $olderOwnProjectId = 0;

    private int $foreignProjectId = 0;

    private int $userId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Bootstrap::getCapsule()?->connection()->beginTransaction();

        // Zufälliges Namensfragment: die Testdatenbank trägt bereits Projekte, die
        // Zusicherungen filtern deshalb auf genau diese drei.
        $suffix = bin2hex(random_bytes(4));

        $this->ownProjectId = (int) Project::create([
            'name' => 'Adventkonzert ' . $suffix,
            'start_date' => '2026-11-01',
        ])->id;
        $this->olderOwnProjectId = (int) Project::create([
            'name' => 'Frühjahrskonzert ' . $suffix,
            'start_date' => '2026-03-01',
        ])->id;
        $this->foreignProjectId = (int) Project::create([
            'name' => 'Zwischenkonzert ' . $suffix,
            'start_date' => '2026-12-01',
        ])->id;

        $user = User::create([
            'email' => 'material_' . $suffix . '@example.test',
            'password' => PasswordHasher::hash('secret'),
            'first_name' => 'Rita',
            'last_name' => 'Reiter',
            'is_active' => 1,
        ]);
        $this->userId = (int) $user->id;

        foreach ([$this->ownProjectId, $this->olderOwnProjectId] as $projectId) {
            Capsule::table('project_users')->insert([
                'user_id' => $this->userId,
                'project_id' => $projectId,
            ]);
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
     * Reduziert das Ergebnis auf die hier angelegten Projekte, damit Bestandsdaten
     * der Testdatenbank die Zusicherungen nicht verfälschen. Die Reihenfolge bleibt
     * dabei erhalten.
     *
     * @return list<int>
     */
    private function knownProjectIdsIn(Collection $projects): array
    {
        $known = [$this->ownProjectId, $this->olderOwnProjectId, $this->foreignProjectId];

        return array_values(array_filter(
            array_map(static fn ($project): int => (int) $project->id, $projects->all()),
            static fn (int $id): bool => in_array($id, $known, true)
        ));
    }

    public function testMemberGetsOnlyTheirOwnProjects(): void
    {
        $projects = (new RehearsalMaterialQuery())->projectsForUser($this->userId);

        $ids = $this->knownProjectIdsIn($projects);
        sort($ids);

        $expected = [$this->ownProjectId, $this->olderOwnProjectId];
        sort($expected);

        $this->assertSame(
            $expected,
            $ids,
            'Das Probenmaterial zeigt allein die Projekte, in denen die Person mitsingt.'
        );
    }

    /**
     * Die Reihenfolge kommt aus Project::scopeChronological() und muss dieselbe sein
     * wie in jeder anderen Projektliste: Die Download-Seite teilt das Ergebnis in
     * "laufend" und "vorbei" und zeigt beide Hälften in dieser Reihenfolge.
     */
    public function testOrderFollowsTheSharedProjectOrder(): void
    {
        $projects = (new RehearsalMaterialQuery())->projectsForUser($this->userId);

        $this->assertSame(
            [$this->ownProjectId, $this->olderOwnProjectId],
            $this->knownProjectIdsIn($projects),
            'Das zuletzt gestartete Projekt steht oben, wie in jeder Projektliste.'
        );
    }

    /**
     * Die Zuordnung läuft über einen JOIN auf project_users. Dass dabei kein Projekt
     * doppelt herauskommt, hängt allein am Primärschlüssel (project_id, user_id) -
     * dieselbe Zusicherung wie bei
     * AccessibleProjectsFeatureTest::testEveryProjectAppearsExactlyOnce(), wo das
     * `distinct()` aus demselben Grund entfallen ist. Fällt der Schlüssel jemals,
     * fällt dieser Test.
     */
    public function testEveryProjectAppearsExactlyOnce(): void
    {
        $ids = $this->knownProjectIdsIn((new RehearsalMaterialQuery())->projectsForUser($this->userId));

        $this->assertSame(
            array_values(array_unique($ids)),
            $ids,
            'Der JOIN auf project_users darf kein Projekt mehrfach liefern.'
        );
    }

    /**
     * Ein Lied, das in beiden eigenen Projekten steht, vervielfacht die Projektzeile
     * nicht: Die Lieder kommen als vorgeladene Beziehung, nicht über denselben JOIN.
     */
    public function testASongInTwoProjectsDoesNotDuplicateTheProject(): void
    {
        $song = Song::create(['title' => 'Stille Nacht ' . bin2hex(random_bytes(4))]);
        Project::findOrFail($this->ownProjectId)->assignedSongs()->attach($song->id);
        Project::findOrFail($this->olderOwnProjectId)->assignedSongs()->attach($song->id);

        $projects = (new RehearsalMaterialQuery())->projectsForUser($this->userId);

        $this->assertSame(
            [$this->ownProjectId, $this->olderOwnProjectId],
            $this->knownProjectIdsIn($projects),
            'Ein gemeinsames Lied darf die Projektliste nicht verlängern.'
        );

        foreach ($projects as $project) {
            $this->assertTrue(
                $project->relationLoaded('assignedSongs'),
                'Die Lieder kommen vorgeladen mit, sonst fragt die Seite je Projekt nach.'
            );
        }
    }

    /**
     * Ohne Sitzungskennung bleibt die Liste leer. OfflineController::manifest()
     * reicht die Kennung aus der Sitzung ungeprüft weiter; eine 0 darf dort nicht
     * fremdes Material ergeben.
     */
    public function testUnknownUserGetsNothing(): void
    {
        $this->assertCount(
            0,
            (new RehearsalMaterialQuery())->projectsForUser(0),
            'Ohne Kennung ist die leere Liste die sichere Richtung.'
        );
    }

    /**
     * Die Stimmgruppen-Namen für RehearsalFileGroups::build() kommen in
     * Anzeigereihenfolge (`voice_groups.id`) - die Gliederung der Dateien hängt
     * daran.
     */
    public function testVoiceGroupNamesComeInDisplayOrder(): void
    {
        $names = (new RehearsalMaterialQuery())->voiceGroupNames();

        $expected = Capsule::table('voice_groups')->orderBy('id')->pluck('name')->all();

        $this->assertSame(
            array_map(static fn ($name): string => (string) $name, $expected),
            $names
        );
    }
}
