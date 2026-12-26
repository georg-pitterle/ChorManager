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
use App\Services\Files\FileService;
use App\Services\Files\FileStorage;
use App\Services\Office\OfficeDiscovery;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\Support\TestContainer;

/**
 * Die echte Anwendung samt je einem Datensatz für jede Route mit Platzhalter. Alles gehört
 * einer Person und trägt ein Kennwort, an dem durchgesickerter Inhalt zu erkennen ist.
 */
trait RouteRecordFixtures
{
    use FileFixtures;
    use OfficeFixtures;
    use PollFixtures;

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

    /** Anfang der Kennwörter, an denen ein durchgesickerter Datensatz zu erkennen ist. */
    private string $secret;

    /** @var array<string, int> */
    private array $ids = [];

    /** @var array<string, array{0: class-string, 1: string}> */
    private array $actionOf = [];

    private bool $controllerReached = false;

    protected function setUpRouteRecordFixtures(): void
    {
        $this->setUpFileFixtures();
        $this->secret = 'Geheim' . bin2hex(random_bytes(4));
    }

    protected function tearDownRouteRecordFixtures(): void
    {
        Capsule::connection()->disableQueryLog();
        Capsule::connection()->flushQueryLog();
        // Routes.php setzt den Logger für den ganzen Prozess.
        RoleMiddleware::setDefaultLogger(null);
        $this->tearDownOfficeFixtures();
        $this->tearDownFileFixtures();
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

    /** Die Adresse mit eingesetzten Nummern der angelegten Datensätze. */
    private function urlFor(string $path): string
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

        return (string) preg_replace('/\{\w+\}/', (string) ($record ?? 1), $url);
    }

    /** Die echte Anwendung mit allen Modulen; jede Aktion meldet, dass sie erreicht wurde. */
    private function app(LoggerInterface $logger = new NullLogger()): App
    {
        $container = TestContainer::build([
            FileStorage::class => $this->storage(),
            OfficeDiscovery::class => $this->discovery(),
        ]);
        $settings = $container->get('settings');
        $settings['modules'] = array_fill_keys(array_keys($settings['modules']), true);
        $container->set('settings', $settings);
        $container->set(LoggerInterface::class, $logger);

        $app = AppFactory::create(container: $container);
        (require dirname(__DIR__, 2) . '/src/Routes.php')($app);
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            $action = $route->getCallable();
            if (!is_array($action)) {
                continue;
            }
            foreach ($route->getMethods() as $method) {
                $path = (string) preg_replace('/\{(\w+):(?:[^{}]|\{[^{}]*\})*\}/', '{$1}', $route->getPattern());
                $this->actionOf[$method . ' ' . $path] = $action;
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
