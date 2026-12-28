<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Program;
use App\Models\Project;
use App\Models\ProjectSongAssignment;
use App\Models\Song;
use App\Services\DevSeedService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Unit\Bootstrap;

/**
 * Der Dev-Seed legt am Abendkonzert des neuesten Projekts ein Programm mit
 * Gastchor an: Projektlieder, zwei Lieder des Gastchors, ein gemeinsames Lied,
 * Rede, Pause und ein Umbau ohne Häkchen. Ein ganzer Seed-Lauf gehört nicht in
 * die Suite; die beiden beteiligten Schritte laufen hier einzeln.
 *
 * Anlass: Zwischen den Saisonen legt der Seed ein siebtes Projekt an. Es bekam
 * nur zwei Lieder, und das Programm fehlte ohne jede Meldung.
 */
final class ProgramSeedFeatureTest extends TestCase
{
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

    public function testEveryProjectGetsEnoughSongsAndTheLatestConcertAProgram(): void
    {
        $songs = $this->createSongs(8);
        $projects = $this->createProjects(9);
        $service = $this->seedService();

        $this->call($service, 'seedProjectSongAssignments', $songs, $projects);

        foreach ($projects as $index => $project) {
            $count = ProjectSongAssignment::query()->where('project_id', $project->id)->count();
            $this->assertGreaterThanOrEqual(3, $count, 'Projekt an Stelle ' . $index);
        }

        $latest = $projects[8];
        $concert = $this->createConcert();
        $this->call($service, 'seedPrograms', [(int) $latest->id => [$concert]]);

        $program = Program::query()->where('event_id', $concert->id)->first();
        $this->assertNotNull($program);
        $this->assertSame((int) $latest->id, (int) $program->project_id);
        $this->assertSame([], $this->warnings($service));
    }

    public function testAMissingProgramIsReportedAsAWarning(): void
    {
        $project = $this->createProjects(1)[0];
        $service = $this->seedService();

        $this->call($service, 'seedPrograms', [(int) $project->id => [$this->createConcert()]]);

        $this->assertCount(1, $this->warnings($service));
    }

    public function testTheSeedPlansAConcertWithAGuestChoir(): void
    {
        $seed = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Services/DevSeedService.php');

        $this->assertStringContainsString('$this->seedPrograms($projectEvents);', $seed);
        $this->assertStringContainsString("'Gastchor Vokalwerk'", $seed);
        $this->assertStringContainsString("'beide Chöre'", $seed);
        $this->assertSame(2, substr_count($seed, "'type' => ProgramItem::TYPE_EXTERNAL_SONG"));
        $this->assertMatchesRegularExpression(
            "/'type' => ProgramItem::TYPE_CHANGEOVER,[^\\]]*'show_in_booklet' => false/s",
            $seed
        );
        $this->assertStringContainsString("'duration_seconds' => 1200", $seed);
        foreach (['programs', 'program_items'] as $counter) {
            $this->assertStringContainsString("'" . $counter . "' => 0", $seed, $counter);
        }
    }

    public function testProgramManagersAreTheSameAsPollManagers(): void
    {
        $method = (new ReflectionClass(DevSeedService::class))->getMethod('roleDefinitions');
        $service = (new ReflectionClass(DevSeedService::class))->newInstanceWithoutConstructor();

        foreach ($method->invoke($service) as $definition) {
            $this->assertArrayHasKey('can_manage_programs', $definition, $definition['name']);
            $this->assertSame($definition['can_manage_polls'], $definition['can_manage_programs'], $definition['name']);
        }
    }

    /** @return list<Song> */
    private function createSongs(int $count): array
    {
        $songs = [];
        for ($i = 0; $i < $count; $i++) {
            $songs[] = Song::create(['title' => 'Lied ' . $i . ' ' . bin2hex(random_bytes(4))]);
        }

        return $songs;
    }

    /** @return list<Project> */
    private function createProjects(int $count): array
    {
        $projects = [];
        for ($i = 0; $i < $count; $i++) {
            $projects[] = Project::create(['name' => 'Projekt ' . $i . ' ' . bin2hex(random_bytes(4))]);
        }

        return $projects;
    }

    private function createConcert(): Event
    {
        return Event::create([
            'title' => 'Auftritt Abendkonzert - Test',
            'starts_at' => '2027-01-26 19:00:00',
            'ends_at' => '2027-01-26 21:00:00',
        ]);
    }

    private function seedService(): DevSeedService
    {
        $class = new ReflectionClass(DevSeedService::class);
        $service = $class->newInstanceWithoutConstructor();
        $class->getProperty('report')->setValue($service, [
            'counts' => ['project_song_assignments' => 0, 'programs' => 0, 'program_items' => 0],
            'warnings' => [],
        ]);

        return $service;
    }

    private function call(DevSeedService $service, string $method, mixed ...$arguments): void
    {
        (new ReflectionClass($service))->getMethod($method)->invoke($service, ...$arguments);
    }

    /** @return list<string> */
    private function warnings(DevSeedService $service): array
    {
        return (new ReflectionClass($service))->getProperty('report')->getValue($service)['warnings'];
    }
}
