<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\ActorName;
use App\Controllers\Concerns\FlashMessages;
use App\Controllers\Concerns\AttachmentUploadJson;
use App\Models\Project;
use App\Models\Task;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\User;
use App\Services\CalendarFeedService;
use App\Services\CalendarSubscriptionService;
use App\Services\HtmlSanitizer;
use App\Services\NameFormatterService;
use App\Services\EntityAttachmentService;
use App\Services\EntityCleanupService;
use App\Services\TaskWriteService;
use App\Services\NotificationService;
use App\Services\Notifications\InAppMessage;
use App\Services\Notifications\InAppNotificationStore;
use App\Util\AppUrlResolver;
use App\Util\NotificationType;
use App\Policies\TaskPolicy;
use App\Util\InputValidator;
use App\Util\RequestFormat;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Slim\Views\Twig;
use Carbon\Carbon;

class TaskController
{
    use ActorName;
    use FlashMessages;

    use AttachmentUploadJson;

    /** Anhänge, die an der Aufgabe hängen. */
    /** Derselbe Wert wie am Modell - festgelegt wird er nur dort. */
    public const ENTITY_TYPE = Task::ENTITY_TYPE;

    private Twig $view;
    private HtmlSanitizer $htmlSanitizer;
    private TaskPolicy $policy;
    private NameFormatterService $nameFormatter;
    private LoggerInterface $logger;
    private TaskWriteService $taskWriter;
    private CalendarSubscriptionService $subscriptions;
    private CalendarFeedService $calendarFeed;
    private ?NotificationService $notificationService;
    private EntityAttachmentService $attachments;
    private EntityCleanupService $cleanup;

    /**
     * `$notificationService` ist optional, weil viele Tests den Controller ohne
     * Benachrichtigung bauen.
     *
     * Optional heißt hier aber nicht "darf fehlen": PHP-DI füllt optionale
     * Parameter nicht aus dem Container, deshalb reicht ihn die ausdrückliche
     * Registrierung in `Dependencies.php` durch. Ohne sie verschickte der
     * Betrieb still keine Benachrichtigungen - dagegen steht
     * `NotificationWiringFeatureTest`.
     *
     * `$attachments` ist aus demselben Grund optional. Es fällt hier aber
     * wirklich nicht aus, wenn es fehlt: Der Anhang-Dienst braucht nur einen
     * Logger, und den hat der Konstruktor schon. Die Vorgabe baut ihn damit,
     * statt dem Betrieb ein `null` zu überlassen, das erst beim Hochladen
     * auffiele.
     *
     * Die Tests bauen den Controller über `Tests\Feature\BuildsControllers`,
     * nicht mit Positionsargumenten.
     */
    public function __construct(
        Twig $view,
        HtmlSanitizer $htmlSanitizer,
        TaskPolicy $policy,
        NameFormatterService $nameFormatter,
        LoggerInterface $logger,
        TaskWriteService $taskWriter,
        CalendarSubscriptionService $subscriptions,
        CalendarFeedService $calendarFeed,
        ?NotificationService $notificationService = null,
        ?EntityAttachmentService $attachments = null,
        ?EntityCleanupService $cleanup = null
    ) {
        $this->view = $view;
        $this->htmlSanitizer = $htmlSanitizer;
        $this->policy = $policy;
        $this->nameFormatter = $nameFormatter;
        $this->logger = $logger;
        $this->taskWriter = $taskWriter;
        $this->subscriptions = $subscriptions;
        $this->calendarFeed = $calendarFeed;
        $this->notificationService = $notificationService;
        $this->attachments = $attachments ?? new EntityAttachmentService($logger);
        $this->cleanup = $cleanup ?? new EntityCleanupService($this->attachments);
    }

    /**
     * Der eigene Aufgaben-Feed. Öffentlich erreichbar wie der Termin-Feed und
     * über denselben Token abgesichert: Ein zweites Geheimnis mit eigener
     * Erneuerung hätte bedeutet, dass ein zurückgezogenes Abo nur eine Hälfte
     * trifft.
     */
    public function exportCalendar(Request $request, Response $response, array $args): Response
    {
        $subscription = $this->subscriptions->findByToken((string) $args['token']);
        if (!$subscription) {
            return $response->withStatus(404);
        }

        // Wie im Termin-Feed: Mit dem Archivieren endet auch das Abo. Sonst
        // liest ein ausgeschiedenes Mitglied die Aufgabenliste ohne Anmeldung weiter.
        $user = User::find((int) $subscription->user_id);
        if (!$user || !(bool) $user->is_active) {
            return $response->withStatus(404);
        }

        return $this->calendarFeed
            ->taskCalendarResponse($response, $user, AppUrlResolver::resolveBaseUrl($request));
    }

    /**
     * Project members ordered by the configured name display format.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, covariant User>
     */
    private function projectUsersInNameOrder(Project $project): \Illuminate\Database\Eloquent\Collection
    {
        $query = $project->users();

        $this->nameFormatter->applyNameOrder($query);

        return $query->get();
    }

    /**
     * Zustände und Dringlichkeiten mit Label, Abzeichen-Klasse und Sinnbild für
     * die Vorlagen - dieselbe Zuordnung für Liste, Kanban und Einzelansicht.
     *
     * Die drei Ansichten brachten diese Zuordnung vorher jeweils selbst mit:
     * `projects/tasks.twig` als vierfach wiederholte `if/elseif`-Kette,
     * `projects/task_detail.twig` als eigene Twig-Zuordnung. Sie waren sich
     * nicht einig - derselbe Zustand hieß "In Bearbeitung", "In Arbeit" oder
     * "Erledigt", je nachdem wo man hinsah - und der Zustand "blockiert" fehlte
     * in der Liste ganz.
     *
     * @return array<string, mixed>
     */
    private function taskValueMaps(): array
    {
        return [
            'statuses' => Task::STATUSES,
            'priorities' => Task::PRIORITIES,
            'status_labels' => Task::STATUS_LABELS,
            'priority_labels' => Task::PRIORITY_LABELS,
            'status_badges' => Task::STATUS_BADGE_CLASSES,
            'priority_badges' => Task::PRIORITY_BADGE_CLASSES,
            'status_icons' => Task::STATUS_ICONS,
            'status_icon_colors' => Task::STATUS_ICON_COLORS,
            'status_empty_texts' => Task::STATUS_EMPTY_TEXTS,
        ];
    }

    private function validateStatus(string $status): string
    {
        return in_array($status, Task::STATUSES, true) ? $status : Task::STATUS_OPEN;
    }

    private function validatePriority(string $priority): string
    {
        return in_array($priority, Task::PRIORITIES, true) ? $priority : Task::PRIORITY_MEDIUM;
    }

    /**
     * Prüft die gewählten Personen gegen die Projektmitglieder - dieselbe Menge,
     * die das Auswahlfeld anbietet. task_assignees hängt an Fremdschlüsseln:
     * Eine fremde oder unbekannte Kennung endete sonst in einer QueryException
     * und damit in einem 500 statt in einer Meldung am Formular.
     *
     * Liefert die Kennungen, ein leeres Feld für "nicht zugewiesen" oder false,
     * sobald eine Angabe nicht zum Projekt gehört. Eine einzelne ungültige
     * Kennung lässt die ganze Eingabe scheitern, statt sie stillschweigend zu
     * verwerfen - sonst spricht das Formular von drei Zugewiesenen und
     * gespeichert werden zwei.
     *
     * @param array<string, mixed> $data
     * @return list<int>|false
     */
    private function resolveAssignedUserIds(Project $project, array $data): array|false
    {
        $raw = $data['assigned_user_ids'] ?? [];
        if (!is_array($raw)) {
            $raw = [$raw];
        }

        $userIds = [];
        foreach ($raw as $value) {
            $candidate = trim((string) $value);
            if ($candidate === '' || $candidate === '0') {
                continue;
            }

            if (!ctype_digit($candidate)) {
                return false;
            }

            $userIds[] = (int) $candidate;
        }

        $userIds = array_values(array_unique($userIds));
        if ($userIds === []) {
            return [];
        }

        $known = $project->users()->whereIn('users.id', $userIds)->pluck('users.id')->all();

        return count($known) === count($userIds) ? $userIds : false;
    }

    /**
     * Nennt die Zugewiesenen einer Aufgabe in stabiler Reihenfolge, damit der
     * Verlaufseintrag bei unveränderter Zuweisung nicht anschlägt.
     *
     * @return list<int>
     */
    private function assigneeIds(Task $task): array
    {
        $ids = array_map('intval', $task->assignees()->pluck('users.id')->all());
        sort($ids);

        return $ids;
    }

    /**
     * Meldet den neu Zugewiesenen, dass sie eine Aufgabe bekommen haben.
     *
     * @param list<int> $addedUserIds
     */
    private function notifyAssigned(Request $request, Task $task, array $addedUserIds): void
    {
        if ($this->notificationService === null || $addedUserIds === []) {
            return;
        }

        $task->loadMissing(['assignees', 'project']);
        $actorId = (int) ($_SESSION['user_id'] ?? 0);

        // Wer sonst noch an der Aufgabe sitzt - das beantwortet die erste
        // Rückfrage, die eine solche Mail auslöst, gleich mit.
        $coAssignees = $task->assignees
            ->reject(fn ($assignee): bool => in_array((int) $assignee->id, $addedUserIds, true))
            ->map(fn ($assignee): string => $this->nameFormatter->formatPerson($assignee))
            ->values()
            ->all();
        $actorName = $this->actorName($actorId);

        $this->notificationService->notify(
            NotificationType::TASK_ASSIGNED,
            $task->assignees->filter(
                fn ($assignee): bool => in_array((int) $assignee->id, $addedUserIds, true)
            ),
            'Neue Aufgabe: ' . $task->name,
            'emails/notification_task_assigned.twig',
            new InAppMessage(
                'Neue Aufgabe: ' . $task->name,
                $actorName === null ? 'Du wurdest eingetragen' : $actorName . ' hat dich eingetragen',
                '/tasks/' . $task->id,
                'task',
                (int) $task->id
            ),
            [
                'task' => $task,
                'actor_name' => $actorName,
                'co_assignees' => $coAssignees,
                'link' => $this->taskUrl($request, $task),
                'profile_url' => $this->profileUrl($request),
            ],
            $actorId ?: null
        );
    }

    /**
     * Meldet den Beteiligten einer Aufgabe einen neuen Kommentar.
     *
     * Empfänger sind die Zugewiesenen und die Person, die die Aufgabe angelegt
     * hat - Letztere, weil sie den Stand wissen will, auch wenn sie die Arbeit
     * abgegeben hat.
     */
    private function notifyComment(Request $request, Task $task, string $comment): void
    {
        if ($this->notificationService === null) {
            return;
        }

        $task->loadMissing(['assignees', 'project', 'createdBy']);
        $actorId = (int) ($_SESSION['user_id'] ?? 0);

        $recipients = $task->assignees->all();
        if ($task->createdBy !== null) {
            $recipients[] = $task->createdBy;
        }
        $actorName = $this->actorName($actorId);

        $this->notificationService->notify(
            NotificationType::TASK_COMMENT,
            $recipients,
            'Neuer Kommentar: ' . $task->name,
            'emails/notification_task_comment.twig',
            new InAppMessage(
                'Neuer Kommentar: ' . $task->name,
                $actorName === null ? $comment : $actorName . ': ' . $comment,
                '/tasks/' . $task->id,
                'task',
                (int) $task->id
            ),
            [
                'task' => $task,
                'actor_name' => $actorName,
                'comment_text' => $comment,
                'link' => $this->taskUrl($request, $task),
                'profile_url' => $this->profileUrl($request),
            ],
            $actorId ?: null
        );
    }

    private function taskUrl(Request $request, Task $task): string
    {
        return AppUrlResolver::resolveBaseUrl($request) . '/tasks/' . $task->id;
    }

    private function profileUrl(Request $request): string
    {
        return AppUrlResolver::resolveBaseUrl($request) . '/profile';
    }

    /**
     * Zugang und Abgang einer Zuweisungsänderung.
     *
     * Verlaufseintrag und Benachrichtigung müssen sich über dieselbe Menge
     * einig sein - sonst nennt der Verlauf jemanden, der nie eine Mail bekam.
     *
     * @param list<int> $oldIds
     * @param list<int> $newIds
     * @return array{added: list<int>, removed: list<int>}
     */
    private function assigneeDiff(array $oldIds, array $newIds): array
    {
        return [
            'added' => array_values(array_diff($newIds, $oldIds)),
            'removed' => array_values(array_diff($oldIds, $newIds)),
        ];
    }

    /**
     * Beschreibt die Änderung an der Zuweisung als Zugang und Abgang. Die
     * frühere Fassung nannte nur den neuen Namen; bei mehreren Zugewiesenen
     * bliebe damit offen, wer dazugekommen und wer gegangen ist.
     *
     * @param list<int> $oldIds
     * @param list<int> $newIds
     */
    private function describeAssigneeChange(array $oldIds, array $newIds): string
    {
        ['added' => $added, 'removed' => $removed] = $this->assigneeDiff($oldIds, $newIds);

        $names = User::whereIn('id', array_merge($added, $removed))
            ->get()
            ->keyBy('id');

        $format = static function (array $ids) use ($names): string {
            $labels = [];
            foreach ($ids as $id) {
                $user = $names->get($id);
                $labels[] = $user ? trim($user->first_name . ' ' . $user->last_name) : 'Unbekannt';
            }

            return implode(', ', $labels);
        };

        $parts = [];
        if ($added !== []) {
            $parts[] = 'Zugewiesen an: ' . $format($added);
        }
        if ($removed !== []) {
            $parts[] = 'Zuweisung entfernt: ' . $format($removed);
        }

        if ($parts === []) {
            return 'Zuweisung geändert';
        }

        return implode('; ', $parts);
    }

    private function hasTaskAccess(Project $project): bool
    {
        $canManageTasks = $this->policy->canManageTasks();

        // Die Middleware lässt jeden mit can_manage_tasks passieren; fällt die
        // Entscheidung erst hier, blieb die Abweisung früher unprotokolliert.
        if (!$canManageTasks) {
            $this->logger->info('Access denied.', [
                'event' => 'authz.denied',
                'permission' => 'can_manage_tasks',
                'project_id' => (int) $project->id,
            ]);
        }

        return $canManageTasks;
    }

    /**
     * Darf die anfragende Person diese eine Aufgabe lesen?
     *
     * Eigene Prüfung statt hasTaskAccess(), weil `GET /tasks/{id}` als einzige
     * Aufgaben-Route kein Rollen-Gate mehr trägt: Zugewiesene kommen auch ohne
     * das Recht herein (Antwort 1C aus Review-Lauf 78). Die Abweisung wird
     * protokolliert wie dort - sie fällt erst hier, also sieht die Middleware
     * sie nicht.
     */
    private function mayReadTask(Task $task): bool
    {
        if ($this->policy->canViewTask($task)) {
            return true;
        }

        $this->logger->info('Access denied.', [
            'event' => 'authz.denied',
            'permission' => 'can_manage_tasks',
            'task_id' => (int) $task->id,
            'project_id' => (int) $task->project_id,
        ]);

        return false;
    }

    /**
     * Darf die anfragende Person den Status dieser einen Aufgabe setzen?
     *
     * Eigene Prüfung statt hasTaskAccess() aus demselben Grund wie bei
     * mayReadTask(): Seit Antwort 1A aus Review-Lauf 108 hakt auch die
     * zugewiesene Person ihre Aufgabe ab, und das kann ein Rollen-Gate nicht
     * entscheiden - es kennt nur die Rechte der Sitzung, nicht die Aufgabe.
     * `POST /tasks/{id}/status` trägt deshalb kein Gate mehr; protokolliert
     * wird die Abweisung hier, weil sie erst hier fällt.
     */
    private function mayChangeTaskStatus(Task $task): bool
    {
        if ($this->policy->canChangeTaskStatus($task)) {
            return true;
        }

        $this->logger->info('Access denied.', [
            'event' => 'authz.denied',
            'permission' => 'can_manage_tasks',
            'task_id' => (int) $task->id,
            'project_id' => (int) $task->project_id,
        ]);

        return false;
    }

    public function index(Request $request, Response $response, array $args): Response
    {
        $projectId = (int) $args['project_id'];
        $project = Project::findOrFail($projectId);

        if (!$this->hasTaskAccess($project)) {
            $_SESSION['error'] = 'Zugriff verweigert.';
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        $tasks = $project->tasks()
            ->with(['assignees', 'createdBy'])
            ->withCount('comments')
            ->orderBy('end_date', 'asc')
            ->get();

        $projectUsers = $this->projectUsersInNameOrder($project);
        ['success' => $success, 'error' => $error] = $this->takeFlash();

        return $this->view->render($response, 'projects/tasks.twig', [
            'project'      => $project,
            'tasks'        => $tasks,
            'projectUsers' => $projectUsers,
            'success'      => $success,
            'error'        => $error,
        ] + $this->taskValueMaps());
    }

    public function detail(Request $request, Response $response, array $args): Response
    {
        $taskId = (int) $args['id'];
        $task = Task::with(['project', 'assignees', 'createdBy', 'comments.user', 'attachments', 'activities.user'])
            ->findOrFail($taskId);

        if (!$this->mayReadTask($task)) {
            $_SESSION['error'] = 'Zugriff verweigert.';
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        (new InAppNotificationStore())->markEntityReadQuietly(
            (int) ($_SESSION['user_id'] ?? 0),
            'task',
            (int) $task->id,
            $this->logger
        );

        ['success' => $success, 'error' => $error] = $this->takeFlash();
        $task->description = $this->htmlSanitizer->sanitizeTaskHtml((string) $task->description);

        // Die Vorlage blendet jeden Schreibweg aus, den diese Person nicht
        // gehen darf. Ausdrücklich mitgegeben statt in Twig aus `session`
        // gelesen: Die Entscheidung gehört in die Schicht, die sie auch im
        // Controller trifft, und ist so ohne Sitzung prüfbar.
        return $this->view->render($response, 'projects/task_detail.twig', [
            'task'    => $task,
            'project' => $task->project,
            'projectUsers' => $this->projectUsersInNameOrder($task->project),
            'can_manage_tasks' => $this->policy->canManageTasks(),
            // Eigenes Flag neben can_manage_tasks: Abhaken und Wiederöffnen
            // stehen auch der zugewiesenen Person offen (Antwort 1A aus
            // Review-Lauf 108), alles Übrige nicht.
            'can_change_status' => $this->policy->canChangeTaskStatus($task),
            'success' => $success,
            'error'   => $error,
        ] + $this->taskValueMaps());
    }

    public function create(Request $request, Response $response, array $args): Response
    {
        $projectId = (int) $args['project_id'];
        $project = Project::findOrFail($projectId);

        if (!$this->hasTaskAccess($project)) {
            $_SESSION['error'] = 'Zugriff verweigert.';
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        $data = (array) $request->getParsedBody();
        $title = trim(InputValidator::asString($data['title'] ?? null));

        // Validate required fields
        if (empty($title)) {
            $_SESSION['error'] = 'Aufgabentitel erforderlich.';
            return $response->withHeader('Location', "/projects/{$projectId}/tasks")->withStatus(302);
        }

        if (strlen($title) > 255) {
            $_SESSION['error'] = 'Aufgabentitel darf maximal 255 Zeichen lang sein.';
            return $response->withHeader('Location', "/projects/{$projectId}/tasks")->withStatus(302);
        }

        $assignedUserIds = $this->resolveAssignedUserIds($project, $data);
        if ($assignedUserIds === false) {
            $_SESSION['error'] = 'Mindestens eine gewählte Person gehört nicht zu diesem Projekt.';
            return $response->withHeader('Location', "/projects/{$projectId}/tasks")->withStatus(302);
        }

        $description = $this->htmlSanitizer->sanitizeTaskHtml($data['description'] ?? '');

        // Parse and validate dates
        try {
            $startDate = !empty($data['start_date']) ? Carbon::parse($data['start_date'])->toDateString() : null;
            $endDate = !empty($data['due_date']) ? Carbon::parse($data['due_date'])->toDateString() : null;
        } catch (\Exception $e) {
            $_SESSION['error'] = 'Ungültiges Datumsformat. Verwenden Sie das Format YYYY-MM-DD.';
            return $response->withHeader('Location', "/projects/{$projectId}/tasks")->withStatus(302);
        }

        // Die Benachrichtigung geht erst nach dem Festschreiben raus: Innerhalb
        // der Transaktion stünde die Mail schon in der Warteschlange, während
        // die Aufgabe bei einem Rücksetzer nie entsteht.
        $task = $this->taskWriter->create(
            (int) $project->id,
            [
                'name'        => $title,
                'description' => $description,
                'start_date'  => $startDate,
                'end_date'    => $endDate,
                'status'      => $this->validateStatus($data['status'] ?? Task::STATUS_OPEN),
                'priority'    => $this->validatePriority($data['priority'] ?? Task::PRIORITY_MEDIUM),
            ],
            $assignedUserIds,
            (int) $_SESSION['user_id']
        );

        $this->notifyAssigned($request, $task, $assignedUserIds);

        $_SESSION['success'] = 'Aufgabe erfolgreich erstellt.';
        return $response->withHeader('Location', "/projects/{$projectId}/tasks")->withStatus(302);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $taskId = (int) $args['id'];
        $task = Task::findOrFail($taskId);

        if (!$this->hasTaskAccess($task->project)) {
            $_SESSION['error'] = 'Zugriff verweigert.';
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        $data = (array) $request->getParsedBody();
        $title = trim(InputValidator::asString($data['title'] ?? $task->name));

        // Validate required fields
        if (empty($title)) {
            $_SESSION['error'] = 'Aufgabentitel erforderlich.';
            return $response->withHeader('Location', "/tasks/{$task->id}")->withStatus(302);
        }

        if (strlen($title) > 255) {
            $_SESSION['error'] = 'Aufgabentitel darf maximal 255 Zeichen lang sein.';
            return $response->withHeader('Location', "/tasks/{$task->id}")->withStatus(302);
        }

        $assignedUserIds = $this->resolveAssignedUserIds($task->project, $data);
        if ($assignedUserIds === false) {
            $_SESSION['error'] = 'Mindestens eine gewählte Person gehört nicht zu diesem Projekt.';
            return $response->withHeader('Location', "/tasks/{$task->id}")->withStatus(302);
        }

        $oldStatus = $task->status;
        $oldPriority = $task->priority;
        $oldAssignedIds = $this->assigneeIds($task);
        $oldDescription = trim((string) $task->description);
        $descriptionInput = array_key_exists('description', $data)
            ? InputValidator::asString($data['description'])
            : $task->description;
        $description = $this->htmlSanitizer->sanitizeTaskHtml($descriptionInput);

        // Parse and validate dates
        try {
            $startDate = !empty($data['start_date']) ? Carbon::parse($data['start_date'])->toDateString() : null;
            $endDate = !empty($data['due_date']) ? Carbon::parse($data['due_date'])->toDateString() : null;
        } catch (\Exception $e) {
            $_SESSION['error'] = 'Ungültiges Datumsformat. Verwenden Sie das Format YYYY-MM-DD.';
            return $response->withHeader('Location', "/tasks/{$task->id}")->withStatus(302);
        }

        $addedAssignedIds = [];
        $this->taskWriter->update(
            $task,
            [
                'name'        => $title,
                'description' => $description,
                'start_date'  => $startDate,
                'end_date'    => $endDate,
                'status'      => $this->validateStatus($data['status'] ?? $task->status),
                'priority'    => $this->validatePriority($data['priority'] ?? $task->priority),
            ],
            $assignedUserIds,
            (int) $_SESSION['user_id'],
            function (Task $task) use (
                $oldStatus,
                $oldPriority,
                $oldAssignedIds,
                $oldDescription,
                $description,
                &$addedAssignedIds
            ): ?string {
                // Changes logging
                $changes = [];
                // Der Verlauf ist deutscher Text und nennt deshalb die Labels, nicht
                // die Spaltenwerte: Seit die Spalten englische Bezeichner tragen,
                // hätte hier "Status von 'open' auf 'done' geändert" gestanden.
                if ($oldStatus !== $task->status) {
                    $changes[] = sprintf(
                        "Status von '%s' auf '%s' geändert",
                        Task::STATUS_LABELS[$oldStatus] ?? $oldStatus,
                        Task::STATUS_LABELS[$task->status] ?? $task->status
                    );
                }
                if ($oldPriority !== $task->priority) {
                    $changes[] = sprintf(
                        "Priorität von '%s' auf '%s' geändert",
                        Task::PRIORITY_LABELS[$oldPriority] ?? $oldPriority,
                        Task::PRIORITY_LABELS[$task->priority] ?? $task->priority
                    );
                }
                $newAssignedIds = $this->assigneeIds($task->refresh());
                if ($oldAssignedIds !== $newAssignedIds) {
                    $changes[] = $this->describeAssigneeChange($oldAssignedIds, $newAssignedIds);
                }
                $addedAssignedIds = $this->assigneeDiff($oldAssignedIds, $newAssignedIds)['added'];
                if ($oldDescription !== $description) {
                    $changes[] = 'Beschreibung aktualisiert';
                }

                return $changes === [] ? null : implode(', ', $changes);
            }
        );

        $this->notifyAssigned($request, $task->refresh(), $addedAssignedIds);

        $_SESSION['success'] = 'Aufgabe erfolgreich aktualisiert.';
        return $response->withHeader('Location', "/tasks/{$task->id}")->withStatus(302);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $taskId = (int) $args['id'];
        $task = Task::findOrFail($taskId);

        if (!$this->hasTaskAccess($task->project)) {
            $_SESSION['error'] = 'Zugriff verweigert.';
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        $projectId = $task->project_id;

        // Anhänge, Notizen und Verlauf hängen über entity_type/entity_id an der
        // Aufgabe und tragen keinen Fremdschlüssel - ohne diese Zeile bleiben
        // sie unerreichbar liegen.
        $this->cleanup->purgeForEntity(self::ENTITY_TYPE, $taskId);
        $task->delete();

        $_SESSION['success'] = 'Aufgabe erfolgreich gelöscht.';
        return $response->withHeader('Location', "/projects/{$projectId}/tasks")->withStatus(302);
    }

    public function addComment(Request $request, Response $response, array $args): Response
    {
        $taskId = (int) $args['id'];
        $task = Task::findOrFail($taskId);

        if (!$this->hasTaskAccess($task->project)) {
            $_SESSION['error'] = 'Zugriff verweigert.';
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        $data = (array) $request->getParsedBody();
        $content = trim(InputValidator::asString($data['content'] ?? null));

        if ($content !== '') {
            $this->taskWriter->addComment($task, $content, (int) $_SESSION['user_id']);

            $this->notifyComment($request, $task, $content);

            $_SESSION['success'] = 'Kommentar hinzugefügt.';
        }

        return $response->withHeader('Location', "/tasks/{$task->id}")->withStatus(302);
    }

    public function uploadAttachment(Request $request, Response $response, array $args): Response
    {
        $taskId = (int) $args['id'];
        $expectsJson = RequestFormat::expectsJson($request);

        // Für die Ablegefläche ein JSON-404 statt der allgemeinen Fehlerseite,
        // sonst stünde an der Datei nur "Hochladen fehlgeschlagen.".
        $task = $expectsJson ? Task::find($taskId) : Task::findOrFail($taskId);
        if ($task === null) {
            return $this->attachmentUploadJsonError($response, 'Aufgabe nicht gefunden.', 404);
        }

        if (!$this->hasTaskAccess($task->project)) {
            if ($expectsJson) {
                return $this->attachmentUploadJsonError($response, 'Zugriff verweigert.', 403);
            }
            $_SESSION['error'] = 'Zugriff verweigert.';
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        // Über den gemeinsamen Dienst statt einer eigenen Kopie des Ablaufs: Die
        // Kopie hier hatte die Kürzung der Dateinamen auf die Spaltenbreite nie
        // mitbekommen, und genau dieses Auseinanderlaufen hatte den Dienst
        // überhaupt veranlasst.
        $result = $this->attachments->storeUploads(
            $request->getUploadedFiles()['attachments'] ?? null,
            self::ENTITY_TYPE,
            (int) $task->id
        );

        $uploadedCount = $result['stored'];

        if ($uploadedCount > 0) {
            Activity::create([
                'entity_type' => self::ENTITY_TYPE,
                'entity_id'   => $task->id,
                'user_id'     => $_SESSION['user_id'],
                'action'      => 'attachment_added',
                'description' => $this->attachmentActivityText($result['ids']),
            ]);
        }

        if ($expectsJson) {
            return $this->attachmentUploadJson($response, $result);
        }

        // Der Dienst meldet die erste Beanstandung, nicht alle mit "; " verkettet.
        // Bei mehreren beanstandeten Dateien gleicht sich der Text ohnehin meist,
        // und eine Kette aus fünf Meldungen liest niemand zu Ende.
        if ($result['error'] !== null) {
            $_SESSION['error'] = $result['error'];
        }

        if ($uploadedCount > 0) {
            $_SESSION['success'] = 'Anhänge hochgeladen.';
        }

        return $response->withHeader('Location', "/tasks/{$task->id}")->withStatus(302);
    }

    /**
     * Die Ablegefläche schickt jede Datei einzeln, also entsteht je Datei ein
     * Eintrag im Verlauf. Dann soll er sagen, welche Datei es war - 24-mal
     * "1 Anhang/Anhänge hinzugefügt." sagt nichts.
     *
     * @param list<int> $attachmentIds
     */
    private function attachmentActivityText(array $attachmentIds): string
    {
        if (count($attachmentIds) === 1) {
            $name = Attachment::whereKey($attachmentIds[0])->value('original_name');
            if (is_string($name) && $name !== '') {
                return 'Anhang „' . $name . '“ hinzugefügt.';
            }
        }

        return count($attachmentIds) . ' Anhang/Anhänge hinzugefügt.';
    }

    public function deleteAttachment(Request $request, Response $response, array $args): Response
    {
        $taskId = (int) $args['id'];
        $attachmentId = (int) $args['attachment_id'];
        $task = Task::findOrFail($taskId);

        if (!$this->hasTaskAccess($task->project)) {
            $_SESSION['error'] = 'Zugriff verweigert.';
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        $attachment = Attachment::where('entity_type', self::ENTITY_TYPE)
            ->where('entity_id', $taskId)
            ->findOrFail($attachmentId);

        $this->attachments->deleteAttachment($attachment);

        Activity::create([
            'entity_type' => 'task',
            'entity_id'   => $task->id,
            'user_id'     => $_SESSION['user_id'],
            'action'      => 'attachment_removed',
            'description' => 'Ein Anhang wurde gelöscht.',
        ]);

        $_SESSION['success'] = 'Anhang gelöscht.';
        return $response->withHeader('Location', "/tasks/{$task->id}")->withStatus(302);
    }

    public function updateStatus(Request $request, Response $response, array $args): Response
    {
        $taskId = (int) $args['id'];
        // Die Zuständigen gleich mit: Die Entscheidung unten hängt an ihnen,
        // und ohne das Vorladen fragte sie die Beziehung einzeln nach.
        $task = Task::with('assignees')->findOrFail($taskId);

        $data = (array) $request->getParsedBody();
        if (empty($data)) {
            $json = $request->getBody()->getContents();
            $data = (array) json_decode($json, true);
        }

        // Die Aufgabenseite sendet ein Formular und erwartet die Seite zurück;
        // das Kanban-Board ruft per fetch auf und erwartet JSON.
        $fromTaskPage = ($data['return_to'] ?? null) === 'task';

        if (!$this->mayChangeTaskStatus($task)) {
            return $this->statusError($response, 'Zugriff verweigert.', 403, $fromTaskPage, '/dashboard');
        }

        $statusInput = trim(InputValidator::asString($data['status'] ?? null));
        if (empty($statusInput)) {
            return $this->statusError($response, 'Status erforderlich.', 400, $fromTaskPage, "/tasks/{$task->id}");
        }

        $newStatus = $this->validateStatus($statusInput);
        if ($newStatus !== $statusInput) {
            return $this->statusError($response, 'Ungültiger Status.', 400, $fromTaskPage, "/tasks/{$task->id}");
        }

        $oldStatus = $task->status;
        $source = $fromTaskPage ? 'die Aufgabenseite' : 'das Kanban-Board';

        if ($oldStatus !== $newStatus) {
            $this->taskWriter->changeStatus(
                $task,
                $newStatus,
                sprintf(
                    "Status von '%s' auf '%s' geändert via %s",
                    Task::STATUS_LABELS[$oldStatus] ?? $oldStatus,
                    Task::STATUS_LABELS[$newStatus] ?? $newStatus,
                    $source
                ),
                (int) $_SESSION['user_id']
            );
        }

        if ($fromTaskPage) {
            $_SESSION['success'] = $newStatus === Task::STATUS_DONE
                ? 'Aufgabe als erledigt markiert.'
                : 'Status aktualisiert.';
            return $response->withHeader('Location', "/tasks/{$task->id}")->withStatus(302);
        }

        $response->getBody()->write((string) json_encode([
            'success' => true,
            'status' => $newStatus,
            'message' => 'Status erfolgreich aktualisiert.'
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(200);
    }

    /**
     * Fehlerantwort von updateStatus: Vom Formular der Aufgabenseite kommt eine
     * Meldung auf der Zielseite zurück, vom Kanban-Board JSON.
     */
    private function statusError(
        Response $response,
        string $message,
        int $httpStatus,
        bool $fromTaskPage,
        string $redirectTo
    ): Response {
        if ($fromTaskPage) {
            $_SESSION['error'] = $message;
            return $response->withHeader('Location', $redirectTo)->withStatus(302);
        }

        $response->getBody()->write((string) json_encode(['success' => false, 'error' => $message]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($httpStatus);
    }
}
