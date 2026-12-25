<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\DownloadController;
use App\Controllers\OfflineController;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\Song;
use App\Models\User;
use App\Util\PasswordHasher;
use DI\Container;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Die Dateiliste für "Offline üben" zeigt genau das Probenmaterial der angemeldeten Person.
 *
 * Was sie nennt, legt das Gerät dauerhaft ab. Ein fremdes Projekt in dieser Liste wäre
 * deshalb schlimmer als eines auf der Seite, und eine abweichende Gliederung führte dazu,
 * dass dasselbe Lied mit und ohne Netz verschieden aussieht.
 */
final class OfflineManifestFeatureTest extends TestCase
{
    use TestHttpHelpers;

    private Container $container;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();

        $builder = new ContainerBuilder();
        (require dirname(__DIR__, 2) . '/src/Settings.php')($builder);
        (require dirname(__DIR__, 2) . '/src/Dependencies.php')($builder);
        $this->container = $builder->build();
        // Die Twig-Factory startet die Session und leert dabei $_SESSION.
        $this->container->get(Twig::class);

        Capsule::connection()->beginTransaction();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        $_SESSION = [];
        parent::tearDown();
    }

    private function makeUser(): User
    {
        return User::create([
            'first_name' => 'Offline',
            'last_name' => 'Probe',
            'email' => 'offline.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('test123'),
            'is_active' => 1,
        ]);
    }

    private function makeSong(Project $project, string $title): Song
    {
        $song = Song::create(['title' => $title, 'composer' => 'W. A. Mozart']);
        $project->assignedSongs()->attach($song->id, ['created_at' => date('Y-m-d H:i:s')]);

        return $song;
    }

    private function makeFile(Song $song, string $name, string $mime): Attachment
    {
        return Attachment::create([
            'entity_type' => 'song',
            'entity_id' => $song->id,
            'filename' => bin2hex(random_bytes(8)) . '_' . $name,
            'original_name' => $name,
            'mime_type' => $mime,
            'file_size' => strlen($name),
            'file_content' => $name,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function manifestFor(User $user): array
    {
        $_SESSION['user_id'] = (int) $user->id;
        $response = $this->container->get(OfflineController::class)
            ->manifest($this->makeRequest('GET', '/downloads/offline-manifest'), $this->makeResponse());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));

        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $manifest
     * @return list<array<string, mixed>>
     */
    private function filesOf(array $manifest): array
    {
        $files = [];
        foreach ($manifest['projects'] as $project) {
            foreach ($project['songs'] as $song) {
                foreach ($song['groups'] as $group) {
                    array_push($files, ...$group['files']);
                }
            }
        }

        return $files;
    }

    public function testManifestListsOnlyOwnProjects(): void
    {
        $user = $this->makeUser();
        $own = Project::create(['name' => 'Eigenes Projekt']);
        $own->users()->attach($user->id);
        $ownFile = $this->makeFile($this->makeSong($own, 'Eigenes Lied'), 'eigen.pdf', 'application/pdf');

        $foreign = Project::create(['name' => 'Fremdes Projekt']);
        $foreign->users()->attach($this->makeUser()->id);
        $this->makeFile($this->makeSong($foreign, 'Fremdes Lied'), 'fremd.pdf', 'application/pdf');

        $manifest = $this->manifestFor($user);

        $this->assertSame((int) $user->id, $manifest['user_id']);
        $this->assertContains('/offline', $manifest['shell']['urls']);
        $this->assertNotSame('', $manifest['shell']['version']);
        $this->assertSame([(int) $own->id], array_column($manifest['projects'], 'id'));
        $this->assertSame([(int) $ownFile->id], array_column($this->filesOf($manifest), 'id'));
    }

    public function testManifestGroupsAndLabelsMatchTheDownloadsPage(): void
    {
        $user = $this->makeUser();
        $project = Project::create(['name' => 'Sommerkonzert']);
        $project->users()->attach($user->id);
        $song = $this->makeSong($project, 'Ave verum');
        foreach (['Bass', 'Sopran', 'Tutti'] as $voice) {
            $this->makeFile($song, 'Ave_verum_' . $voice . '.mp3', 'audio/mpeg');
        }
        $sheet = $this->makeFile($song, 'Ave_verum_Partitur.pdf', 'application/pdf');

        $manifest = $this->manifestFor($user);
        $songEntry = $manifest['projects'][0]['songs'][0];
        $this->assertSame('Ave verum', $songEntry['title']);
        $this->assertSame('Komponist: W. A. Mozart', $songEntry['credits']);
        $this->assertSame(['sheet', 'audio'], array_column($songEntry['groups'], 'kind'));
        $this->assertSame([
            'id' => (int) $sheet->id,
            'label' => 'Partitur',
            'name' => 'Ave_verum_Partitur.pdf',
            'mime' => 'application/pdf',
            'size' => strlen('Ave_verum_Partitur.pdf'),
            'previewable' => true,
        ], $songEntry['groups'][0]['files'][0]);

        $html = (string) $this->container->get(DownloadController::class)
            ->index($this->makeRequest('GET', '/downloads'), $this->makeResponse())
            ->getBody();
        preg_match_all('/class="downloads-file__name"[^>]*>([^<]*)</', $html, $labels);
        preg_match_all('~href="/attachments/(\d+)/download"~', $html, $ids);

        $files = $this->filesOf($manifest);
        $this->assertSame($labels[1], array_column($files, 'label'));
        $this->assertSame(array_map(intval(...), $ids[1]), array_column($files, 'id'));
    }

    public function testManifestMarksUnservableTypesAsNotPreviewable(): void
    {
        $user = $this->makeUser();
        $project = Project::create(['name' => 'Typen']);
        $project->users()->attach($user->id);
        $song = $this->makeSong($project, 'Lied');
        $this->makeFile($song, 'a.pdf', 'application/pdf');
        $this->makeFile($song, 'b.zip', 'application/zip');

        $files = $this->filesOf($this->manifestFor($user));

        $this->assertSame(
            ['a.pdf' => true, 'b.zip' => false],
            array_column($files, 'previewable', 'name')
        );
    }

    public function testManifestRequiresLogin(): void
    {
        AppFactory::setContainer($this->container);
        $app = AppFactory::create();
        (require dirname(__DIR__, 2) . '/src/Routes.php')($app);

        $response = $app->handle($this->makeRequest('GET', '/downloads/offline-manifest'));

        $this->assertContains($response->getStatusCode(), [302, 401]);
        $this->assertStringNotContainsString('projects', (string) $response->getBody());
    }
}
