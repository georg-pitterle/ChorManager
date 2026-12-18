<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Policies\TaskPolicy;
use App\Util\PasswordHasher;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Antwort 1A aus Review-Lauf 108: Die zuständige Person hakt ihre eigene Aufgabe
 * selbst ab und öffnet sie wieder.
 *
 * Bis dahin hing jeder Schreibweg am Recht can_manage_tasks. Die Aufgabenseite
 * stand der zugewiesenen Person seit Antwort 1C aus Lauf 78 zwar offen, der
 * Haken darunter aber nicht: Sie las ihren Auftrag und musste anschließend
 * jemanden aus der Aufgabenverwaltung bitten, ihn als erledigt zu melden.
 *
 * Der Status ist der einzige Schreibweg, den die Zuständigkeit öffnet - was den
 * Zuschnitt der Aufgabe ändert, bleibt beim Recht. Genau diese Grenze halten die
 * Tests unten fest, auf beiden Ebenen: in der Route (kein Gate über dem Status,
 * eines über allem anderen) und im Controller.
 */
final class TaskAssigneeStatusFeatureTest extends TestCase
{
    use TestHttpHelpers;
    use BuildsControllers;

    /** @var list<callable> */
    private array $cleanups = [];

    /** @var array<string, mixed> */
    private array $sessionBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        $this->sessionBackup = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->cleanups) as $cleanup) {
            $cleanup();
        }
        $this->cleanups = [];
        $_SESSION = $this->sessionBackup;

        parent::tearDown();
    }

    /**
     * Der Weg, um den es geht: zugewiesen, ohne das Recht, und der Haken sitzt.
     */
    public function testTheAssigneeTicksOffTheirOwnTaskWithoutTheManagementRight(): void
    {
        ['user' => $user, 'task' => $task] = $this->makeAssignedTask();

        $_SESSION = ['user_id' => (int) $user->id, 'can_manage_tasks' => false];
        $logger = new Logger('test');
        $logger->pushHandler($handler = new TestHandler());

        $response = $this->taskController([
            'view' => $this->createStub(Twig::class),
            'policy' => new TaskPolicy($_SESSION),
            'logger' => $logger,
        ])->updateStatus(
            $this->makeRequest(
                'POST',
                '/tasks/' . $task->id . '/status',
                ['status' => Task::STATUS_DONE, 'return_to' => 'task']
            ),
            $this->makeResponse(),
            ['id' => (string) $task->id]
        );

        $this->assertRedirect($response, '/tasks/' . $task->id);
        $this->assertSame(Task::STATUS_DONE, $task->fresh()->status);
        $this->assertSame('Aufgabe als erledigt markiert.', $_SESSION['success']);
        $this->assertFalse(
            $handler->hasInfoThatContains('Access denied.'),
            'Die zuständige Person darf nicht als abgewiesen protokolliert werden.'
        );

        // Und wieder zurück: Abhaken und Wiederöffnen sind dieselbe Befugnis in
        // zwei Richtungen, sonst bliebe ein versehentlicher Haken stehen.
        $reopened = $this->taskController([
            'view' => $this->createStub(Twig::class),
            'policy' => new TaskPolicy($_SESSION),
        ])->updateStatus(
            $this->makeRequest(
                'POST',
                '/tasks/' . $task->id . '/status',
                ['status' => Task::STATUS_OPEN, 'return_to' => 'task']
            ),
            $this->makeResponse(),
            ['id' => (string) $task->id]
        );

        $this->assertRedirect($reopened, '/tasks/' . $task->id);
        $this->assertSame(Task::STATUS_OPEN, $task->fresh()->status);
    }

    /**
     * Wer weder das Recht hält noch zugewiesen ist, bleibt draußen - und die
     * Abweisung wird protokolliert, weil sie erst im Controller fällt und die
     * Middleware sie deshalb nicht sieht.
     */
    public function testSomebodyElseIsStillDeniedAndLogged(): void
    {
        ['task' => $task, 'stranger' => $stranger] = $this->makeAssignedTask();

        $_SESSION = ['user_id' => (int) $stranger->id, 'can_manage_tasks' => false];
        $logger = new Logger('test');
        $logger->pushHandler($handler = new TestHandler());

        $response = $this->taskController([
            'view' => $this->createStub(Twig::class),
            'policy' => new TaskPolicy($_SESSION),
            'logger' => $logger,
        ])->updateStatus(
            $this->makeRequest(
                'POST',
                '/tasks/' . $task->id . '/status',
                ['status' => Task::STATUS_DONE, 'return_to' => 'task']
            ),
            $this->makeResponse(),
            ['id' => (string) $task->id]
        );

        $this->assertRedirect($response, '/dashboard');
        $this->assertSame(Task::STATUS_OPEN, $task->fresh()->status);
        $this->assertTrue($handler->hasInfoThatContains('Access denied.'));
    }

    /**
     * Die Zuständigkeit öffnet den Status und sonst nichts: Umbenennen, neu
     * zuweisen und Löschen hängen weiter an can_manage_tasks, das die Aufgabe
     * gar nicht erst kennt.
     */
    public function testTheAssigneeGetsNoOtherWriteAccess(): void
    {
        ['user' => $user, 'task' => $task] = $this->makeAssignedTask();

        $policy = new TaskPolicy(['user_id' => (int) $user->id, 'can_manage_tasks' => false]);

        $this->assertTrue($policy->canChangeTaskStatus($task->fresh(['assignees'])));
        $this->assertFalse($policy->canManageTasks());
    }

    /**
     * Die Route trägt kein Rollen-Gate mehr - sonst käme die zugewiesene Person
     * gar nicht erst im Controller an, und die Entscheidung oben liefe ins
     * Leere. Alles übrige Schreibende bleibt dagegen hinter dem Gate.
     */
    public function testTheStatusRouteIsNoLongerBehindTheTaskGateButTheOthersAre(): void
    {
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Routes.php');

        $statusRoute = "\$group->post('/tasks/{id:[0-9]+}/status', [TaskController::class, 'updateStatus']);";
        $this->assertStringContainsString(
            $statusRoute,
            $routes,
            'Der Status hängt direkt an der Gruppe, nicht mehr in der Gate-Gruppe.'
        );

        $gatedGroup = substr($routes, (int) strpos($routes, $statusRoute) + strlen($statusRoute));
        $gatedGroup = substr($gatedGroup, 0, (int) strpos($gatedGroup, "requiresTaskManagement"));

        foreach (['/update', '/delete', '/comments', '/attachments'] as $stillGated) {
            $this->assertStringContainsString(
                "'/{id:[0-9]+}" . $stillGated . "'",
                $gatedGroup,
                $stillGated . ' muss hinter requiresTaskManagement bleiben.'
            );
        }
    }

    /**
     * Die Aufgabenseite bietet nur an, was auch geht: Die beiden Status-Knöpfe
     * hängen am eigenen Flag, Bearbeiten weiterhin am Recht. Ohne diese Trennung
     * bekäme die zugewiesene Person entweder keinen Knopf oder einen
     * Bearbeiten-Knopf, den der POST abweist.
     */
    public function testTheTemplateSeparatesStatusFromTheOtherWritePaths(): void
    {
        $template = (string) file_get_contents(
            dirname(__DIR__, 2) . '/templates/projects/task_detail.twig'
        );

        $this->assertStringContainsString(
            '{% set _may_set_status = can_change_status|default(_may_write) %}',
            $template
        );
        $this->assertStringContainsString('{% if _may_set_status %}', $template);

        // Der Bearbeiten-Knopf liegt in einem eigenen _may_write-Block.
        $editBlock = substr($template, (int) strpos($template, '{% if _may_set_status %}'));
        $this->assertStringContainsString('{% if _may_write %}', $editBlock);
        $this->assertStringContainsString('#editTaskModal', $editBlock);
    }

    /**
     * @return array{project: Project, user: User, stranger: User, task: Task}
     */
    private function makeAssignedTask(): array
    {
        $suffix = bin2hex(random_bytes(4));

        $project = Project::create(['name' => 'Zustaendigkeit ' . $suffix]);
        $user = $this->makeUser('assignee.' . $suffix);
        $stranger = $this->makeUser('stranger.' . $suffix);

        $project->users()->attach([$user->id, $stranger->id]);

        $task = Task::create([
            'project_id' => $project->id,
            'name' => 'Programmhefte holen',
            'status' => Task::STATUS_OPEN,
            'created_by' => $stranger->id,
        ]);
        $task->assignees()->attach($user->id);

        $this->cleanups[] = static function () use ($project, $user, $stranger, $task): void {
            Activity::where('entity_type', 'task')->where('entity_id', $task->id)->delete();
            $task->assignees()->detach();
            $task->delete();
            $project->users()->detach();
            $project->delete();
            $user->delete();
            $stranger->delete();
        };

        return ['project' => $project, 'user' => $user, 'stranger' => $stranger, 'task' => $task];
    }

    private function makeUser(string $localPart): User
    {
        return User::create([
            'first_name' => 'Test',
            'last_name' => 'Person',
            'email' => $localPart . '@example.test',
            'password' => PasswordHasher::hash('irrelevant'),
            'is_active' => 1,
        ]);
    }
}
