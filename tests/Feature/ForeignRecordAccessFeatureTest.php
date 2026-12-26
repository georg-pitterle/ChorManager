<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\RoleMiddleware;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Event;
use App\Models\FileFolderShare;
use App\Models\FilePublicLink;
use App\Models\FileVersion;
use App\Models\Newsletter;
use App\Models\NewsletterArchive;
use App\Models\Role;
use App\Models\Sponsor;
use App\Models\SponsoringContact;
use App\Models\Sponsorship;
use App\Models\SponsorshipDeliverable;
use App\Models\StoredFile;
use App\Models\Task;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VoiceGroupList;
use App\Models\VoiceGroupListColumn;
use App\Services\Audience\AudienceFilterService;
use App\Services\Files\FileAccessService;
use App\Services\Files\FileService;
use App\Services\Files\FileStorage;
use App\Services\Office\OfficeDiscovery;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\App;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\Support\TestContainer;

/**
 * Niemand kommt an einen fremden Datensatz, indem er dessen Nummer in die Adresse schreibt.
 *
 * RouteAccessFeatureTest prüft, welches Recht eine Route verlangt. Rund achtzig Routen
 * verlangen keines, weil erst der Controller am Datensatz entscheidet: eigene Aufgabe,
 * freigegebener Ordner, Termin der eigenen Zielgruppe. Vergisst er das, ist die Route offen,
 * und kein Test merkt es.
 *
 * Hier läuft jede Route, die bis zum Controller kommt, durch die echte Anwendung - gegen
 * Datensätze, die einer anderen Person gehören. Zwei Fremde versuchen es: ein Mitglied ohne
 * jedes Recht und eines mit den vier Rechten, die nur für Eigenes gelten.
 *
 * Eine neue Route ist ohne weiteres Zutun dabei. Braucht sie einen Datensatz, der hier fehlt,
 * schlägt der Test an, weil auch die berechtigte Person nichts erreicht.
 */
final class ForeignRecordAccessFeatureTest extends TestCase
{
    use FileFixtures;
    use OfficeFixtures;
    use PollFixtures;
    use TestHttpHelpers;

    /** Diese Rechte wirken nur auf die eigene Stimmgruppe, das eigene Projekt, die eigene Zusage. */
    private const NARROW_RIGHTS = [
        'can_manage_own_voice_group',
        'can_assign_own_voice_group_to_project',
        'can_keep_voice_group_lists',
        'can_create_own_sponsorships',
    ];

    /**
     * Anfang des Pfads => Datensatz aus createRecords(), dessen Nummer eingesetzt wird. Der
     * erste Treffer zählt.
     */
    private const RECORD_BY_PATH = [
        '/notifications/' => 'notification',
        '/users/restore/' => 'archivedUser',
        '/users/' => 'owner',
        '/voice-group-lists/columns/' => 'column',
        '/voice-group-lists/' => 'list',
        '/polls/' => 'poll',
        '/events/' => 'event',
        '/attendance/' => 'event',
        '/registrations/' => 'event',
        '/attachments/' => 'attachment',
        '/files/folders/' => 'folder',
        '/files/trash/' => 'trashedFile',
        '/files/versions/' => 'version',
        '/files/links/' => 'link',
        '/files/' => 'file',
        '/projects/' => 'project',
        '/tasks/' => 'task',
        '/sponsoring/sponsors/' => 'sponsor',
        '/sponsoring/sponsorships/' => 'sponsorship',
        '/sponsoring/contacts/' => 'contact',
        '/sponsoring/sponsorship-deliverables/' => 'deliverable',
        '/newsletters/' => 'newsletter',
    ];

    /** Die Adresse nennt eine Hilfeseite, keinen Datensatz. */
    private const NOT_A_RECORD = ['/help/{slug}', '/help/images/{file}'];

    /**
     * Pfad => Datensätze, deren Inhalt dort auch Fremde sehen sollen.
     *
     * @var array<string, list<string>>
     */
    private const VISIBLE_BY_DESIGN = [
        // Wer beitragen darf, sieht den Sponsor samt Zuständigen und zugesagten Leistungen.
        // Vereinbarungsnotiz, Kontaktverlauf, Betrag und Anhänge bleiben verborgen.
        '/sponsoring/sponsors/{id}' => ['sponsor', 'deliverable', 'owner'],
    ];

    /** Anfang der Kennwörter, an denen ein durchgesickerter Datensatz zu erkennen ist. */
    private string $secret;

    /** @var array<string, int> */
    private array $ids = [];

    private bool $controllerReached = false;

    protected function setUp(): void
    {
        $this->setUpFileFixtures();
        $this->secret = 'Geheim' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        Capsule::connection()->disableQueryLog();
        Capsule::connection()->flushQueryLog();
        // Routes.php setzt den Logger für den ganzen Prozess.
        RoleMiddleware::setDefaultLogger(null);
        $this->tearDownOfficeFixtures();
        $this->tearDownFileFixtures();
    }

    public function testStrangersReachNoForeignRecord(): void
    {
        $owner = $this->memberWith('Berechtigt', Role::PERMISSIONS, 100);
        $owner->update(['last_name' => $this->secretFor('owner')]);
        $ownerApp = $this->app();
        $this->createRecords($owner, $ownerApp);
        $strangers = [
            'ohne Recht' => [$this->memberWith('Fremd', [], 0), $this->app()],
            'mit engen Rechten' => [$this->memberWith('Eng', self::NARROW_RIGHTS, 0), $this->app()],
        ];

        $leaks = [];
        $notRefused = [];
        $provesNothing = [];
        $checked = 0;
        foreach ($this->protectedRoutes($ownerApp) as [$method, $path]) {
            foreach ($strangers as $label => [$stranger, $app]) {
                $answer = $this->visit($app, $stranger, $method, $path);
                if ($answer === null) {
                    continue; // Schon die Route weist ab, siehe RouteAccessFeatureTest.
                }
                $name = "{$label}: {$method} {$path}";
                $leaked = array_diff($answer['secrets'], self::VISIBLE_BY_DESIGN[$path] ?? []);
                if ($leaked !== []) {
                    $leaks[$name] = array_values($leaked);
                }
                // Nur wer eine Nummer in die Adresse schreibt, greift nach einem Datensatz.
                if (!str_contains($path, '{') || in_array($path, self::NOT_A_RECORD, true)) {
                    continue;
                }
                $checked++;
                $harmlessPage = $method === 'GET' && $answer['writes'] === [] && $leaked === [];
                if (!$this->isRefusal($answer) && !$harmlessPage) {
                    $notRefused[$name] = $answer;
                }
                if ($this->visit($ownerApp, $owner, $method, $path) == $answer) {
                    $provesNothing[$name] = $answer;
                }
            }
        }

        $this->assertSame([], $leaks, 'Diese Seiten zeigen Fremdes.');
        $this->assertSame([], $notRefused, 'Diese Routen weisen Fremde nicht ab.');
        $this->assertSame(
            [],
            $provesNothing,
            'Die berechtigte Person bekommt dieselbe Antwort: Es fehlt ein passender Datensatz oder ein Formularfeld.'
        );
        $this->assertGreaterThan(80, $checked);
    }

    /** @return iterable<array{0: string, 1: string}> */
    private function protectedRoutes(App $app): iterable
    {
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            $path = (string) preg_replace('/\{(\w+):(?:[^{}]|\{[^{}]*\})*\}/', '{$1}', $route->getPattern());
            foreach ($route->getMethods() as $method) {
                if (!RouteAccessFeatureTest::isPublic($method . ' ' . $path)) {
                    yield [$method, $path];
                }
            }
        }
    }

    /**
     * Die Antwort auf einen Aufruf, oder null, wenn er nicht bis zum Controller kam. Was er in
     * der Datenbank ändert, wird zurückgerollt.
     *
     * @return array{status: int, error: string, secrets: list<string>, writes: list<string>}|null
     */
    private function visit(App $app, User $user, string $method, string $path): ?array
    {
        $_SESSION = ['user_id' => (int) $user->id, 'auth_epoch' => time()];
        $this->controllerReached = false;
        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $connection->beginTransaction();
        $level = $connection->transactionLevel();
        try {
            $response = $app->handle($this->requestFor($method, $path));
            $status = $response->getStatusCode();
            $body = (string) $response->getBody();
        } catch (HttpNotFoundException) {
            $status = 404;
            $body = '';
        } finally {
            $queries = array_column($connection->getQueryLog(), 'query');
            $connection->disableQueryLog();
            while ($connection->transactionLevel() >= $level) {
                $connection->rollBack();
            }
            FileAccessService::invalidate();
        }
        if (!$this->controllerReached) {
            return null;
        }

        preg_match_all('/' . $this->secret . '-(\w+)/', $body, $secrets);
        $writes = [];
        foreach ($queries as $query) {
            // Eigene Benachrichtigungen als gelesen zu markieren gehört zum Ansehen.
            if (
                preg_match('/^(insert into|update|delete from) `(\w+)`/i', $query, $match) === 1
                && $match[2] !== 'user_notifications'
            ) {
                $writes[] = $match[1] . ' ' . $match[2];
            }
        }

        return [
            'status' => $status,
            'error' => (string) ($_SESSION['error'] ?? ''),
            'secrets' => array_values(array_unique($secrets[1])),
            'writes' => $writes,
        ];
    }

    /** @param array{status: int, error: string, secrets: list<string>, writes: list<string>} $answer */
    private function isRefusal(array $answer): bool
    {
        return $answer['writes'] === [] && (
            in_array($answer['status'], [403, 404], true)
            || preg_match('/Berechtigung|verweigert|nicht gefunden|nicht freigegeben/i', $answer['error']) === 1
        );
    }

    private function requestFor(string $method, string $path): ServerRequestInterface
    {
        $record = null;
        foreach (self::RECORD_BY_PATH as $prefix => $name) {
            if (str_starts_with($path, $prefix)) {
                $record = $this->ids[$name];
                break;
            }
        }
        $url = strtr($path, [
            '{note_id}' => $this->ids['note'],
            '{user_id}' => $this->ids['owner'],
            '{attachment_id}' => $this->ids['attachment'],
            '{type}' => 'file',
        ]);
        $url = (string) preg_replace('/\{\w+\}/', (string) ($record ?? 1), $url);
        // Nur der Anfang des Kennworts: Die Seite wiederholt den Suchbegriff.
        $query = $path === '/files/search' ? ['q' => $this->secret] : [];

        if ($method !== 'POST') {
            return $this->makeRequest($method, $url, queryParams: $query);
        }

        // Ein Satz gültiger Felder für alle Formulare: Eine Abweisung soll am Recht liegen und
        // nicht daran, dass eine Pflichtangabe fehlt.
        $upload = new UploadedFile((new StreamFactory())->createStream('neu'), 'neu.txt', 'text/plain', 3);

        return $this->makeRequest('POST', $url, [
            'name' => 'Neuer Name',
            'title' => 'Neuer Titel',
            'comment' => 'Neue Notiz',
            'type' => $path === '/sponsoring/contacts/{id}' ? SponsoringContact::TYPE_CALL : 'text',
            'content' => 'Neue Notiz',
            'label' => 'Neue Spalte',
            'sponsor_id' => (string) $this->ids['sponsor'],
            'contact_date' => '2026-01-02',
            'summary' => 'Neuer Kontakt',
            'target_id' => (string) $this->ids['targetFolder'],
            'status' => Task::STATUS_DONE,
            'file_id' => (string) $this->ids['file'],
            'user_id' => (string) $this->ids['owner'],
            'user_ids' => [(string) $this->ids['owner']],
        ])->withUploadedFiles(['file' => $upload, 'files' => [$upload]]);
    }

    /** Die echte Anwendung mit allen Modulen; jede Aktion meldet, dass sie erreicht wurde. */
    private function app(): App
    {
        $container = TestContainer::build([
            FileStorage::class => $this->storage(),
            OfficeDiscovery::class => $this->discovery(),
        ]);
        $settings = $container->get('settings');
        $settings['modules'] = array_fill_keys(array_keys($settings['modules']), true);
        $container->set('settings', $settings);
        $container->set(LoggerInterface::class, new NullLogger());

        $app = AppFactory::create(container: $container);
        (require dirname(__DIR__, 2) . '/src/Routes.php')($app);
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            $action = $route->getCallable();
            if (!is_array($action)) {
                continue;
            }
            $markReached = function (): void {
                $this->controllerReached = true;
            };
            $route->setCallable(
                function (
                    ServerRequestInterface $request,
                    ResponseInterface $response,
                    array $args
                ) use (
                    $action,
                    $container,
                    $markReached
                ): ResponseInterface {
                    $markReached();

                    return $container->get($action[0])->{$action[1]}($request, $response, $args);
                }
            );
        }

        return $app;
    }

    /** @param list<string> $rights */
    private function memberWith(string $label, array $rights, int $level): User
    {
        $user = $this->createMember($label);
        $this->createRoleFor($user, $label)->update(['hierarchy_level' => $level] + array_fill_keys($rights, 1));
        $this->createVoiceGroupFor($user, $label);

        return $user;
    }

    private function secretFor(string $record): string
    {
        return $this->secret . '-' . $record;
    }

    private function createRecords(User $owner, App $app): void
    {
        $secret = $this->secretFor(...);
        $onlyOwner = ['user' => [(int) $owner->id]];
        $ownerId = (int) $owner->id;
        $audience = new AudienceFilterService();

        $archivedUser = $this->createMember('Archiviert');
        $archivedUser->update(['is_active' => 0]);
        $project = $this->createProjectFor($owner);
        $event = Event::create([
            'title' => $secret('event'),
            'starts_at' => Carbon::now()->addDays(3),
            'ends_at' => Carbon::now()->addDays(3)->addHour(),
            'registration_enabled' => 1,
            'attendance_required' => 1,
        ]);
        $audience->create($onlyOwner, 'event_id', (int) $event->id);
        $note = Comment::create([
            'entity_type' => 'event', 'entity_id' => $event->id, 'user_id' => $ownerId, 'comment' => $secret('note'),
        ]);
        $task = Task::create(['project_id' => $project->id, 'name' => $secret('task'), 'created_by' => $ownerId]);
        $task->assignees()->attach($ownerId);
        $newsletter = Newsletter::create([
            'title' => $secret('newsletter'), 'content_html' => $secret('newsletter'), 'status' => Newsletter::STATUS_SENT,
            'created_by' => $ownerId, 'sent_at' => Carbon::now(),
        ]);
        NewsletterArchive::create([
            'newsletter_id' => $newsletter->id, 'user_id' => $ownerId, 'email' => $owner->email,
            'sent_at' => Carbon::now(),
        ]);
        // Ein Unterordner: Teamordner lassen sich nicht verschieben.
        $teamFolder = $this->createFolder($secret('teamFolder'));
        $folder = $this->createFolder($secret('folder'), $teamFolder);
        $this->share($teamFolder, 'user', $ownerId, FileFolderShare::LEVEL_MANAGE);
        $targetFolder = $this->createFolder($secret('targetFolder'));
        $this->share($targetFolder, 'user', $ownerId, FileFolderShare::LEVEL_MANAGE);
        $file = $app->getContainer()->get(FileService::class)->upload(
            $this->actor($owner),
            $folder,
            new UploadedFile((new StreamFactory())->createStream($secret('file')), $secret('file') . '.txt', 'text/plain', 20)
        )->file;
        $trashedFile = StoredFile::create([
            'folder_id' => $folder->id, 'name' => $secret('trashedFile') . '.txt', 'size' => 3,
            'mime_type' => 'text/plain', 'created_by' => $ownerId,
        ]);
        $trashedFile->delete();
        $list = VoiceGroupList::create(['voice_group_id' => $owner->voiceGroups()->first()->id, 'title' => $secret('list')]);
        $sponsor = Sponsor::create(['name' => 'Firma', 'notes' => $secret('sponsor'), 'created_by_user_id' => $ownerId]);
        $sponsorship = Sponsorship::create([
            'sponsor_id' => $sponsor->id, 'project_id' => $project->id, 'notes' => $secret('sponsorship'),
            'created_by_user_id' => $ownerId,
        ]);

        $records = [
            'owner' => $owner,
            'archivedUser' => $archivedUser,
            'project' => $project,
            'event' => $event,
            'note' => $note,
            'poll' => $this->makePoll(audience: $onlyOwner, title: $secret('poll')),
            'task' => $task,
            'newsletter' => $newsletter,
            'attachment' => Attachment::create([
                'entity_type' => 'task', 'entity_id' => $task->id, 'filename' => $secret('attachment') . '.txt',
                'original_name' => $secret('attachment') . '.txt', 'mime_type' => 'text/plain',
                'file_size' => 20, 'file_content' => $secret('attachment'),
            ]),
            'notification' => UserNotification::create([
                'user_id' => $ownerId, 'notification_type' => 'event_changed', 'title' => $secret('notification'),
                'link' => '/events/' . $event->id, 'created_at' => Carbon::now(),
            ]),
            'folder' => $folder,
            'targetFolder' => $targetFolder,
            'file' => $file,
            'trashedFile' => $trashedFile,
            'version' => FileVersion::query()->where('file_id', $file->id)->firstOrFail(),
            'link' => FilePublicLink::create([
                'file_id' => $file->id, 'token_hash' => hash('sha256', $this->secret), 'created_by' => $ownerId,
            ]),
            'list' => $list,
            'column' => VoiceGroupListColumn::create([
                'list_id' => $list->id, 'label' => $secret('column'), 'type' => 'checkbox',
            ]),
            'sponsor' => $sponsor,
            'sponsorship' => $sponsorship,
            'contact' => SponsoringContact::create([
                'sponsor_id' => $sponsor->id, 'user_id' => $ownerId, 'contact_date' => '2026-01-01',
                'summary' => $secret('contact'),
            ]),
            'deliverable' => SponsorshipDeliverable::create([
                'sponsorship_id' => $sponsorship->id, 'description' => $secret('deliverable'),
            ]),
        ];
        foreach ($records as $name => $record) {
            $this->ids[$name] = (int) $record->getKey();
        }
    }
}
