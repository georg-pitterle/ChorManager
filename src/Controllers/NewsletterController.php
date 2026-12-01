<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\AccessDenial;
use App\Controllers\Concerns\FlashMessages;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use App\Exceptions\NewsletterAttachmentsTooLargeException;
use App\Exceptions\NewsletterWithoutRecipientsException;
use App\Models\AudienceFilterCondition;
use App\Models\Newsletter;
use App\Models\NewsletterArchive;
use App\Models\NewsletterRecipient;
use App\Models\NewsletterTemplate;
use App\Models\Project;
use App\Models\Role;
use App\Models\Event;
use App\Models\User;
use App\Newsletter\ObfuscatedEmail;
use App\Policies\NewsletterPolicy;
use App\Queries\UserQuery;
use App\Services\EntityAttachmentService;
use App\Services\EntityCleanupService;
use App\Services\EventScheduleFormatter;
use App\Services\NewsletterAttachmentService;
use App\Services\NewsletterService;
use App\Services\NewsletterLockingService;
use App\Services\NewsletterMailRenderer;
use App\Services\NewsletterRecipientService;
use App\Services\Audience\AudienceDescriber;
use App\Services\Audience\InvalidAudienceFilterException;
use App\Services\HtmlSanitizer;
use App\Services\MailQueueService;
use App\Services\NameFormatterService;
use App\Services\NewsletterPlaceholderService;
use App\Util\AppUrlResolver;
use App\Util\EnvHelper;
use App\Util\RequestFormat;
use App\Util\InputValidator;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;

class NewsletterController
{
    use AccessDenial;
    use FlashMessages;

    private Twig $view;
    private NewsletterService $newsletterService;
    private NewsletterLockingService $lockingService;
    private NewsletterRecipientService $recipientService;
    private HtmlSanitizer $htmlSanitizer;
    private LoggerInterface $logger;
    private NameFormatterService $nameFormatter;
    private NewsletterPlaceholderService $placeholderService;
    private MailQueueService $mailQueueService;
    private NewsletterMailRenderer $mailRenderer;
    private NewsletterPolicy $newsletterPolicy;
    private EntityAttachmentService $entityAttachments;
    private NewsletterAttachmentService $newsletterAttachments;
    private EntityCleanupService $cleanup;
    private UserQuery $userQuery;

    public function __construct(
        Twig $view,
        NewsletterService $newsletterService,
        NewsletterLockingService $lockingService,
        NewsletterRecipientService $recipientService,
        HtmlSanitizer $htmlSanitizer,
        LoggerInterface $logger,
        NameFormatterService $nameFormatter,
        NewsletterPlaceholderService $placeholderService,
        MailQueueService $mailQueueService,
        NewsletterMailRenderer $mailRenderer,
        NewsletterPolicy $newsletterPolicy,
        EntityAttachmentService $entityAttachments,
        NewsletterAttachmentService $newsletterAttachments,
        ?EntityCleanupService $cleanup = null,
        ?UserQuery $userQuery = null
    ) {
        $this->view = $view;
        $this->newsletterService = $newsletterService;
        $this->lockingService = $lockingService;
        $this->recipientService = $recipientService;
        $this->htmlSanitizer = $htmlSanitizer;
        $this->logger = $logger;
        $this->nameFormatter = $nameFormatter;
        $this->placeholderService = $placeholderService;
        $this->mailQueueService = $mailQueueService;
        $this->mailRenderer = $mailRenderer;
        $this->newsletterPolicy = $newsletterPolicy;
        $this->entityAttachments = $entityAttachments;
        $this->newsletterAttachments = $newsletterAttachments;
        $this->cleanup = $cleanup ?? new EntityCleanupService($entityAttachments);
        $this->userQuery = $userQuery ?? new UserQuery($nameFormatter);
    }

    /**
     * Für die Vorschau-Auswahl nur die tatsächlich aufgelösten Empfänger anbieten, sonst
     * ließe sich über den Endpunkt jede beliebige aktive Person auswählen und 403 provozieren.
     */
    private function previewRecipientsInNameOrder(Newsletter $newsletter): Collection
    {
        $recipientIds = $this->recipientService->resolveRecipients($newsletter)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        // Die Abfrage liegt in UserQuery und nicht mehr hier: Als
        // `User::query()->whereIn(...)` im Rumpf lud sie die ganze Zeile samt
        // Passwort-Hash in eine Auswahlliste der Vorlage und fiel dabei durch
        // den Wächter der Abfrageschicht hindurch
        // (UserColumnExposureFeatureTest), obwohl dessen Regel für sie genauso
        // gilt. Gelesen werden in edit.twig ohnehin nur `id` und der
        // formatierte Name.
        return $this->userQuery->getUsersByIds($recipientIds);
    }

    /**
     * Build a JSON response without relying on framework-specific helper functions.
     *
     * @param Response $response
     * @param array<string, mixed> $payload
     * @param int $status
     * @return Response
     */
    private function jsonResponse(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_UNICODE));

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }

    /**
     * Alle Projekte als Auswahl. Der Zugang zum Modul wird allein über das Recht
     * can_manage_newsletters geregelt, nicht über die Projektmitgliedschaft.
     *
     * @return \Illuminate\Support\Collection<int, Project>
     */
    private function selectableProjects()
    {
        return Project::query()->chronological()->get();
    }

    /**
     * Vorlagen für das Auswahlfeld: global zuerst, danach je Projekt.
     *
     * @return array<int, array{label: string, templates: \Illuminate\Support\Collection}>
     */
    private function groupedTemplates(): array
    {
        // Das Auswahlfeld zeigt Name und Kontext; der Mailtext der Vorlage wird
        // erst beim Laden nachgeholt - siehe NewsletterTemplate::LIST_COLUMNS.
        $templates = NewsletterTemplate::query()
            ->select(NewsletterTemplate::LIST_COLUMNS)
            ->with('project')
            ->orderBy('name')
            ->get();

        $global = $templates->filter(static fn ($template): bool => $template->project_id === null)->values();
        $groups = [];

        if ($global->isNotEmpty()) {
            $groups[] = ['label' => 'Global', 'templates' => $global];
        }

        $byProject = $templates
            ->filter(static fn ($template): bool => $template->project_id !== null)
            ->groupBy(static fn ($template): string => (string) ($template->project->name ?? 'Projekt'));

        foreach ($byProject->sortKeys() as $projectName => $projectTemplates) {
            $groups[] = ['label' => (string) $projectName, 'templates' => $projectTemplates->values()];
        }

        return $groups;
    }

    /**
     * Eine Quelle für das Verwaltungsrecht: die Policy. Der Sitzungsschlüssel
     * wurde hier zuvor ein zweites Mal selbst gelesen, obwohl dieselbe Angabe
     * schon im Konstruktor der Policy steckte.
     */
    private function canManageNewsletters(): bool
    {
        return $this->newsletterPolicy->canManage();
    }

    /**
     * Unbekannte Platzhalter melden, aber nicht entfernen: ein Tippfehler soll auffallen,
     * ohne dass Text stillschweigend verschwindet.
     *
     * @return array<int, string>
     */
    private function placeholderWarnings(string $title, string $contentHtml): array
    {
        $unknown = array_values(array_unique(array_merge(
            $this->placeholderService->findUnknownTokens($title),
            $this->placeholderService->findUnknownTokens($contentHtml)
        )));

        if ($unknown === []) {
            return [];
        }

        $tokens = implode(', ', array_map(static fn (string $key): string => '{{' . $key . '}}', $unknown));

        return ['Unbekannte Platzhalter bleiben unverändert stehen: ' . $tokens];
    }

    /**
     * Die Regel liegt in der Policy, weil sie eine zweite Leserin hat: Die
     * AttachmentAccessRegistry entscheidet damit über die Dateien des
     * Newsletters. Zwei Kopien derselben Zugriffsregel liefen auseinander,
     * sobald eine von beiden angepasst wird.
     */
    private function canViewNewsletterById(int $newsletterId): bool
    {
        return $this->newsletterPolicy->canView($newsletterId);
    }

    /**
     * Prüft, ob eine angeforderte Person tatsächlich zu den aufgelösten Empfängern dieses
     * Newsletters gehört. Nur so lässt sich verhindern, dass eine Vorschau-Route über die
     * recipient_id beliebige Nutzerdaten preisgibt.
     */
    private function isResolvedRecipientOf(Newsletter $newsletter, int $recipientId): bool
    {
        return $this->recipientService
            ->resolveRecipients($newsletter)
            ->contains(static fn ($user): bool => (int) $user->id === $recipientId);
    }

    /**
     * Sanitisiert den gespeicherten Inhalt und löst Betreff und Inhalt für eine Person auf -
     * gemeinsame Grundlage für die Anwendungs-Vorschau und das Mail-HTML der Vorschau.
     *
     * @return array{title: string, content_html: string}
     */
    private function personalizedNewsletterContent(Newsletter $newsletter, ?User $recipient, string $baseUrl): array
    {
        $sanitized = $this->htmlSanitizer->sanitizeNewsletterHtml((string) $newsletter->content_html);
        $context = $this->placeholderService->contextFor($newsletter, $baseUrl)->forBrowserView();

        return [
            'title' => $this->placeholderService->renderSubject((string) $newsletter->title, $context, $recipient),
            'content_html' => $this->placeholderService->renderHtml($sanitized, $context, $recipient),
        ];
    }

    /**
     * Adresse des eingebetteten Rahmens für preview.twig; trägt recipient_id nur weiter, wenn
     * der Parameter für diese Anfrage tatsächlich wirkt (siehe preview()).
     */
    private function previewFrameUrl(Newsletter $newsletter, bool $canManage, int $requestedRecipientId): string
    {
        $url = "/newsletters/{$newsletter->id}/preview-frame";
        if ($canManage && $requestedRecipientId > 0) {
            $url .= '?recipient_id=' . $requestedRecipientId;
        }

        return $url;
    }

    private function validateNewsletterDraftInput(array $data): array
    {
        $title = trim(InputValidator::asString($data['title'] ?? null));
        $rawContent = InputValidator::asString($data['content_html'] ?? null);
        if (ObfuscatedEmail::isPresentIn($rawContent) || ObfuscatedEmail::isPresentIn($title)) {
            return ['ok' => false, 'message' => ObfuscatedEmail::MESSAGE, 'payload' => []];
        }

        $contentHtml = $this->htmlSanitizer->sanitizeNewsletterHtml($rawContent);
        $plainContent = trim(strip_tags((string) $contentHtml));
        $hasMediaContent = (bool) preg_match('/<(img|table)\b/i', (string) $contentHtml);

        if ($title === '' || ($plainContent === '' && !$hasMediaContent)) {
            return ['ok' => false, 'message' => 'Titel und Inhalt sind Pflichtfelder.', 'payload' => []];
        }

        if (mb_strlen($title) > 255) {
            return ['ok' => false, 'message' => 'Der Titel ist zu lang (max. 255 Zeichen).', 'payload' => []];
        }

        return [
            'ok' => true,
            'message' => null,
            'payload' => [
                'title' => $title,
                'content_html' => $contentHtml,
            ],
        ];
    }

    /**
     * Empfänger sind beim Speichern freiwillig; erst der Versand verlangt
     * mindestens eine aufgelöste Person. Abgelehnt wird nur eine Zeile, die so
     * nicht gemeint sein kann (leer ohne "Alle Mitglieder", nur gelöschte Werte).
     *
     * @param array<string, mixed> $data
     * @return array{ok:bool, message:?string, payload:array{sets: list<array<string, list<int>>>, event_ids: list<int>}}
     */
    private function validateNewsletterSourcesInput(array $data): array
    {
        try {
            return ['ok' => true, 'message' => null, 'payload' => $this->recipientService->readAudience($data)];
        } catch (InvalidAudienceFilterException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage(), 'payload' => ['sets' => [], 'event_ids' => []]];
        }
    }

    /**
     * Zeilen und Auswahllisten für die Empfänger im Newsletter-Formular.
     *
     * @param array{sets: list<array<string, list<int>>>, event_ids: list<int>} $audience
     * @return array<string, mixed>
     */
    private function audienceView(array $audience): array
    {
        $describer = new AudienceDescriber($this->nameFormatter);

        return [
            'audience_rows' => $describer->describeSets($audience['sets']),
            'audience_options' => $describer->options(
                AudienceDescriber::selectedIds($audience['sets'], 'project'),
                AudienceDescriber::selectedIds($audience['sets'], 'user')
            ),
            'selected_event_ids' => $audience['event_ids'],
        ];
    }

    public function index(Request $request, Response $response): Response
    {
        $queryParams = $request->getQueryParams();
        $userId = $_SESSION['user_id'] ?? null;
        ['success' => $success, 'error' => $error] = $this->takeFlash();

        $projects = $this->selectableProjects();

        $status = InputValidator::asString($queryParams['status'] ?? Newsletter::STATUS_DRAFT);
        if (!in_array($status, Newsletter::SUPPORTED_STATUSES, true)) {
            $status = Newsletter::STATUS_DRAFT;
        }

        $recipientType = trim(InputValidator::asString($queryParams['recipient_type'] ?? null));
        // Filter nach Art der Empfänger: eine Kategorie der Zielgruppen-Zeilen oder
        // "event" für die Zielgruppe eines Termins.
        $allowedRecipientTypes = [...AudienceFilterCondition::CATEGORIES, 'event'];
        if (!in_array($recipientType, $allowedRecipientTypes, true)) {
            $recipientType = '';
        }

        // '' = alle Projekte, 'none' = ohne Projekt, sonst eine konkrete ID.
        // Unbekannte Werte fallen auf 'alle' zurück – das gilt auch für eine
        // numerische, aber nicht (mehr) existierende Projekt-Kennung, sonst
        // wirkt die Liste grundlos leer, während das Auswahlfeld mangels
        // passender Option "Alle Projekte" anzeigt.
        $projectFilter = trim(InputValidator::asString($queryParams['project_id'] ?? null));
        if ($projectFilter !== '' && $projectFilter !== 'none' && !ctype_digit($projectFilter)) {
            $projectFilter = '';
        }
        if ($projectFilter !== '' && $projectFilter !== 'none' && !$projects->contains('id', (int) $projectFilter)) {
            $projectFilter = '';
        }

        // Ohne die Spaltenliste zieht die Übersicht den ganzen Mailtext jeder
        // Zeile mit - siehe Newsletter::LIST_COLUMNS.
        $query = Newsletter::query()
            ->select(Newsletter::LIST_COLUMNS)
            ->where('status', $status)
            ->with(['createdBy', 'project']);

        if ($projectFilter === 'none') {
            $query->whereNull('project_id');
        } elseif ($projectFilter !== '') {
            $query->where('project_id', (int) $projectFilter);
        }

        if ($recipientType !== '') {
            if ($recipientType === 'event') {
                $query->whereHas('recipientSources');
            } else {
                $query->whereHas('audienceFilters.conditions', static function ($condition) use ($recipientType): void {
                    $condition->where('category', $recipientType);
                });
            }
        }

        if ($status === Newsletter::STATUS_SENT) {
            $query->orderBy('sent_at', 'desc');
        }

        $newsletters = $query->orderBy('created_at', 'desc')->get();

        return $this->view->render($response, 'newsletters/index.twig', [
            'newsletters' => $newsletters,
            'projects' => $projects,
            'project_filter' => $projectFilter,
            'status' => $status,
            'recipient_type' => $recipientType,
            'user_id' => $userId,
            'success' => $success,
            'error' => $error,
        ]);
    }

    public function archive(Request $request, Response $response): Response
    {
        $userId = $_SESSION['user_id'] ?? null;

        if (!$userId) {
            return $response->withHeader('Location', '/login')->withStatus(302);
        }

        $archives = NewsletterArchive::query()
            ->where('user_id', (int) $userId)
            ->with(['newsletter.createdBy', 'newsletter.project'])
            ->orderBy('sent_at', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        $viewer = User::find((int) $userId);
        $baseUrl = AppUrlResolver::resolveBaseUrl($request);
        $formatter = new EventScheduleFormatter();
        $now = new \DateTimeImmutable();
        $rows = [];
        foreach ($archives as $archive) {
            $newsletter = $archive->newsletter;
            if ($newsletter === null || $archive->sent_at === null) {
                continue;
            }

            // Die Liste zeigt denselben Betreff, der in der Mail angekommen ist: Ein Titel mit
            // Platzhaltern stünde sonst als "{{vorname}}: Probenplan" in der Übersicht, während
            // die Mail selbst längst den Namen trägt.
            $context = $this->placeholderService->contextFor($newsletter, $baseUrl);
            $sentAt = \DateTimeImmutable::createFromInterface($archive->sent_at);
            $rows[] = (object) [
                'newsletter_id' => (int) $newsletter->id,
                'subject' => $this->placeholderService->renderSubject((string) $newsletter->title, $context, $viewer),
                'sent_at' => $sentAt,
                'weekday' => $formatter->weekday($sentAt),
                'relative_label' => $formatter->pastRelativeLabel($sentAt, $now),
                'sender' => $newsletter->createdBy === null ? '' : $this->nameFormatter->formatPerson($newsletter->createdBy),
                'project' => $newsletter->project?->name,
            ];
        }

        return $this->view->render($response, 'newsletters/archive.twig', [
            'months' => $formatter->groupByMonth($rows, 'sent_at'),
            'total' => count($rows),
            'active_nav' => 'newsletters_archive',
            'user_id' => $userId,
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        $queryParams = $request->getQueryParams();
        $isModal = InputValidator::asString($queryParams['modal'] ?? '0') === '1';
        $projects = $this->selectableProjects();

        $projectId = !empty($queryParams['project_id']) ? (int) $queryParams['project_id'] : null;
        $project = $projectId === null ? null : $projects->firstWhere('id', $projectId);

        $events = Event::query()
            ->orderBy('starts_at', 'desc')
            ->get();
        return $this->view->render($response, 'newsletters/create.twig', [
            'project' => $project,
            'projects' => $projects,
            'events' => $events,
        ] + $this->audienceView([
            // Ein gewähltes Projekt belegt eine Zeile "Projekt: X" vor.
            'sets' => $project === null ? [] : [['project' => [(int) $project->id]]],
            'event_ids' => [],
        ]) + [
            'template_groups' => $this->groupedTemplates(),
            'is_modal' => $isModal,
        ]);
    }

    public function store(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $isModal = InputValidator::asString($data['modal'] ?? '0') === '1';
        $userId = $_SESSION['user_id'] ?? null;
        $expectsJson = RequestFormat::expectsJson($request);

        if (!$userId) {
            $this->logAccessDenied(['reason' => 'newsletter.store.no_session']);

            if ($expectsJson) {
                return $this->jsonResponse($response, ['error' => 'Zugriff verweigert.'], 403);
            }

            return $response->withStatus(403);
        }

        $projectId = null;
        if (($data['project_id'] ?? '') !== '') {
            $projectId = (int) $data['project_id'];
        }

        if ($projectId !== null && !Project::query()->where('id', $projectId)->exists()) {
            $message = 'Das gewählte Projekt existiert nicht.';
            if ($expectsJson) {
                return $this->jsonResponse($response, ['error' => $message], 422);
            }

            $_SESSION['error'] = $message;
            return $response->withHeader('Location', '/newsletters/create')->withStatus(302);
        }

        $validation = $this->validateNewsletterDraftInput($data);
        if (!$validation['ok']) {
            $message = (string) ($validation['message'] ?? 'Ungültige Eingabedaten.');

            if ($expectsJson) {
                return $this->jsonResponse($response, ['error' => $message], 422);
            }

            $_SESSION['error'] = $message;
            return $response
                ->withHeader(
                    'Location',
                    '/newsletters/create' . ($projectId !== null ? '?project_id=' . $projectId : '')
                )
                ->withStatus(302);
        }

        $sourceValidation = $this->validateNewsletterSourcesInput($data);
        if (!$sourceValidation['ok']) {
            $message = (string) ($sourceValidation['message'] ?? 'Ungültige Empfängerquellen.');

            if ($expectsJson) {
                return $this->jsonResponse($response, ['error' => $message], 422);
            }

            $_SESSION['error'] = $message;
            return $response
                ->withHeader(
                    'Location',
                    '/newsletters/create' . ($projectId !== null ? '?project_id=' . $projectId : '')
                )
                ->withStatus(302);
        }

        $newsletter = Newsletter::create([
            'project_id' => $projectId,
            'title' => $validation['payload']['title'],
            'content_html' => $validation['payload']['content_html'],
            'status' => Newsletter::STATUS_DRAFT,
            'created_by' => $userId,
        ]);

        $this->recipientService->setAudience(
            $newsletter,
            $sourceValidation['payload']['sets'],
            $sourceValidation['payload']['event_ids']
        );

        $warnings = $this->placeholderWarnings(
            (string) $validation['payload']['title'],
            (string) $validation['payload']['content_html']
        );

        // Dateien aus dem Anlegen-Formular: Der Entwurf steht bereits, eine abgelehnte Datei
        // verwirft ihn nicht, sondern kommt als Warnung zurück. Der Zustellweg wird wie im
        // Editor aus der Größe vorbelegt.
        $upload = $this->entityAttachments->storeUploads(
            $request->getUploadedFiles()['attachments'] ?? null,
            NewsletterAttachmentService::ENTITY_TYPE,
            (int) $newsletter->id,
            fn (int $size): array => ['delivery_mode' => $this->newsletterAttachments->suggestMode($size)]
        );
        if ($upload['error'] !== null) {
            $warnings[] = $upload['error'];
        }

        // Der einzige verlinkte Weg zum Anlegen ist der Modal-Dialog: Der Client lädt den
        // Editor per Anfrage in denselben Dialog nach, ohne Seitenwechsel. layout_modal.twig
        // bindet den Session-Meldungsbereich gar nicht ein, eine Sitzungswarnung würde dort
        // also nie erscheinen. Die Warnung läuft deshalb ausschließlich über dieses JSON-Feld;
        // das Frontend zeigt sie an, nachdem der nachgeladene Editor bereit ist.
        return $this->jsonResponse($response, [
            'id' => $newsletter->id,
            'redirect' => "/newsletters/{$newsletter->id}/edit" . ($isModal ? '?modal=1' : ''),
            'warnings' => $warnings,
        ], 201);
    }

    public function edit(Request $request, Response $response): Response
    {
        $id = (int)$request->getAttribute('id');
        $queryParams = $request->getQueryParams();
        $isModal = InputValidator::asString($queryParams['modal'] ?? '0') === '1';
        $userId = $_SESSION['user_id'] ?? null;
        $projects = $this->selectableProjects();

        $newsletter = Newsletter::find($id);
        if (!$newsletter) {
            return $response->withStatus(404);
        }

        $canEdit = $this->lockingService->canEdit($newsletter, $userId);

        // Zwischen der Prüfung und dem Setzen der Sperre liegt ein Zeitfenster, in
        // dem jemand anderes zugreifen kann. Erst der Rückgabewert von
        // acquireLock() bestätigt, dass die Sperre wirklich bei dieser Person liegt.
        $hasLock = $canEdit && $this->lockingService->acquireLock($newsletter, $userId);

        if (!$hasLock) {
            $newsletter->refresh();
            $lockedByUser = User::find($newsletter->locked_by);
            return $this->view->render($response->withStatus(423), 'newsletters/locked.twig', [
                'newsletter' => $newsletter,
                'locked_by_user' => $lockedByUser,
                'is_modal' => $isModal,
                'can_force_unlock' => $this->canForceUnlock(),
            ]);
        }

        $project = $newsletter->project;
        $events = Event::query()
            ->orderBy('starts_at', 'desc')
            ->get();
        $previewRecipients = $this->previewRecipientsInNameOrder($newsletter);

        return $this->view->render($response, 'newsletters/edit.twig', [
            'newsletter' => $newsletter,
            'project' => $project,
            'projects' => $projects,
            'events' => $events,
            'preview_recipients' => $previewRecipients,
        ] + $this->audienceView($this->recipientService->audienceOf($newsletter)) + [
            'attachments' => $this->newsletterAttachments->metadataFor((int) $newsletter->id),
            'attached_total' => $this->newsletterAttachments->attachedTotalBytes((int) $newsletter->id),
            'max_attached_total' => NewsletterAttachmentService::MAX_ATTACHED_TOTAL,
            'template_groups' => $this->groupedTemplates(),
            'is_modal' => $isModal,
        ]);
    }

    public function update(Request $request, Response $response): Response
    {
        $id = (int)$request->getAttribute('id');
        $data = (array) $request->getParsedBody();
        $userId = $_SESSION['user_id'] ?? null;

        $newsletter = Newsletter::find($id);
        if (!$newsletter) {
            return $response->withStatus(404);
        }

        if (!$this->lockingService->isLockedBy($newsletter, $userId)) {
            return $this->jsonResponse($response, ['error' => 'Newsletter ist nicht für diese Sitzung gesperrt.'], 403);
        }

        $projectId = null;
        if (($data['project_id'] ?? '') !== '') {
            $projectId = (int) $data['project_id'];
        }

        if ($projectId !== null && !Project::query()->where('id', $projectId)->exists()) {
            return $this->jsonResponse($response, ['error' => 'Das gewählte Projekt existiert nicht.'], 422);
        }

        $validation = $this->validateNewsletterDraftInput($data);
        if (!$validation['ok']) {
            $message = (string) ($validation['message'] ?? 'Ungültige Eingabedaten.');
            return $this->jsonResponse($response, ['error' => $message], 422);
        }

        $sourceValidation = $this->validateNewsletterSourcesInput($data);
        if (!$sourceValidation['ok']) {
            $message = (string) ($sourceValidation['message'] ?? 'Ungültige Empfängerquellen.');
            return $this->jsonResponse($response, ['error' => $message], 422);
        }

        $newsletter->update([
            'project_id' => $projectId,
            'title' => $validation['payload']['title'],
            'content_html' => $validation['payload']['content_html'],
        ]);

        $this->recipientService->setAudience(
            $newsletter,
            $sourceValidation['payload']['sets'],
            $sourceValidation['payload']['event_ids']
        );

        $warnings = $this->placeholderWarnings(
            (string) $validation['payload']['title'],
            (string) $validation['payload']['content_html']
        );

        $suppressFlash = InputValidator::asString($data['suppress_flash'] ?? '0') === '1';
        $isModalRequest = InputValidator::asString($data['is_modal'] ?? '0') === '1';
        if (!$suppressFlash) {
            $_SESSION['success'] = 'Newsletter gespeichert';

            // Nur der Modal-Weg schließt den Dialog nach dem Speichern und lädt die Seite über
            // window.location.reload() neu, statt die Warnung selbst über dieses JSON anzuzeigen
            // (siehe newsletters-edit.js). Nur dort trägt die Sitzung die Warnung bis zum nächsten
            // Aufruf; auf dem klassischen Seitenaufruf zeigt der Editor sie bereits selbst an, eine
            // zusätzliche Sitzungswarnung würde dort verspätet ein zweites Mal auftauchen.
            if ($isModalRequest && $warnings !== []) {
                $_SESSION['warning'] = implode(' ', $warnings);
            }
        }

        return $this->jsonResponse($response, [
            'success' => true,
            'message' => 'Newsletter gespeichert',
            'warnings' => $warnings,
        ]);
    }

    public function resolveRecipientsPreview(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();

        $validation = $this->validateNewsletterSourcesInput($data);
        if (!$validation['ok']) {
            return $this->jsonResponse($response, [
                'errors' => [(string) ($validation['message'] ?? 'Ungültige Empfängerquellen.')],
            ], 422);
        }

        $count = $this->recipientService
            ->resolveFor($validation['payload']['sets'], $validation['payload']['event_ids'])
            ->count();

        return $this->jsonResponse($response, ['count' => $count]);
    }

    public function preview(Request $request, Response $response): Response
    {
        $id = (int)$request->getAttribute('id');
        $queryParams = $request->getQueryParams();
        $isModal = InputValidator::asString($queryParams['modal'] ?? '0') === '1';
        $userId = $_SESSION['user_id'] ?? null;

        if (!$this->canViewNewsletterById($id)) {
            return $response->withStatus(403);
        }

        $canManage = $this->canManageNewsletters();
        $newsletter = Newsletter::find($id);

        if (!$newsletter) {
            return $response->withStatus(404);
        }

        // Wer liest, liest auf der eigenen Leseseite (read()). Hierher führen noch die Links
        // aus früher versendeten Mails und das Archiv ohne JavaScript; der Lesedialog des
        // Archivs (modal=1) braucht dagegen weiter den Lesebereich dieser Seite.
        $isReader = !$canManage || InputValidator::asString($queryParams['reader'] ?? '0') === '1';
        if ($isReader && !$isModal) {
            return $response->withHeader('Location', "/newsletters/{$newsletter->id}/read")->withStatus(302);
        }

        $requestedRecipientId = (int) ($queryParams['recipient_id'] ?? 0);
        $viewer = $userId === null ? null : User::find((int) $userId);
        $previewRecipient = $viewer;
        $isOwnData = true;

        // Fremde Empfängerdaten darf nur sehen, wer den Newsletter verwaltet, und auch
        // dann nur für Personen, die tatsächlich zu den Empfängern zählen. Ohne diese
        // Prüfung würde die Route beliebige Nutzerdaten preisgeben.
        if ($canManage && $requestedRecipientId > 0) {
            if (!$this->isResolvedRecipientOf($newsletter, $requestedRecipientId)) {
                return $response->withStatus(403);
            }

            $previewRecipient = User::find($requestedRecipientId);
            $isOwnData = false;
        }

        $baseUrl = AppUrlResolver::resolveBaseUrl($request);
        $rendered = $this->personalizedNewsletterContent($newsletter, $previewRecipient, $baseUrl);

        return $this->view->render($response, 'newsletters/preview.twig', [
            'newsletter' => $newsletter,
            'is_reader' => $isReader,
            'status_label' => $newsletter->isSent() ? 'Versendet' : 'Entwurf',
            'preview_title' => $rendered['title'],
            'preview_frame_url' => $this->previewFrameUrl($newsletter, $canManage, $requestedRecipientId),
            'preview_recipient_name' => $previewRecipient === null
                ? ''
                : $this->nameFormatter->formatPerson($previewRecipient),
            'preview_is_own_data' => $isOwnData,
            // Verlinkte Dateien stehen im Mail-Rahmen; angehängte hat nur die Mail selbst, und
            // ohne diese Liste sähe man in Vorschau und Archiv nicht, dass etwas dranhing.
            'attached_files' => $this->newsletterAttachments->metadataFor(
                (int) $newsletter->id,
                NewsletterAttachmentService::MODE_ATTACH
            ),
            'can_manage_newsletters' => $canManage,
            'is_modal' => $isModal,
        ]);
    }

    /**
     * Die Leseseite hinter "Im Browser ansehen": die Mail ganzseitig, ohne App-Gerüst und ohne
     * eingebetteten Rahmen - so, wie sie im Postfach ankam, nur größer. Gelesen wird immer mit
     * den eigenen Daten, auch mit Verwaltungsrecht; fremde Empfängerdaten zeigt nur die
     * Verwaltungs-Vorschau. Dieselbe Berechtigungsprüfung wie preview().
     */
    public function read(Request $request, Response $response): Response
    {
        $id = (int) $request->getAttribute('id');
        $userId = $_SESSION['user_id'] ?? null;

        if (!$this->canViewNewsletterById($id)) {
            return $response->withStatus(403);
        }

        $newsletter = Newsletter::find($id);
        if (!$newsletter) {
            return $response->withStatus(404);
        }

        $viewer = $userId === null ? null : User::find((int) $userId);
        $baseUrl = AppUrlResolver::resolveBaseUrl($request);
        $rendered = $this->personalizedNewsletterContent($newsletter, $viewer, $baseUrl);

        // Maßgeblich ist, wann der Newsletter bei dieser Person ankam. Wer verwaltet und ihn
        // nicht selbst bekommen hat, sieht den Versandzeitpunkt des Newsletters.
        $sentAt = $userId === null ? null : NewsletterArchive::query()
            ->where('newsletter_id', (int) $newsletter->id)
            ->where('user_id', (int) $userId)
            ->value('sent_at');
        $sentAt ??= $newsletter->sent_at;

        $html = $this->mailRenderer->renderReadingPage(
            $newsletter,
            $rendered['title'],
            $rendered['content_html'],
            $baseUrl,
            linkedFiles: $this->newsletterAttachments->linkedFiles((int) $newsletter->id, $baseUrl),
            attachedFiles: $this->newsletterAttachments->metadataFor(
                (int) $newsletter->id,
                NewsletterAttachmentService::MODE_ATTACH
            ),
            sentAt: $sentAt === null ? null : (string) $sentAt
        );

        $response->getBody()->write($html);

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withStatus(200);
    }

    /**
     * Schreibgeschützte Ansicht eines Newsletters: Ein versendeter lässt sich nicht mehr
     * bearbeiten, seine Einstellungen müssen aber nachschlagbar bleiben - und aus einem
     * gelungenen Versand soll sich eine Vorlage ziehen lassen.
     */
    public function details(Request $request, Response $response): Response
    {
        if (!$this->canManageNewsletters()) {
            return $response->withStatus(403);
        }

        $id = (int) $request->getAttribute('id');
        $newsletter = Newsletter::find($id);

        if (!$newsletter) {
            return $response->withStatus(404);
        }

        $queryParams = $request->getQueryParams();

        return $this->view->render($response, 'newsletters/details.twig', [
            'newsletter' => $newsletter,
            'project' => $newsletter->project,
            'recipient_source_groups' => $this->describeRecipientSources($newsletter),
            'is_modal' => InputValidator::asString($queryParams['modal'] ?? '0') === '1',
        ]);
    }

    /**
     * Beschreibt die Empfängerquellen mit lesbaren Namen statt roher Kennungen. Eine
     * inzwischen gelöschte Quelle wird ausgewiesen statt stillschweigend weggelassen, sonst
     * sähe ein versendeter Newsletter im Rückblick nach weniger Empfängern aus, als er hatte.
     *
     * @return array<int, array{label: string, names: array<int, string>}>
     */
    private function describeRecipientSources(Newsletter $newsletter): array
    {
        $audience = $this->recipientService->audienceOf($newsletter);
        $groups = [];

        if ($audience['sets'] !== []) {
            $describer = new AudienceDescriber($this->nameFormatter);
            $groups[] = [
                'label' => 'Zielgruppen',
                'names' => array_map(static fn (array $set): string => $describer->summarize($set), $audience['sets']),
            ];
        }

        if ($audience['event_ids'] !== []) {
            $titles = Event::query()->whereIn('id', $audience['event_ids'])->pluck('title', 'id')->all();
            $names = [];
            foreach ($audience['event_ids'] as $eventId) {
                $names[] = (string) ($titles[$eventId] ?? 'Nicht mehr vorhanden (#' . $eventId . ')');
            }
            sort($names);
            $groups[] = ['label' => 'Zielgruppe eines Termins', 'names' => $names];
        }

        return $groups;
    }

    /**
     * Liefert das vollständige Mail-HTML eines gespeicherten Newsletters unmittelbar aus -
     * denselben Rahmen (Logo, Kopfbereich, Akzentlinie, Fußbereich) wie beim Versand und bei
     * der Testmail. Dient preview.twig als Quelle des eingebetteten Rahmens, deshalb dieselbe
     * Berechtigungsprüfung wie preview() selbst: Wer weder das Recht zum Verwalten von
     * Newslettern hat noch einen eigenen Archiveintrag zu diesem Newsletter, bekommt nichts, und
     * der recipient_id-Parameter wirkt nur mit Verwaltungsrecht und nur für tatsächlich
     * aufgelöste Empfänger.
     */
    public function previewFrame(Request $request, Response $response): Response
    {
        $id = (int) $request->getAttribute('id');
        $userId = $_SESSION['user_id'] ?? null;

        if (!$this->canViewNewsletterById($id)) {
            return $response->withStatus(403);
        }

        $canManage = $this->canManageNewsletters();
        $newsletter = Newsletter::find($id);
        if (!$newsletter) {
            return $response->withStatus(404);
        }

        $queryParams = $request->getQueryParams();
        $requestedRecipientId = (int) ($queryParams['recipient_id'] ?? 0);
        $viewer = $userId === null ? null : User::find((int) $userId);
        $previewRecipient = $viewer;

        if ($canManage && $requestedRecipientId > 0) {
            if (!$this->isResolvedRecipientOf($newsletter, $requestedRecipientId)) {
                return $response->withStatus(403);
            }

            $previewRecipient = User::find($requestedRecipientId);
        }

        $baseUrl = AppUrlResolver::resolveBaseUrl($request);
        $rendered = $this->personalizedNewsletterContent($newsletter, $previewRecipient, $baseUrl);
        // Wer diese Vorschau ansieht, ist bereits in der Browser-Ansicht: Der Fußzeilen-Link
        // "Diesen Newsletter im Browser ansehen" entfällt daher hier, siehe
        // NewsletterMailRenderer::renderHtml().
        $mailHtml = $this->mailRenderer->renderHtml(
            $newsletter,
            $rendered['title'],
            $rendered['content_html'],
            $baseUrl,
            includeBrowseLink: false,
            linkedFiles: $this->newsletterAttachments->linkedFiles((int) $newsletter->id, $baseUrl)
        );

        $response->getBody()->write($mailHtml);

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withStatus(200);
    }

    /**
     * Rendert den noch nicht gespeicherten Editor-Inhalt mit den Daten eines Empfängers und
     * liefert dabei denselben vollständigen Mail-Rahmen wie previewFrame() - der Aufrufer setzt
     * das Ergebnis unmittelbar als Inhalt eines eingebetteten Rahmens ein.
     */
    public function previewRender(Request $request, Response $response): Response
    {
        if (!$this->canManageNewsletters()) {
            $this->logAccessDenied(['reason' => 'newsletter.preview_render.forbidden']);

            return $this->jsonResponse($response, ['error' => 'Zugriff verweigert.'], 403);
        }

        $id = (int) $request->getAttribute('id');
        $newsletter = Newsletter::find($id);
        if (!$newsletter) {
            return $this->jsonResponse($response, ['error' => 'Newsletter wurde nicht gefunden.'], 404);
        }

        $data = (array) $request->getParsedBody();
        $requestedRecipientId = (int) ($data['recipient_id'] ?? 0);
        $userId = $_SESSION['user_id'] ?? null;
        $recipient = $userId === null ? null : User::find((int) $userId);

        if ($requestedRecipientId > 0) {
            if (!$this->isResolvedRecipientOf($newsletter, $requestedRecipientId)) {
                return $this->jsonResponse($response, ['error' => 'Unbekannter Empfänger.'], 403);
            }

            $recipient = User::find($requestedRecipientId);
        }

        $baseUrl = AppUrlResolver::resolveBaseUrl($request);
        $context = $this->placeholderService->contextFor($newsletter, $baseUrl)->forBrowserView();
        $sanitized = $this->htmlSanitizer->sanitizeNewsletterHtml(InputValidator::asString($data['content_html'] ?? null));

        $subject = $this->placeholderService->renderSubject(
            trim(InputValidator::asString($data['title'] ?? null)),
            $context,
            $recipient
        );
        $contentHtml = $this->placeholderService->renderHtml($sanitized, $context, $recipient);
        // Wer diese Vorschau ansieht, ist bereits in der Browser-Ansicht: Der Fußzeilen-Link
        // "Diesen Newsletter im Browser ansehen" entfällt daher hier, siehe
        // NewsletterMailRenderer::renderHtml().
        $mailHtml = $this->mailRenderer->renderHtml(
            $newsletter,
            $subject,
            $contentHtml,
            $baseUrl,
            includeBrowseLink: false,
            linkedFiles: $this->newsletterAttachments->linkedFiles((int) $newsletter->id, $baseUrl)
        );

        $response->getBody()->write($mailHtml);

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withStatus(200);
    }

    /**
     * Antwort für einen Versandversuch an einem Newsletter, den gerade jemand
     * anderes bearbeitet - je nach Aufrufer als Flash-Redirect oder als JSON.
     */
    private function lockedElsewhereResponse(
        Response $response,
        Newsletter $newsletter,
        bool $expectsJson
    ): Response {
        $message = 'Newsletter wird gerade von einer anderen Person bearbeitet und kann derzeit nicht versendet werden.';

        if (!$expectsJson) {
            $_SESSION['error'] = $message;
            return $response->withHeader(
                'Location',
                "/newsletters?project_id={$newsletter->project_id}&status=" . Newsletter::STATUS_DRAFT
            )
                ->withStatus(302);
        }

        return $this->jsonResponse($response, ['error' => $message], 409);
    }

    public function send(Request $request, Response $response): Response
    {
        $id = (int)$request->getAttribute('id');
        $userId = $_SESSION['user_id'] ?? null;
        $expectsJson = RequestFormat::expectsJson($request);

        $newsletter = Newsletter::find($id);
        if (!$newsletter || !$newsletter->isDraft()) {
            if (!$expectsJson) {
                $_SESSION['error'] = 'Newsletter-Entwurf wurde nicht gefunden.';
                return $response->withHeader('Location', '/newsletters?status=' . Newsletter::STATUS_DRAFT)
                    ->withStatus(302);
            }

            return $response->withStatus(404);
        }

        if ($this->lockingService->isLockedByOther($newsletter, $userId)) {
            return $this->lockedElsewhereResponse($response, $newsletter, $expectsJson);
        }

        // Der Stand von der Prüfung oben ist einen Moment alt. Ist die Sperre
        // inzwischen an jemand anderen gegangen, meldet acquireLock() false -
        // dann darf hier nichts mehr versendet werden. Der Aufruf steht auch dann
        // hier, wenn die Sperre schon dieser Sitzung gehört: er verlängert sie
        // über den Versand hinweg.
        if (!$this->lockingService->acquireLock($newsletter, (int) $userId)) {
            return $this->lockedElsewhereResponse($response, $newsletter, $expectsJson);
        }

        $warnings = $this->placeholderWarnings(
            (string) $newsletter->title,
            (string) $newsletter->content_html
        );

        try {
            $recipientCount = $this->newsletterService->send(
                $newsletter,
                $userId,
                AppUrlResolver::resolveBaseUrl($request)
            );
            if (EnvHelper::readBool('DISABLE_MAIL_SEND', true)) {
                $_SESSION['success'] = "[Dev-Modus] Mailversand deaktiviert – {$recipientCount} Mail(s) wären versendet worden.";
            } else {
                $_SESSION['success'] = 'Newsletter versendet';
            }

            if ($warnings !== []) {
                $_SESSION['warning'] = implode(' ', $warnings);
            }

            if ($expectsJson) {
                return $this->jsonResponse($response, [
                    'success' => true,
                    'redirect' => "/newsletters?project_id={$newsletter->project_id}&status=" . Newsletter::STATUS_SENT,
                ]);
            }
        } catch (NewsletterWithoutRecipientsException $e) {
            $message = $e->getMessage();
            $this->logger->info(
                'Newsletter send blocked without recipients.',
                [
                    'event' => 'newsletter.send.blocked_without_recipients',
                    'newsletter_id' => $id,
                    'user_id' => is_numeric($userId) ? (int) $userId : null,
                ]
            );

            if (!$expectsJson) {
                $_SESSION['error'] = $message;
                return $response
                    ->withHeader('Location', '/newsletters?status=' . Newsletter::STATUS_DRAFT)
                    ->withStatus(302);
            }

            return $this->jsonResponse($response, ['error' => $message], 422);
        } catch (NewsletterAttachmentsTooLargeException $e) {
            // Eigener Zweig vor dem allgemeinen: Die Meldung nennt die Größen und
            // den Ausweg. Unter "Fehler beim Versand." wüsste die Redaktion nicht,
            // dass ein Umschalten auf "In der Mail verlinken" genügt.
            $message = $e->getMessage();
            $this->logger->info(
                'Newsletter send blocked by attachment size.',
                [
                    'event' => 'newsletter.send.blocked_attachments_too_large',
                    'newsletter_id' => $id,
                    'user_id' => is_numeric($userId) ? (int) $userId : null,
                ]
            );

            if (!$expectsJson) {
                $_SESSION['error'] = $message;
                return $response
                    ->withHeader('Location', "/newsletters/{$id}/edit")
                    ->withStatus(302);
            }

            return $this->jsonResponse($response, ['error' => $message], 422);
        } catch (\Exception $e) {
            $this->logger->error(
                'Newsletter send failed.',
                [
                    'event' => 'newsletter.send.failed',
                    'newsletter_id' => $id,
                    'user_id' => is_numeric($userId) ? (int) $userId : null,
                    'exception' => $e,
                ]
            );
            $message = 'Fehler beim Versand.';
            if (!$expectsJson) {
                $_SESSION['error'] = $message;
                return $response->withHeader(
                    'Location',
                    "/newsletters?project_id={$newsletter->project_id}&status=" . Newsletter::STATUS_DRAFT
                )
                    ->withStatus(302);
            }

            $_SESSION['error'] = $message;
            return $this->jsonResponse($response, ['error' => $message], 500);
        } finally {
            // Die Sperre erst nach dem Versand freigeben. Wird sie vorher gelöst,
            // kann ein zweiter Request den Entwurf mitten im laufenden Versand
            // übernehmen.
            $this->lockingService->releaseLock($newsletter);
        }

        return $response->withHeader(
            'Location',
            "/newsletters?project_id={$newsletter->project_id}&status=" . Newsletter::STATUS_SENT
        )
            ->withStatus(302);
    }

    public function checkLock(Request $request, Response $response): Response
    {
        $id = (int)$request->getAttribute('id');
        $userId = $_SESSION['user_id'] ?? null;

        $newsletter = Newsletter::find($id);
        if (!$newsletter) {
            return $response->withStatus(404);
        }

        if (!$this->lockingService->hasActiveLock($newsletter)) {
            return $this->jsonResponse($response, [
                'locked' => false,
            ]);
        }

        $lockedByUser = User::find($newsletter->locked_by);

        return $this->jsonResponse($response, [
            'locked' => true,
            'locked_by_user' => $lockedByUser
                ? $this->nameFormatter->formatPerson($lockedByUser)
                : 'Unknown',
            'locked_at' => $newsletter->locked_at->format('Y-m-d H:i:s'),
            'is_me' => $newsletter->locked_by === $userId,
        ]);
    }

    /**
     * Die Sperre verlängern, solange das Bearbeitungsfenster offen ist.
     *
     * Gesetzt wurde sie bisher nur beim Öffnen der Seite und lief nach einer
     * halben Stunde ab. Der Editor fragte zwar regelmäßig nach, aber nur lesend -
     * wer länger als die Frist an einem Newsletter schrieb, ohne zu speichern,
     * verlor seinen Anspruch still, und jemand anderes konnte übernehmen.
     *
     * Bewusst ein eigener POST-Endpunkt und nicht ein Schreibzugriff in
     * checkLock(): Eine Abfrage darf nichts verändern, darüber wacht
     * ServiceLayerReviewDecisionsFeatureTest.
     *
     * acquireLock() entscheidet wie überall sonst - eine gültige fremde Sperre
     * lässt sich damit nicht an sich reissen.
     */
    public function renewLock(Request $request, Response $response): Response
    {
        $id = (int) $request->getAttribute('id');
        $userId = $_SESSION['user_id'] ?? null;

        $newsletter = Newsletter::find($id);
        if (!$newsletter) {
            return $response->withStatus(404);
        }

        if ($userId === null || !$this->lockingService->acquireLock($newsletter, (int) $userId)) {
            return $this->jsonResponse($response, ['renewed' => false], 409);
        }

        return $this->jsonResponse($response, ['renewed' => true]);
    }

    public function releaseLock(Request $request, Response $response): Response
    {
        $id = (int)$request->getAttribute('id');
        $userId = $_SESSION['user_id'] ?? null;

        $newsletter = Newsletter::find($id);
        if (!$newsletter) {
            return $response->withStatus(404);
        }

        if ($this->lockingService->isLockedBy($newsletter, $userId)) {
            $this->lockingService->releaseLock($newsletter);
        }

        return $this->jsonResponse($response, ['released' => true]);
    }

    /**
     * Hebt eine fremde Sperre auf - nur mit dem höchsten Rollen-Level.
     *
     * Für den Fall, dass jemand den Editor offen gelassen hat und nicht
     * erreichbar ist: Ohne diesen Weg wartete die Redaktion, bis die Sperre nach
     * 30 Minuten ohne Lebenszeichen verfällt - und solange das Fenster offen
     * bleibt, verlängert der Editor sie von selbst, sie verfällt also nie.
     *
     * Danach geht es in den Editor, der die Sperre für die aufhebende Person
     * setzt. Der Editor der bisherigen Person merkt das bei seiner nächsten
     * Abfrage und meldet, wer jetzt bearbeitet; ungespeichert ist dort höchstens
     * der Stand seit dem letzten automatischen Speichern.
     */
    public function forceUnlock(Request $request, Response $response): Response
    {
        $id = (int) $request->getAttribute('id');
        $expectsJson = RequestFormat::expectsJson($request);
        $data = (array) $request->getParsedBody();
        $isModal = InputValidator::asString($data['is_modal'] ?? '0') === '1';

        $newsletter = Newsletter::find($id);
        if (!$newsletter || !$newsletter->isDraft()) {
            return $response->withStatus(404);
        }

        if (!$this->canForceUnlock()) {
            $message = 'Eine fremde Sperre kann nur aufheben, wer das höchste Rollen-Level hat.';
            if ($expectsJson) {
                return $this->jsonResponse($response, ['error' => $message], 403);
            }

            $_SESSION['error'] = $message;
            return $response->withHeader('Location', "/newsletters/{$id}/edit")->withStatus(302);
        }

        $previousHolder = $newsletter->locked_by === null ? null : (int) $newsletter->locked_by;
        $this->lockingService->releaseLock($newsletter);

        $this->logger->info('Newsletter lock force-released.', [
            'event' => 'newsletter.lock.force_released',
            'newsletter_id' => $id,
            'previous_holder_id' => $previousHolder,
            'user_id' => (int) ($_SESSION['user_id'] ?? 0),
        ]);

        $target = "/newsletters/{$id}/edit";
        if ($expectsJson) {
            return $this->jsonResponse($response, ['redirect' => $target . ($isModal ? '?modal=1' : '')]);
        }

        $_SESSION['success'] = 'Sperre aufgehoben. Du bearbeitest den Newsletter jetzt selbst.';
        return $response->withHeader('Location', $target)->withStatus(302);
    }

    private function canForceUnlock(): bool
    {
        return (int) ($_SESSION['role_level'] ?? 0) >= Role::MAX_HIERARCHY_LEVEL;
    }

    /**
     * Platzhalter-Registry für die Auswahlliste im Editor.
     */
    public function placeholders(Request $request, Response $response): Response
    {
        if (!$this->canManageNewsletters()) {
            $this->logAccessDenied(['reason' => 'newsletter.placeholders.forbidden']);

            return $this->jsonResponse($response, ['error' => 'Zugriff verweigert.'], 403);
        }

        $placeholders = [];
        foreach ($this->placeholderService->definitions() as $definition) {
            $placeholders[] = [
                'key' => $definition->key,
                'token' => '{{' . $definition->key . '}}',
                'label' => $definition->label,
                'description' => $definition->description,
                'scope' => $definition->scope,
                'example' => $definition->example,
            ];
        }

        return $this->jsonResponse($response, ['placeholders' => $placeholders]);
    }

    /**
     * Schickt den aktuellen Editor-Stand als Testmail an die eigene Adresse.
     * Die Zieladresse stammt aus der Sitzung, nie aus dem Request.
     */
    public function testMail(Request $request, Response $response): Response
    {
        if (!$this->canManageNewsletters()) {
            $this->logAccessDenied(['reason' => 'newsletter.test_mail.forbidden']);

            return $this->jsonResponse($response, ['error' => 'Zugriff verweigert.'], 403);
        }

        $id = (int) $request->getAttribute('id');
        $newsletter = Newsletter::find($id);
        if (!$newsletter) {
            return $this->jsonResponse($response, ['error' => 'Newsletter wurde nicht gefunden.'], 404);
        }

        $userId = $_SESSION['user_id'] ?? null;
        $sender = $userId === null ? null : User::find((int) $userId);
        $senderEmail = trim((string) ($sender->email ?? ''));

        if ($sender === null || filter_var($senderEmail, FILTER_VALIDATE_EMAIL) === false) {
            return $this->jsonResponse($response, ['error' => 'Keine gültige eigene E-Mail-Adresse.'], 422);
        }

        if ($this->lockingService->isLockedByOther($newsletter, $userId)) {
            return $this->jsonResponse(
                $response,
                ['error' => 'Newsletter wird gerade von einer anderen Person bearbeitet.'],
                409
            );
        }

        $data = (array) $request->getParsedBody();
        $baseUrl = AppUrlResolver::resolveBaseUrl($request);
        $context = $this->placeholderService->contextFor($newsletter, $baseUrl);
        $sanitized = $this->htmlSanitizer->sanitizeNewsletterHtml(InputValidator::asString($data['content_html'] ?? null));

        $subject = $this->placeholderService->renderSubject(
            trim(InputValidator::asString($data['title'] ?? null)),
            $context,
            $sender
        );
        $personalizedContent = $this->placeholderService->renderHtml($sanitized, $context, $sender);

        $this->mailQueueService->enqueueNewsletterTestMail(
            recipientEmail: $senderEmail,
            subject: $subject,
            bodyHtml: $this->mailRenderer->renderHtml(
                $newsletter,
                $subject,
                $personalizedContent,
                $baseUrl,
                true,
                $this->newsletterAttachments->linkedFiles((int) $newsletter->id, $baseUrl)
            ),
            newsletterId: (int) $newsletter->id
        );

        $this->logger->info('Newsletter test mail enqueued.', [
            'event' => 'newsletter.test_mail.enqueued',
            'newsletter_id' => (int) $newsletter->id,
            'user_id' => (int) $sender->id,
        ]);

        return $this->jsonResponse($response, [
            'success' => true,
            'message' => 'Testmail wurde eingereiht.',
        ]);
    }

    public function deleteDraft(Request $request, Response $response): Response
    {
        $id = (int)$request->getAttribute('id');
        $userId = $_SESSION['user_id'] ?? null;

        $newsletter = Newsletter::find($id);
        if (!$newsletter || !$newsletter->isDraft()) {
            return $response->withStatus(404);
        }

        if ($this->lockingService->isLockedByOther($newsletter, $userId)) {
            $_SESSION['error'] =
                'Newsletter-Entwurf wird gerade von einer anderen Person bearbeitet und kann derzeit nicht gelöscht werden.';
            return $response->withHeader(
                'Location',
                "/newsletters?project_id={$newsletter->project_id}&status=" . Newsletter::STATUS_DRAFT
            )
                ->withStatus(302);
        }

        // Die Dateien des Entwurfs hängen über entity_type/entity_id und
        // tragen keinen Fremdschlüssel - ohne diese Zeile blieben sie als
        // unerreichbare BLOB-Zeilen liegen.
        $this->cleanup->purgeForEntity(NewsletterAttachmentService::ENTITY_TYPE, (int) $newsletter->id);
        NewsletterRecipient::where('newsletter_id', $newsletter->id)->delete();
        $newsletter->delete();
        $_SESSION['success'] = 'Newsletter-Entwurf gelöscht';

        return $response->withHeader(
            'Location',
            "/newsletters?project_id={$newsletter->project_id}&status=" . Newsletter::STATUS_DRAFT
        )
            ->withStatus(302);
    }

    /**
     * Gemeinsamer Vorlauf der drei Anhang-Aktionen: Newsletter vorhanden, Recht
     * vorhanden, und noch ein Entwurf.
     *
     * Der Status steht bewusst in dieser Prüfung und nicht nur in der
     * Oberfläche: Ein versendeter Newsletter darf seine Dateien nicht mehr
     * verlieren, sonst zeigen die Links in bereits zugestellten Mails ins Leere.
     * Aus demselben Grund ist auch der Moduswechsel gesperrt - er entscheidet
     * mit, ob eine Datei überhaupt noch abrufbar sein muss.
     */
    private function attachmentGuard(int $newsletterId): ?Newsletter
    {
        if (!$this->canManageNewsletters()) {
            $this->logAccessDenied(['reason' => 'newsletter.attachment.forbidden', 'newsletter_id' => $newsletterId]);
            $_SESSION['error'] = 'Zugriff verweigert.';

            return null;
        }

        $newsletter = Newsletter::find($newsletterId);
        if (!$newsletter instanceof Newsletter) {
            $_SESSION['error'] = 'Newsletter nicht gefunden.';

            return null;
        }

        if (!$newsletter->isDraft()) {
            $_SESSION['error'] = 'Ein versendeter Newsletter lässt sich nicht mehr ändern.';

            return null;
        }

        return $newsletter;
    }

    private function backToEdit(Response $response, int $newsletterId): Response
    {
        return $response
            ->withHeader('Location', "/newsletters/{$newsletterId}/edit")
            ->withStatus(302);
    }

    /**
     * @param array<string, string> $args
     */
    public function uploadAttachments(Request $request, Response $response, array $args): Response
    {
        $newsletterId = (int) ($args['id'] ?? 0);
        $newsletter = $this->attachmentGuard($newsletterId);
        if ($newsletter === null) {
            return $this->backToEdit($response, $newsletterId);
        }

        // Der Zustellweg wird je Datei aus ihrer Größe vorbelegt; umschalten
        // kann die Redaktion anschließend in der Liste.
        $result = $this->entityAttachments->storeUploads(
            $request->getUploadedFiles()['attachments'] ?? null,
            NewsletterAttachmentService::ENTITY_TYPE,
            (int) $newsletter->id,
            fn (int $size): array => ['delivery_mode' => $this->newsletterAttachments->suggestMode($size)]
        );

        if ($result['error'] !== null) {
            $_SESSION['error'] = $result['error'];
        }

        if ($result['stored'] > 0) {
            $_SESSION['success'] = $result['stored'] === 1
                ? 'Datei hinzugefügt.'
                : $result['stored'] . ' Dateien hinzugefügt.';
        }

        return $this->backToEdit($response, (int) $newsletter->id);
    }

    /**
     * @param array<string, string> $args
     */
    public function updateAttachmentMode(Request $request, Response $response, array $args): Response
    {
        $newsletterId = (int) ($args['id'] ?? 0);
        $newsletter = $this->attachmentGuard($newsletterId);
        if ($newsletter === null) {
            return $this->backToEdit($response, $newsletterId);
        }

        $data = (array) $request->getParsedBody();
        $mode = InputValidator::asString($data['delivery_mode'] ?? '');
        $attachmentId = (int) ($args['attachment_id'] ?? 0);

        if (!$this->newsletterAttachments->setMode((int) $newsletter->id, $attachmentId, $mode)) {
            $_SESSION['error'] = 'Der Zustellweg konnte nicht geändert werden.';

            return $this->backToEdit($response, (int) $newsletter->id);
        }

        $_SESSION['success'] = $mode === NewsletterAttachmentService::MODE_ATTACH
            ? 'Datei wird an die Mail gehängt.'
            : 'Datei wird in der Mail verlinkt.';

        return $this->backToEdit($response, (int) $newsletter->id);
    }

    /**
     * @param array<string, string> $args
     */
    public function deleteAttachment(Request $request, Response $response, array $args): Response
    {
        $newsletterId = (int) ($args['id'] ?? 0);
        $newsletter = $this->attachmentGuard($newsletterId);
        if ($newsletter === null) {
            return $this->backToEdit($response, $newsletterId);
        }

        $deleted = $this->entityAttachments->deleteForEntity(
            NewsletterAttachmentService::ENTITY_TYPE,
            (int) $newsletter->id,
            (int) ($args['attachment_id'] ?? 0)
        );

        $_SESSION[$deleted ? 'success' : 'error'] = $deleted
            ? 'Datei entfernt.'
            : 'Datei nicht gefunden.';

        return $this->backToEdit($response, (int) $newsletter->id);
    }
}
