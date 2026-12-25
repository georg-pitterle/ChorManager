<?php

declare(strict_types=1);

use Slim\App;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Controllers\AttachmentController;
use App\Controllers\AudiencePreviewController;
use App\Controllers\AuthController;
use App\Controllers\DashboardController;
use App\Controllers\UserController;
use App\Controllers\ProjectController;
use App\Controllers\EventController;
use App\Controllers\EventSeriesController;
use App\Controllers\TaskController;
use App\Controllers\AttendanceController;
use App\Controllers\RegistrationController;
use App\Controllers\EvaluationController;
use App\Controllers\RoleController;
use App\Controllers\VoiceGroupController;
use App\Controllers\VoiceGroupListController;
use App\Controllers\FinanceAccountController;
use App\Controllers\FinanceController;
use App\Controllers\MailBadgeController;
use App\Controllers\UserNotificationController;
use App\Controllers\ProfileController;
use App\Controllers\PushSubscriptionController;
use App\Controllers\WebmailController;
use App\Controllers\AppSettingController;
use App\Controllers\EventTypeController;
use App\Controllers\DevSeedController;
use App\Controllers\HelpController;
use App\Controllers\SponsoringDashboardController;
use App\Controllers\SponsorController;
use App\Controllers\SponsorshipController;
use App\Controllers\SponsoringAttachmentController;
use App\Controllers\SponsoringContactController;
use App\Controllers\SponsorPackageController;
use App\Controllers\SongLibraryController;
use App\Controllers\CategoryController;
use App\Controllers\ProjectSongAssignmentController;
use App\Controllers\NewsletterController;
use App\Controllers\NewsletterTemplateController;
use App\Controllers\MailQueueController;
use App\Controllers\MailDeliveryWebhookController;
use App\Controllers\MailDeliveryDsnController;
use App\Controllers\ScalewayWebhookController;
use App\Controllers\SheetArchiveController;
use App\Controllers\BudgetController;
use App\Controllers\BackupController;
use App\Controllers\StorageController;
use App\Controllers\DownloadController;
use App\Controllers\OfflineController;
use App\Services\OfflineShellAssets;
use App\Controllers\WebdavController;
use App\Controllers\FileBrowserController;
use App\Controllers\FileController;
use App\Controllers\FileFolderController;
use App\Controllers\FileTrashController;
use App\Controllers\FileDetailController;
use App\Controllers\PublicFileLinkController;
use App\Controllers\WopiController;
use App\Controllers\OfficeEditorController;
use App\Controllers\Oidc\AuthorizeController;
use App\Controllers\Oidc\DiscoveryController;
use App\Controllers\Oidc\TokenController;
use App\Controllers\Oidc\UserinfoController;
use App\Controllers\PollController;
use App\Controllers\GrantController;
use App\Controllers\GrantItemController;
use App\Controllers\GrantProjectController;
use App\Controllers\ProgramController;
use App\Services\Oidc\OidcEndpoints;
use App\Middleware\AuthMiddleware;
use App\Middleware\GrantItemAssignmentMiddleware;
use App\Middleware\RoleMiddleware;
use Psr\Log\LoggerInterface;
use Slim\Routing\RouteCollectorProxy;

return function (App $app) {
    $settings = [];
    $container = $app->getContainer();
    if ($container instanceof ContainerInterface) {
        try {
            $resolvedSettings = $container->get('settings');
            if (is_array($resolvedSettings)) {
                $settings = $resolvedSettings;
            }
        } catch (\Throwable) {
            $settings = [];
        }
    }

    // RoleMiddleware wird an jeder Route per `new RoleMiddleware(...)` gebaut, nicht über den
    // Container - daher hier einmalig den echten Logger setzen, statt jede Instanziierung
    // anzufassen (deren exakter Aufruftext von mehreren Tests wörtlich geprüft wird).
    $logger = null;
    if ($container instanceof ContainerInterface) {
        try {
            $resolvedLogger = $container->get(LoggerInterface::class);
            if ($resolvedLogger instanceof LoggerInterface) {
                RoleMiddleware::setDefaultLogger($resolvedLogger);
                $logger = $resolvedLogger;
            }
        } catch (\Throwable) {
            // Kein Logger im Container (z. B. Minimal-Container in Tests): RoleMiddleware
            // fällt intern auf den NullLogger zurück.
        }
    }

    // Auth Routes
    $app->get('/login', [AuthController::class, 'showLogin']);
    $app->post('/login', [AuthController::class, 'processLogin']);
    $app->post('/logout', [AuthController::class, 'logout']);
    $app->get('/setup', [AuthController::class, 'showSetup']);
    $app->post('/setup', [AuthController::class, 'processSetup']);
    $app->get('/logo', [AppSettingController::class, 'logo']);
    $app->get('/theme.css', [AppSettingController::class, 'themeCss']);

    // Password Reset Routes
    $app->get('/forgot-password', [\App\Controllers\PasswordResetController::class, 'showForgotForm']);
    $app->post('/forgot-password', [\App\Controllers\PasswordResetController::class, 'sendResetLink']);
    $app->get('/reset-password', [\App\Controllers\PasswordResetController::class, 'showResetForm']);
    $app->post('/reset-password', [\App\Controllers\PasswordResetController::class, 'processReset']);


    // Redirect root to dashboard
    $app->get(
        '/',
        function (Request $request, Response $response) {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }
    );

    // Healthcheck endpoint
    $app->get('/health', function (Request $request, Response $response) {
        $response->getBody()->write('OK');
        return $response->withHeader('Content-Type', 'text/plain');
    });

    // Seite für "Offline üben". Ohne Anmeldung: Sie enthält selbst keine Daten, die Liste
    // kommt aus dem Speicher des Geräts.
    $app->get(OfflineShellAssets::PAGE_PATH, [OfflineController::class, 'page']);

    // Public calendar subscription feeds - beide über denselben Abo-Token
    $app->get('/events/export/{token:[a-f0-9]{64}}.ics', [EventController::class, 'exportCalendar']);

    // Der Aufgaben-Feed steht und fällt mit dem Modul: Ist es aus, gibt es keine
    // Aufgaben und der Feed hätte nur einen leeren Kalender zu liefern.
    if ($settings['modules']['tasks'] ?? false) {
        $app->get('/tasks/export/{token:[a-f0-9]{64}}.ics', [TaskController::class, 'exportCalendar']);
    }

    // Schreibgeschützter Noten-Ordner für Noten-Apps auf dem Tablet. Liegt
    // außerhalb der Sitzungs-Anmeldung: Ausgewiesen wird sich per HTTP-Basic mit
    // einem persönlichen Token, das WebdavController prüft. Auch die schreibenden
    // Methoden landen im Controller, damit er sie mit 403 beantworten kann - Slims
    // eigene 405 würde einen Klienten dazu verleiten, es anders herum zu versuchen.
    $app->map(
        [
            'OPTIONS', 'PROPFIND', 'HEAD', 'GET',
            'PUT', 'DELETE', 'MKCOL', 'MOVE', 'COPY', 'PROPPATCH', 'LOCK', 'UNLOCK',
        ],
        '/webdav[/{path:.*}]',
        [WebdavController::class, 'handle']
    );

    // Öffentliche Links der Dateiverwaltung: ohne Anmeldung, der Token ist die
    // Berechtigung. Gültigkeit, Ablauf und Passwort prüft FileShareService bzw.
    // PublicFileLinkController.
    if ($settings['modules']['files'] ?? false) {
        $publicLinkToken = '{token:[A-Za-z0-9_-]{32}}';
        $app->get('/s/' . $publicLinkToken, [PublicFileLinkController::class, 'show']);
        $app->post('/s/' . $publicLinkToken, [PublicFileLinkController::class, 'unlock']);
        $app->get('/s/' . $publicLinkToken . '/download', [PublicFileLinkController::class, 'download']);
        $app->get('/s/' . $publicLinkToken . '/view', [PublicFileLinkController::class, 'view']);
    }

    // WOPI-Endpunkte für Collabora: ohne Anmeldung, das Zugangstoken aus der
    // Editor-Seite ist die Berechtigung. WopiController prüft Token und Rechte.
    if ($settings['modules']['office'] ?? false) {
        $app->get('/wopi/files/{id:[0-9]+}', [WopiController::class, 'checkFileInfo']);
        $app->get('/wopi/files/{id:[0-9]+}/contents', [WopiController::class, 'getFile']);
        $app->post('/wopi/files/{id:[0-9]+}/contents', [WopiController::class, 'putFile']);
    }

    // Provider feedback ingest endpoints (public, verified/trusted channels)
    $app->post('/mail/delivery/webhook', [MailDeliveryWebhookController::class, 'ingest']);
    $app->post('/mail/delivery/dsn', [MailDeliveryDsnController::class, 'ingest']);
    // Scaleway Transactional Email, zugestellt über ein Topic von Scaleway Topics
    // and Events. Signatur und Topic prüft SnsMessageVerifier.
    $app->post('/mail/delivery/scaleway', [ScalewayWebhookController::class, 'ingest']);

    // OpenID-Connect-Provider. Öffentlich ist alles außer /oidc/authorize - das
    // liegt weiter unten in der geschützten Gruppe, denn genau dort entscheidet
    // sich, wer angemeldet ist. Discovery und JWKS müssen lesbar sein, bevor
    // sich überhaupt jemand angemeldet hat; /oidc/token weist sich mit
    // Client-Secret und code_verifier aus, /oidc/userinfo mit dem Bearer-Token.
    if ($settings['modules']['oidc'] ?? false) {
        $app->get(OidcEndpoints::DISCOVERY, [DiscoveryController::class, 'configuration']);
        $app->get(OidcEndpoints::JWKS, [DiscoveryController::class, 'jwks']);
        $app->post(OidcEndpoints::TOKEN, [TokenController::class, 'issue']);
        $app->get(OidcEndpoints::USERINFO, [UserinfoController::class, 'claims']);
        $app->get(OidcEndpoints::LOGOUT, [UserinfoController::class, 'logout']);
        // Das Formular der Rückfrage (siehe UserinfoController::logout()). Anders
        // als /oidc/token nicht von der CSRF-Prüfung ausgenommen: Es kommt aus dem
        // Browser des Mitglieds und trägt den Token.
        $app->post(OidcEndpoints::LOGOUT, [UserinfoController::class, 'logout']);
    }


    // Protected Routes
    $app->group(
        '',
        function (RouteCollectorProxy $group) use ($settings, $logger) {
            $group->get('/dashboard', [DashboardController::class, 'index']);

            // Ohne RoleMiddleware: Jedes aktive Mitglied darf sich an der
            // angeschlossenen Anwendung anmelden. Welche Gruppen es dort
            // bekommt, entscheidet erst der groups-Anspruch. Der Umweg über die
            // Anmeldung kommt von AuthMiddleware geschenkt - sie hängt die
            // vollständige Authorize-Adresse an `?redirect=`, samt state, nonce
            // und code_challenge.
            if ($settings['modules']['oidc'] ?? false) {
                $group->get(OidcEndpoints::AUTHORIZE, [AuthorizeController::class, 'authorize']);
            }

            // Profile Routes
            $group->get('/profile', [ProfileController::class, 'index']);
            $group->post('/profile', [ProfileController::class, 'updateProfile']);
            $group->post('/profile/password', [ProfileController::class, 'updatePassword']);
            $group->post('/profile/calendar', [ProfileController::class, 'updateCalendarSettings']);
            $group->post('/profile/notifications', [ProfileController::class, 'updateNotificationSettings']);
            $group->post('/profile/push-subscriptions', [PushSubscriptionController::class, 'store']);
            $group->post('/profile/push-subscriptions/delete', [PushSubscriptionController::class, 'delete']);
            $group->post('/profile/mailbox', [ProfileController::class, 'updateMailbox']);
            $group->post('/profile/mailbox/test', [ProfileController::class, 'testMailboxConnection']);
            $group->post('/profile/mailbox/delete', [ProfileController::class, 'deleteMailbox']);
            $group->get(MailBadgeController::REFRESH_PATH, [MailBadgeController::class, 'show']);

            // Glocke - jede angemeldete Person, ohne weiteres Recht.
            $group->get('/notifications', [UserNotificationController::class, 'index']);
            $group->get('/notifications/badge', [UserNotificationController::class, 'badge']);
            $group->get('/notifications/recent', [UserNotificationController::class, 'recent']);
            $group->get('/notifications/{id:[0-9]+}/open', [UserNotificationController::class, 'open']);
            $group->post('/notifications/read-all', [UserNotificationController::class, 'readAll']);
            if ($settings['modules']['webmail'] ?? false) {
                // GET nur als Auffangnetz: Die installierte App öffnet ein Formular mit
                // target="_blank" außerhalb ihres Fensters und verliert dabei den POST.
                $group->get('/profile/webmail/start', [WebmailController::class, 'launch']);
                $group->post('/profile/webmail/start', [WebmailController::class, 'start']);
            }

            // Admin / User Management Routes
            $group->group(
                '/users',
                function (RouteCollectorProxy $userGroup) {
                    $userGroup->get('', [UserController::class, 'index']);
                    $userGroup->post('', [UserController::class, 'create']);
                    $userGroup->get('/{id:[0-9]+}/edit-form', [UserController::class, 'editForm']);
                    $userGroup->post('/{id:[0-9]+}', [UserController::class, 'update']);
                    $userGroup->post('/deactivate/{id:[0-9]+}', [UserController::class, 'deactivate']);
                    $userGroup->post('/bulk-deactivate', [UserController::class, 'bulkDeactivate']);
                    $userGroup->post('/bulk-invite', [UserController::class, 'bulkInvite']);
                    $userGroup->post('/restore/{id:[0-9]+}', [UserController::class, 'restore']);
                    $userGroup->post('/{id:[0-9]+}/invite', [UserController::class, 'invite']);
                }
            )->add(new RoleMiddleware(gates: ['allowVoiceGroupReps'])); // allow manage_users OR can_manage_own_voice_group

            // Stimmgruppen-Listen: welche Liste jemand sieht, entscheidet VoiceGroupListPolicy.
            $group->group(
                '/voice-group-lists',
                function (RouteCollectorProxy $listGroup) {
                    $listGroup->get('', [VoiceGroupListController::class, 'index']);
                    $listGroup->post('', [VoiceGroupListController::class, 'create']);
                    $listGroup->get('/{id:[0-9]+}', [VoiceGroupListController::class, 'show']);
                    $listGroup->post('/{id:[0-9]+}', [VoiceGroupListController::class, 'update']);
                    $listGroup->post('/{id:[0-9]+}/archive', [VoiceGroupListController::class, 'archive']);
                    $listGroup->post('/{id:[0-9]+}/restore', [VoiceGroupListController::class, 'restore']);
                    $listGroup->post('/{id:[0-9]+}/delete', [VoiceGroupListController::class, 'delete']);
                    $listGroup->post('/{id:[0-9]+}/columns', [VoiceGroupListController::class, 'addColumn']);
                    $listGroup->post('/columns/{column_id:[0-9]+}', [VoiceGroupListController::class, 'renameColumn']);
                    $listGroup->post('/columns/{column_id:[0-9]+}/move', [VoiceGroupListController::class, 'moveColumn']);
                    $listGroup->post('/columns/{column_id:[0-9]+}/delete', [VoiceGroupListController::class, 'deleteColumn']);
                    $listGroup->post(
                        '/columns/{column_id:[0-9]+}/entries/{user_id:[0-9]+}',
                        [VoiceGroupListController::class, 'saveEntry']
                    );
                }
            )->add(new RoleMiddleware(gates: ['requiresVoiceGroupLists']));

            // Umfragen: Wer eine Umfrage sieht und abstimmt, entscheiden Zielgruppe und
            // PollPolicy; Verwalten verlangt can_manage_polls. Die festen Pfade
            // (/create) stehen vor den Platzhaltern.
            if ($settings['modules']['polls'] ?? false) {
                $group->group(
                    '/polls',
                    function (RouteCollectorProxy $pollGroup) {
                        $pollGroup->get('/create', [PollController::class, 'createForm']);
                        $pollGroup->post('', [PollController::class, 'create']);
                        $pollGroup->get('/{id:[0-9]+}/edit', [PollController::class, 'editForm']);
                        $pollGroup->post('/{id:[0-9]+}', [PollController::class, 'update']);
                        $pollGroup->post('/{id:[0-9]+}/close', [PollController::class, 'close']);
                        $pollGroup->post('/{id:[0-9]+}/delete', [PollController::class, 'delete']);
                    }
                )->add(new RoleMiddleware(gates: ['requiresPollManagement']));
                $group->get('/polls', [PollController::class, 'index']);
                $group->get('/polls/{id:[0-9]+}', [PollController::class, 'show']);
                $group->post('/polls/{id:[0-9]+}/vote', [PollController::class, 'vote']);
            }

            // Konzertprogramme: alles hinter can_manage_programs. Die festen Pfade
            // (/create) stehen vor den Platzhaltern.
            if ($settings['modules']['programs'] ?? false) {
                $group->group(
                    '/programs',
                    function (RouteCollectorProxy $programGroup) {
                        $programGroup->get('', [ProgramController::class, 'index']);
                        $programGroup->get('/create', [ProgramController::class, 'createForm']);
                        $programGroup->post('', [ProgramController::class, 'create']);
                        $programGroup->get('/{id:[0-9]+}', [ProgramController::class, 'show']);
                        $programGroup->get('/{id:[0-9]+}/planning.pdf', [ProgramController::class, 'planningPdf']);
                        $programGroup->get('/{id:[0-9]+}/booklet.pdf', [ProgramController::class, 'bookletPdf']);
                        $programGroup->post('/{id:[0-9]+}/items', [ProgramController::class, 'addItem']);
                        $programGroup->post('/{id:[0-9]+}/items/{itemId:[0-9]+}', [ProgramController::class, 'updateItem']);
                        $programGroup->post(
                            '/{id:[0-9]+}/items/{itemId:[0-9]+}/delete',
                            [ProgramController::class, 'deleteItem']
                        );
                        $programGroup->post('/{id:[0-9]+}/reorder', [ProgramController::class, 'reorder']);
                        $programGroup->post('/{id:[0-9]+}/songs', [ProgramController::class, 'appendSongs']);
                        $programGroup->post('/{id:[0-9]+}/project', [ProgramController::class, 'changeProject']);
                        $programGroup->post('/{id:[0-9]+}/delete', [ProgramController::class, 'delete']);
                    }
                )->add(new RoleMiddleware(gates: ['requiresProgramManagement']));
            }

            // Förderungen: alles hinter can_manage_grants, nur zusammen mit dem Finanzmodul
            // (das Modul "grants" ist ohne "finance" schon in den Einstellungen aus).
            if ($settings['modules']['grants'] ?? false) {
                $group->group(
                    '/grants',
                    function (RouteCollectorProxy $grantGroup) {
                        $grantGroup->get('', [GrantController::class, 'index']);
                        $grantGroup->get('/archive', [GrantController::class, 'archive']);
                        $grantGroup->get('/portal-package', [GrantController::class, 'portalPackage']);
                        $grantGroup->get('/invoices/{attachment_id:[0-9]+}', [GrantController::class, 'invoice']);
                        $grantGroup->get(
                            '/invoices/{attachment_id:[0-9]+}/download',
                            [GrantController::class, 'invoiceDownload']
                        );
                        $grantGroup->get('/items', [GrantItemController::class, 'index']);
                        $grantGroup->post('/items', [GrantItemController::class, 'create']);
                        $grantGroup->post('/items/{id:[0-9]+}/update', [GrantItemController::class, 'update']);
                        $grantGroup->post('/items/{id:[0-9]+}/move', [GrantItemController::class, 'move']);
                        $grantGroup->post('/items/{id:[0-9]+}/delete', [GrantItemController::class, 'delete']);
                        $grantGroup->post('/groups/{id:[0-9]+}/item', [GrantItemController::class, 'assignGroupItem']);
                        $grantGroup->get('/projects', [GrantProjectController::class, 'index']);
                        $grantGroup->post('/projects', [GrantProjectController::class, 'create']);
                        $grantGroup->get('/projects/{id:[0-9]+}', [GrantProjectController::class, 'detail']);
                        $grantGroup->get('/projects/{id:[0-9]+}/archive', [GrantProjectController::class, 'archive']);
                        $grantGroup->get(
                            '/projects/{id:[0-9]+}/portal-package',
                            [GrantProjectController::class, 'portalPackage']
                        );
                        $grantGroup->post('/projects/{id:[0-9]+}/update', [GrantProjectController::class, 'update']);
                        $grantGroup->post('/projects/{id:[0-9]+}/delete', [GrantProjectController::class, 'delete']);
                        $grantGroup->post('/projects/{id:[0-9]+}/plan', [GrantProjectController::class, 'savePlan']);
                        $grantGroup->post(
                            '/projects/{id:[0-9]+}/attachments',
                            [GrantProjectController::class, 'uploadAttachment']
                        );
                        $grantGroup->post(
                            '/projects/{id:[0-9]+}/attachments/{attachment_id:[0-9]+}/delete',
                            [GrantProjectController::class, 'deleteAttachment']
                        );
                    }
                )->add(new RoleMiddleware(gates: ['requiresGrantManagement']));
            }

            // Trefferzahl einer Zielgruppen-Zeile; wer sie abfragen darf, prüft der Controller.
            $group->post('/audience-preview', [AudiencePreviewController::class, 'preview']);

            // Here we'll add /attendance, etc.
            $group->get('/events', [EventController::class, 'index']);
            $group->post('/events/calendar-subscription', [EventController::class, 'createSubscription']);
            $group->get('/events/{id:[0-9]+}', [EventController::class, 'detail']);
            $group->post('/events/{id:[0-9]+}/notes', [EventController::class, 'addNote']);
            $group->post('/events/{id:[0-9]+}/notes/{note_id:[0-9]+}/update', [EventController::class, 'updateNote']);
            $group->post('/events/{id:[0-9]+}/notes/{note_id:[0-9]+}/delete', [EventController::class, 'deleteNote']);

            // Attendance Routes
            $group->group(
                '',
                function (RouteCollectorProxy $attendanceGroup) {
                    $attendanceGroup->get('/attendance', [AttendanceController::class, 'show']);
                    $attendanceGroup->get('/attendance/{event_id:[0-9]+}', [AttendanceController::class, 'show']);
                    $attendanceGroup->post('/attendance/{event_id:[0-9]+}', [AttendanceController::class, 'save']);
                }
            )->add(new RoleMiddleware(gates: ['requiresAttendanceManagement']));

            // Registration Routes (Anmeldung zu zukünftigen Terminen)
            if ($settings['modules']['registration'] ?? false) {
                $group->get('/registrations', [RegistrationController::class, 'index']);
                $group->get('/registrations/{event_id:[0-9]+}', [RegistrationController::class, 'detail']);
                $group->post('/registrations/{event_id:[0-9]+}', [RegistrationController::class, 'save']);
                $group->post('/registrations/{event_id:[0-9]+}/proxy', [RegistrationController::class, 'saveProxy']);
                $group->get('/evaluations/registrations', [EvaluationController::class, 'registrations']);
            }

            // Anhänge zentral: Vorschau und Download für jeden entity_type.
            // Ohne RoleMiddleware, weil das nötige Recht am Anhang hängt und
            // nicht am Pfad - AttachmentAccessRegistry entscheidet.
            $group->get('/attachments/{id:[0-9]+}/preview', [AttachmentController::class, 'preview']);
            $group->get('/attachments/{id:[0-9]+}/download', [AttachmentController::class, 'download']);

            // Download section for project members
            $group->get('/downloads', [DownloadController::class, 'index']);
            // Dateiliste für "Offline üben" (public/js/offline-panel.js)
            $group->get('/downloads/offline-manifest', [OfflineController::class, 'manifest']);
            $group->post('/downloads/webdav-token', [DownloadController::class, 'rotateWebdavToken']);

            // Dateiverwaltung (Teamordner). Ohne RoleMiddleware: Wer was darf, hängt
            // an den Freigaben des einzelnen Ordners, und die prüfen die Services.
            // Nur das Anlegen von Teamordnern ist an das Rollenrecht gebunden.
            if ($settings['modules']['files'] ?? false) {
                $group->group(
                    '/files',
                    function (RouteCollectorProxy $files) use ($settings) {
                        $files->get('', [FileBrowserController::class, 'index']);
                        $files->get('/search', [FileBrowserController::class, 'search']);
                        $files->get('/folders/{id:[0-9]+}', [FileBrowserController::class, 'folder']);
                        $files->post('/folders/{id:[0-9]+}/upload', [FileController::class, 'upload']);
                        $files->post('/folders/{id:[0-9]+}/folders', [FileFolderController::class, 'create']);
                        $files->post('/folders/{id:[0-9]+}/rename', [FileFolderController::class, 'rename']);
                        $files->post('/folders/{id:[0-9]+}/move', [FileFolderController::class, 'move']);
                        $files->post('/folders/{id:[0-9]+}/delete', [FileFolderController::class, 'delete']);
                        $files->post('/folders/{id:[0-9]+}/shares', [FileFolderController::class, 'shares']);
                        $files->get('/folders/{id:[0-9]+}/zip', [FileFolderController::class, 'zip']);
                        $files->get('/{id:[0-9]+}/download', [FileController::class, 'download']);
                        $files->get('/{id:[0-9]+}/preview', [FileController::class, 'preview']);
                        $files->get('/{id:[0-9]+}/versions', [FileController::class, 'versions']);
                        $files->post('/{id:[0-9]+}/rename', [FileController::class, 'rename']);
                        $files->post('/{id:[0-9]+}/move', [FileController::class, 'move']);
                        $files->post('/{id:[0-9]+}/delete', [FileController::class, 'delete']);
                        $files->get('/versions/{id:[0-9]+}/download', [FileController::class, 'downloadVersion']);
                        $files->post('/versions/{id:[0-9]+}/restore', [FileController::class, 'restoreVersion']);
                        $files->get('/{id:[0-9]+}', [FileDetailController::class, 'show']);
                        if ($settings['modules']['office'] ?? false) {
                            $files->get('/{id:[0-9]+}/edit', [OfficeEditorController::class, 'edit']);
                            $files->post(
                                '/folders/{id:[0-9]+}/office-documents',
                                [OfficeEditorController::class, 'create']
                            );
                        }
                        $files->post('/{id:[0-9]+}/replace', [FileDetailController::class, 'replace']);
                        $files->post('/{id:[0-9]+}/shares', [FileDetailController::class, 'saveShares']);
                        $files->post('/{id:[0-9]+}/links', [FileDetailController::class, 'createLink']);
                        $files->post('/links/{id:[0-9]+}/revoke', [FileDetailController::class, 'revokeLink']);
                        $files->post('/favorites', [FileController::class, 'toggleFavorite']);
                        $files->get('/trash', [FileTrashController::class, 'index']);
                        $files->post(
                            '/trash/{type:file|folder}/{id:[0-9]+}/restore',
                            [FileTrashController::class, 'restore']
                        );
                        $files->post(
                            '/trash/{type:file|folder}/{id:[0-9]+}/purge',
                            [FileTrashController::class, 'purge']
                        );
                    }
                );
                $group->group(
                    '/files',
                    function (RouteCollectorProxy $filesAdmin) {
                        $filesAdmin->post('/roots', [FileFolderController::class, 'createRoot']);
                        $filesAdmin->post('/folders/{id:[0-9]+}/quota', [FileFolderController::class, 'quota']);
                    }
                )->add(new RoleMiddleware(gates: ['requiresFilesManagement']));
            }

            // Help pages (Markdown guides under help/) - accessible for all logged-in users.
            // Die Übersicht und die Themenliste der Schnellsuche zeigen nur, was Rolle und
            // Module erlauben (HelpCatalog); einzelne Anleitungen bleiben per Link erreichbar.
            $group->get('/help', [HelpController::class, 'index']);
            $group->get('/help/topics.json', [HelpController::class, 'topics']);
            $group->get(
                // Ohne svg - die Begründung steht an HelpController::IMAGE_MIME_TYPES.
                '/help/images/{file:[A-Za-z0-9_\-\/]+\.(?:png|jpg|jpeg|gif|webp)}',
                [HelpController::class, 'image']
            );
            $group->get('/help/{slug:[a-z0-9\-]+}', [HelpController::class, 'show']);

            // Auswertungen sind bewusst für jedes angemeldete Mitglied offen: Der Chor
            // sieht seine Anwesenheit als gemeinsame Angelegenheit, und die Liste zeigt
            // nur Projekte, zu denen der Nutzer über ProjectQuery::getAccessibleProjects()
            // ohnehin Zugang hat. Was andere Personen betrifft, sieht ein Mitglied dort
            // nur im Positiven ("Immer dabei", Stimmgruppen-Vergleich); die namentlichen
            // Fehlzeiten filtert EvaluationController::index() auf den Umfang des
            // Anwesenheitsrechts - die Sichtbarkeit ist hier die Entscheidung, nicht ein
            // Versehen.
            $group->get('/evaluations', [EvaluationController::class, 'index']);
            $group->get('/evaluations/project-members', [EvaluationController::class, 'projectMembers']);

            // Terminverwaltung als eigenständiges Recht - inklusive der Terminarten, die
            // fachlich zur Terminplanung und nicht zu den übrigen Stammdaten gehören.
            $group->group(
                '',
                function (RouteCollectorProxy $eventGroup) {
                    $eventGroup->post('/events', [EventController::class, 'create']);
                    $eventGroup->get('/events/{id:[0-9]+}/edit', [EventController::class, 'edit']);
                    $eventGroup->post('/events/{id:[0-9]+}/update', [EventController::class, 'update']);
                    $eventGroup->post('/events/{id:[0-9]+}/delete', [EventController::class, 'delete']);
                    $eventGroup->post('/events/{id:[0-9]+}/delete-series', [EventSeriesController::class, 'delete']);

                    // Event Type Management
                    $eventGroup->get('/event-types', [EventTypeController::class, 'index']);
                    $eventGroup->post('/event-types', [EventTypeController::class, 'create']);
                    $eventGroup->post('/event-types/{id:[0-9]+}/update', [EventTypeController::class, 'update']);
                    $eventGroup->post('/event-types/{id:[0-9]+}/delete', [EventTypeController::class, 'delete']);
                }
            )->add(new RoleMiddleware(gates: ['requiresEventManagement']));

            // Rollenverwaltung vergibt Rechte und ist deshalb ein eigenes Recht: can_manage_users
            // darf Rollen nur noch zuweisen (begrenzt auf das eigene Hierarchie-Level), während
            // das Anlegen und Bearbeiten von Rollen can_manage_roles verlangt.
            $group->group(
                '/roles',
                function (RouteCollectorProxy $roleGroup) {
                    $roleGroup->get('', [RoleController::class, 'index']);
                    $roleGroup->post('', [RoleController::class, 'create']);
                    $roleGroup->post('/{id:[0-9]+}', [RoleController::class, 'update']);
                    $roleGroup->post('/{id:[0-9]+}/delete', [RoleController::class, 'delete']);
                }
            )->add(new RoleMiddleware(gates: ['requiresRoleManagement']));

            // Stammdaten Management (dedicated permission)
            $group->group(
                '',
                function (RouteCollectorProxy $masterGroup) {
                    $masterGroup->get('/projects', [ProjectController::class, 'index']);
                    $masterGroup->post('/projects', [ProjectController::class, 'create']);
                    $masterGroup->post('/projects/{id:[0-9]+}/update', [ProjectController::class, 'update']);

                    // Voice Group Management
                    $masterGroup->get('/voice-groups', [VoiceGroupController::class, 'index']);
                    $masterGroup->post('/voice-groups', [VoiceGroupController::class, 'createGroup']);
                    $masterGroup->post('/voice-groups/{id:[0-9]+}/update', [VoiceGroupController::class, 'updateGroup']);
                    $masterGroup->post('/voice-groups/{id:[0-9]+}/delete', [VoiceGroupController::class, 'deleteGroup']);

                    $masterGroup->post(
                        '/voice-groups/{id:[0-9]+}/sub',
                        [
                            VoiceGroupController::class,
                            'createSubVoice'
                        ]
                    );
                    $masterGroup->post(
                        '/voice-groups/{id:[0-9]+}/sub/{sub_id:[0-9]+}/update',
                        [
                            VoiceGroupController::class,
                            'updateSubVoice'
                        ]
                    );
                    $masterGroup->post(
                        '/voice-groups/{id:[0-9]+}/sub/{sub_id:[0-9]+}/delete',
                        [
                            VoiceGroupController::class,
                            'deleteSubVoice'
                        ]
                    );

                    // App Settings
                    $masterGroup->get('/settings', [AppSettingController::class, 'index']);
                    $masterGroup->post('/settings', [AppSettingController::class, 'save']);
                }
            )->add(new RoleMiddleware(gates: ['requiresMasterDataManagement']));


            if ($settings['modules']['finance'] ?? false) {
                // Finance (Kassa) read routes - Need can_read_finances OR can_manage_finances OR global manage
                $group->group(
                    '',
                    function ($financeReadGroup) {
                        $financeReadGroup->get('/finances', [FinanceController::class, 'index']);
                        $financeReadGroup->get('/finances/report', [FinanceController::class, 'report']);
                        $financeReadGroup->get('/finances/report/pdf', [FinanceController::class, 'reportPdf']);
                        $financeReadGroup->get('/finances/accounts', [FinanceAccountController::class, 'index']);
                        $financeReadGroup->get('/finances/journal', [FinanceController::class, 'journal']);
                        // Rohdaten für Rechnungsprüfer: bewusst nur Leserecht nötig.
                        $financeReadGroup->get('/finances/export', [FinanceController::class, 'exportCsv']);
                    }
                )->add(new RoleMiddleware(gates: ['requiresFinanceRead']));

                // Finance (Kassa) write routes - Need can_manage_finances OR global manage
                $group->group(
                    '',
                    function ($financeWriteGroup) {
                        $financeWriteGroup->post('/finances/save', [FinanceController::class, 'save']);
                        $financeWriteGroup->post('/finances/bulk-groups', [FinanceController::class, 'bulkGroups']);
                        // Kein Löschen: Korrekturen laufen über eine Stornobuchung,
                        // damit der ursprüngliche Inhalt nachvollziehbar bleibt.
                        $financeWriteGroup->post(
                            '/finances/{id:[0-9]+}/reverse',
                            [FinanceController::class, 'reverse']
                        );
                        $financeWriteGroup->post('/finances/settings', [FinanceController::class, 'updateSettings']);
                        $financeWriteGroup->post(
                            '/finances/import/preview',
                            [FinanceController::class, 'importPreview']
                        );
                        $financeWriteGroup->post(
                            '/finances/import/confirm',
                            [FinanceController::class, 'importConfirm']
                        );
                        $financeWriteGroup->post(
                            '/finances/import/cancel',
                            [FinanceController::class, 'importCancel']
                        );
                        $financeWriteGroup->post(
                            '/finances/accounts/save',
                            [FinanceAccountController::class, 'save']
                        );
                        $financeWriteGroup->post(
                            '/finances/accounts/{id:[0-9]+}/delete',
                            [FinanceAccountController::class, 'delete']
                        );
                        $financeWriteGroup->post(
                            '/finances/attachments/{id:[0-9]+}/delete',
                            [FinanceController::class, 'deleteAttachment']
                        );
                    }
                )->add(new RoleMiddleware(gates: ['requiresFinanceManagement']));

                // Posten für Förderungen an Buchungen: bewusst außerhalb der Schreibgruppe,
                // denn wer die Finanzen nur sieht, darf ihn mit dem Förderrecht auch setzen.
                if ($settings['modules']['grants'] ?? false) {
                    $group->post('/finances/bulk-grant-item', [FinanceController::class, 'bulkGrantItem'])
                        ->add(new GrantItemAssignmentMiddleware($logger));
                }
            }

            // Shared Evaluation Groups (Project Member Management)derverwaltung (eigenes Recht)
            $group->group(
                '/projects',
                function (RouteCollectorProxy $projGroup) {
                    $projGroup->get('/members', [ProjectController::class, 'listForMembers']);
                    $projGroup->get('/{id:[0-9]+}/members', [ProjectController::class, 'showMembers']);
                    $projGroup->post('/{id:[0-9]+}/members', [ProjectController::class, 'addMember']);
                    $projGroup->post(
                        '/{id:[0-9]+}/members/{user_id:[0-9]+}/remove',
                        [ProjectController::class, 'removeMember']
                    );
                }
            )->add(new RoleMiddleware(gates: ['requiresProjectMemberManagement']));

            if ($settings['modules']['tasks'] ?? false) {
                // Project task routes require task management permission
                $group->group(
                    '/projects',
                    function (RouteCollectorProxy $projGroup) {
                        $projGroup->get('/{project_id:[0-9]+}/tasks', [TaskController::class, 'index']);
                        $projGroup->post('/{project_id:[0-9]+}/tasks', [TaskController::class, 'create']);
                    }
                )->add(new RoleMiddleware(gates: ['requiresTaskManagement']));

                // Die Aufgabenseite selbst hängt an keinem Rollen-Gate, weil die
                // Entscheidung an der einzelnen Aufgabe hängt und ein Gate nur
                // Rechte der Sitzung kennt: Lesen darf, wer Aufgaben verwaltet -
                // und zusätzlich, wem genau diese Aufgabe zugewiesen ist
                // (Antwort 1C aus Review-Lauf 78). Geprüft wird in
                // TaskController::detail() über TaskPolicy::canViewTask();
                // angemeldet sein muss man durch die AuthMiddleware der
                // umschließenden Gruppe ohnehin.
                $group->get('/tasks/{id:[0-9]+}', [TaskController::class, 'detail']);

                // Der Status aus demselben Grund ohne Gate: Abhaken und wieder
                // öffnen darf auch, wem genau diese Aufgabe zugewiesen ist
                // (Antwort 1A aus Review-Lauf 108). Geprüft wird in
                // TaskController::updateStatus() über
                // TaskPolicy::canChangeTaskStatus(); jeder andere Schreibweg
                // bleibt unten am Recht.
                $group->post('/tasks/{id:[0-9]+}/status', [TaskController::class, 'updateStatus']);

                // Alles übrige Schreibende bleibt am Recht "Aufgaben verwalten".
                $group->group(
                    '/tasks',
                    function (RouteCollectorProxy $taskGroup) {
                        $taskGroup->post('/{id:[0-9]+}/update', [TaskController::class, 'update']);
                        $taskGroup->post('/{id:[0-9]+}/delete', [TaskController::class, 'delete']);
                        $taskGroup->post('/{id:[0-9]+}/comments', [TaskController::class, 'addComment']);
                        $taskGroup->post('/{id:[0-9]+}/attachments', [TaskController::class, 'uploadAttachment']);
                        $taskGroup->post(
                            '/{id:[0-9]+}/attachments/{attachment_id:[0-9]+}/delete',
                            [TaskController::class, 'deleteAttachment']
                        );
                    }
                )->add(new RoleMiddleware(gates: ['requiresTaskManagement']));
            }

            if ($settings['modules']['sponsoring'] ?? false) {
                // Sponsoring Routes
                //
                // Zwei Gruppen: alles, was jedes beitragende Mitglied braucht,
                // hängt an requiresSponsoringAccess - den Umfang (eigene oder
                // alle Einträge) setzt anschließend die SponsoringPolicy im
                // Controller durch. Was ausschließlich dem Sponsoring-Team
                // gehört - Sponsoren löschen und die Paketverwaltung - bleibt
                // hinter requiresSponsoringManagement.
                $group->group(
                    '/sponsoring',
                    function (RouteCollectorProxy $sponsoringGroup) {
                        $sponsoringGroup->get('', [SponsoringDashboardController::class, 'index']);

                        // Sponsor-Stammdaten
                        $sponsoringGroup->get('/sponsors', [SponsorController::class, 'index']);
                        $sponsoringGroup->post('/sponsors', [SponsorController::class, 'create']);
                        $sponsoringGroup->get('/sponsors/{id:[0-9]+}', [SponsorController::class, 'detail']);
                        $sponsoringGroup->post('/sponsors/{id:[0-9]+}', [SponsorController::class, 'update']);
                        $sponsoringGroup->post(
                            '/sponsors/{id:[0-9]+}/attachments',
                            [SponsorController::class, 'uploadAttachment']
                        );
                        // Das Recht prüft der Controller: Hochladen dürfen auch die
                        // Zuständigen einer Zusage (SponsoringPolicy::canManageLogo).
                        $sponsoringGroup->post(
                            '/sponsors/{id:[0-9]+}/logos',
                            [SponsorController::class, 'uploadLogo']
                        );
                        $sponsoringGroup->post(
                            '/sponsors/{id:[0-9]+}/logos/{attachment_id:[0-9]+}/delete',
                            [SponsorController::class, 'deleteLogo']
                        );
                        $sponsoringGroup->post(
                            '/sponsors/{id:[0-9]+}/attachments/{attachment_id:[0-9]+}/delete',
                            [SponsorController::class, 'deleteAttachment']
                        );

                        // Vereinbarungen
                        $sponsoringGroup->post('/sponsorships', [SponsorshipController::class, 'create']);
                        $sponsoringGroup->post(
                            '/sponsorships/{id:[0-9]+}',
                            [SponsorshipController::class, 'update']
                        );
                        $sponsoringGroup->post(
                            '/sponsorships/{id:[0-9]+}/delete',
                            [SponsorshipController::class, 'delete']
                        );
                        $sponsoringGroup->post(
                            '/sponsorships/{id:[0-9]+}/attachments',
                            [SponsorshipController::class, 'uploadAttachment']
                        );
                        $sponsoringGroup->post(
                            '/sponsorships/{id:[0-9]+}/attachments/{attachment_id:[0-9]+}/rename',
                            [SponsorshipController::class, 'renameAttachment']
                        );
                        $sponsoringGroup->post(
                            '/sponsorships/{id:[0-9]+}/attachments/{attachment_id:[0-9]+}/delete',
                            [SponsorshipController::class, 'deleteAttachment']
                        );

                        // Leistung des Sponsors abhaken - wer darf, entscheidet die Policy.
                        $sponsoringGroup->post(
                            '/sponsorship-deliverables/{id:[0-9]+}/toggle',
                            [SponsorshipController::class, 'toggleDeliverable']
                        );

                        // Kontakthistorie
                        $sponsoringGroup->get('/contacts', [SponsoringContactController::class, 'index']);
                        $sponsoringGroup->post('/contacts', [SponsoringContactController::class, 'create']);
                        $sponsoringGroup->post(
                            '/contacts/{id:[0-9]+}',
                            [SponsoringContactController::class, 'update']
                        );
                        $sponsoringGroup->post(
                            '/contacts/{id:[0-9]+}/done',
                            [SponsoringContactController::class, 'markDone']
                        );
                        $sponsoringGroup->post(
                            '/contacts/{id:[0-9]+}/delete',
                            [SponsoringContactController::class, 'delete']
                        );

                        // Zentrale Anhangsammlung
                        $sponsoringGroup->get(
                            '/attachments',
                            [SponsoringAttachmentController::class, 'index']
                        );

                        // Paketübersicht
                        $sponsoringGroup->get('/packages', [SponsorPackageController::class, 'index']);
                    }
                )->add(new RoleMiddleware(gates: ['requiresSponsoringAccess']));

                // Zahlungseingänge: auch für den Kassier ohne Sponsoring-Recht.
                $group->group(
                    '/sponsoring',
                    function (RouteCollectorProxy $sponsoringPaymentGroup) {
                        $sponsoringPaymentGroup->get('/payments', [SponsoringDashboardController::class, 'payments']);
                        $sponsoringPaymentGroup->post(
                            '/sponsorships/{id:[0-9]+}/paid',
                            [SponsorshipController::class, 'confirmPayment']
                        );
                    }
                )->add(new RoleMiddleware(gates: ['requiresSponsoringPayments']));

                $group->group(
                    '/sponsoring',
                    function (RouteCollectorProxy $sponsoringAdminGroup) {
                        $sponsoringAdminGroup->post(
                            '/sponsors/{id:[0-9]+}/delete',
                            [SponsorController::class, 'delete']
                        );

                        // Logo-Fristen eines Projekts, gepflegt vom Sponsoring-Team
                        $sponsoringAdminGroup->post(
                            '/projects/{id:[0-9]+}/logo-deadlines',
                            [SponsoringDashboardController::class, 'updateLogoDeadlines']
                        );

                        // Gegenleistung abhaken - nur das Sponsoring-Team
                        $sponsoringAdminGroup->post(
                            '/sponsorship-benefits/{id:[0-9]+}/toggle',
                            [SponsorshipController::class, 'toggleBenefit']
                        );

                        // Zuständigkeit direkt aus der Liste "Ohne Zuständigkeit"
                        $sponsoringAdminGroup->post(
                            '/sponsorships/{id:[0-9]+}/assignee',
                            [SponsorshipController::class, 'assign']
                        );

                        // Paketverwaltung
                        $sponsoringAdminGroup->post('/packages', [SponsorPackageController::class, 'create']);
                        $sponsoringAdminGroup->post(
                            '/packages/{id:[0-9]+}',
                            [SponsorPackageController::class, 'update']
                        );
                        $sponsoringAdminGroup->post(
                            '/packages/{id:[0-9]+}/delete',
                            [SponsorPackageController::class, 'delete']
                        );
                    }
                )->add(new RoleMiddleware(gates: ['requiresSponsoringManagement']));
            }

            // Song library management
            $group->group(
                '/song-library',
                function (RouteCollectorProxy $songsGroup) use ($settings) {
                    $songsGroup->get('', [SongLibraryController::class, 'index']);
                    $songsGroup->get('/create', [SongLibraryController::class, 'create']);
                    $songsGroup->get('/{id:[0-9]+}', [SongLibraryController::class, 'show']);
                    $songsGroup->post('/songs', [SongLibraryController::class, 'createSong']);
                    $songsGroup->post('/songs/{id:[0-9]+}/update', [SongLibraryController::class, 'updateSong']);
                    $songsGroup->post('/songs/{id:[0-9]+}/delete', [SongLibraryController::class, 'deleteSong']);
                    $songsGroup->post('/songs/{id:[0-9]+}/attachments', [SongLibraryController::class, 'uploadAttachments']);
                    $songsGroup->post(
                        '/songs/{id:[0-9]+}/attachments/bulk-delete',
                        [SongLibraryController::class, 'deleteAttachments']
                    );
                    $songsGroup->post(
                        '/songs/{song_id:[0-9]+}/attachments/{attachment_id:[0-9]+}/delete',
                        [SongLibraryController::class, 'deleteAttachment']
                    );
                    $songsGroup->post(
                        '/songs/{id:[0-9]+}/resources/links',
                        [SongLibraryController::class, 'createLinkResource']
                    );
                    $songsGroup->post(
                        '/songs/{song_id:[0-9]+}/resources/links/{resource_id:[0-9]+}/update',
                        [SongLibraryController::class, 'updateLinkResource']
                    );
                    $songsGroup->post(
                        '/songs/{song_id:[0-9]+}/resources/links/{resource_id:[0-9]+}/delete',
                        [SongLibraryController::class, 'deleteLinkResource']
                    );
                    $songsGroup->post('/songs/{id:[0-9]+}/categories', [SongLibraryController::class, 'syncCategories']);

                    // Sheet Archive routes (save, fetch voice categories) - requiresSheetArchiveManagement
                    if ($settings['modules']['sheet_archive'] ?? false) {
                        $songsGroup->post('/songs/{songId:[0-9]+}/archive/save', [SheetArchiveController::class, 'save'])
                            ->add(new RoleMiddleware(gates: ['requiresSheetArchiveManagement']));

                        $songsGroup->get('/archive/voice-categories', [SheetArchiveController::class, 'getVoiceCategories'])
                            ->add(new RoleMiddleware(gates: ['requiresSheetArchiveManagement']));
                    }

                    // Category management
                    $songsGroup->post('/categories', [CategoryController::class, 'create']);
                    $songsGroup->post(
                        '/categories/{id:[0-9]+}/update',
                        [CategoryController::class, 'update']
                    );
                    $songsGroup->post(
                        '/categories/{id:[0-9]+}/delete',
                        [CategoryController::class, 'delete']
                    );

                    // Project-song assignment management
                    $songsGroup->post('/assignments', [ProjectSongAssignmentController::class, 'create']);
                    $songsGroup->post(
                        '/assignments/{id:[0-9]+}/update',
                        [ProjectSongAssignmentController::class, 'update']
                    );
                    $songsGroup->post(
                        '/assignments/{id:[0-9]+}/delete',
                        [ProjectSongAssignmentController::class, 'delete']
                    );
                }
            )->add(new RoleMiddleware(gates: ['requiresSongLibraryManagement']));

            // Budget routes
            if ($settings['modules']['budget'] ?? false) {
                // Read-only view: finance readers + budget managers.
                $group->get('/budget', [BudgetController::class, 'index'])
                    ->add(new RoleMiddleware(gates: ['requiresBudgetRead']));

                // Write actions: budget managers only.
                $group->group(
                    '',
                    function (RouteCollectorProxy $budgetGroup) {
                        $budgetGroup->post('/budget/categories', [BudgetController::class, 'createCategory']);
                        $budgetGroup->post(
                            '/budget/categories/{id:[0-9]+}/update',
                            [BudgetController::class, 'updateCategory']
                        );
                        $budgetGroup->post(
                            '/budget/categories/{id:[0-9]+}/delete',
                            [BudgetController::class, 'deleteCategory']
                        );
                        $budgetGroup->post(
                            '/budget/categories/{id:[0-9]+}/items',
                            [BudgetController::class, 'createItem']
                        );
                        $budgetGroup->post(
                            '/budget/items/{id:[0-9]+}/update',
                            [BudgetController::class, 'updateItem']
                        );
                        $budgetGroup->post(
                            '/budget/items/{id:[0-9]+}/delete',
                            [BudgetController::class, 'deleteItem']
                        );
                    }
                )->add(new RoleMiddleware(gates: ['requiresBudgetManagement']));
            }

            if ($settings['modules']['newsletter'] ?? false) {
                // Authenticated users can access their own newsletter archive and previews.
                $group->get('/newsletters/archive', [NewsletterController::class, 'archive']);
                $group->get('/newsletters/{id:[0-9]+}/preview', [NewsletterController::class, 'preview']);
                $group->get('/newsletters/{id:[0-9]+}/read', [NewsletterController::class, 'read']);
                $group->get(
                    '/newsletters/{id:[0-9]+}/preview-frame',
                    [NewsletterController::class, 'previewFrame']
                );

                // Newsletter management
                $group->group(
                    '',
                    function (RouteCollectorProxy $newsletterGroup) {
                        $newsletterGroup->get('/newsletters', [NewsletterController::class, 'index']);
                        $newsletterGroup->get('/newsletters/create', [NewsletterController::class, 'create']);
                        $newsletterGroup->get(
                            '/newsletters/placeholders',
                            [NewsletterController::class, 'placeholders']
                        );
                        $newsletterGroup->post('/newsletters', [NewsletterController::class, 'store']);
                        $newsletterGroup->post(
                            '/newsletters/resolve-recipients-preview',
                            [NewsletterController::class, 'resolveRecipientsPreview']
                        );
                        $newsletterGroup->get(
                            '/newsletters/{id:[0-9]+}/edit',
                            [NewsletterController::class, 'edit']
                        );
                        $newsletterGroup->get(
                            '/newsletters/{id:[0-9]+}/details',
                            [NewsletterController::class, 'details']
                        );
                        $newsletterGroup->post('/newsletters/{id:[0-9]+}', [NewsletterController::class, 'update']);
                        $newsletterGroup->post(
                            '/newsletters/{id:[0-9]+}/send',
                            [NewsletterController::class, 'send']
                        );
                        $newsletterGroup->post(
                            '/newsletters/{id:[0-9]+}/preview-render',
                            [NewsletterController::class, 'previewRender']
                        );
                        $newsletterGroup->post(
                            '/newsletters/{id:[0-9]+}/attachments',
                            [NewsletterController::class, 'uploadAttachments']
                        );
                        $newsletterGroup->post(
                            '/newsletters/{id:[0-9]+}/attachments/{attachment_id:[0-9]+}/mode',
                            [NewsletterController::class, 'updateAttachmentMode']
                        );
                        $newsletterGroup->post(
                            '/newsletters/{id:[0-9]+}/attachments/{attachment_id:[0-9]+}/delete',
                            [NewsletterController::class, 'deleteAttachment']
                        );
                        $newsletterGroup->post(
                            '/newsletters/{id:[0-9]+}/test-mail',
                            [NewsletterController::class, 'testMail']
                        );
                        $newsletterGroup->post(
                            '/newsletters/{id:[0-9]+}/save-as-template',
                            [NewsletterTemplateController::class, 'storeFromNewsletter']
                        );
                        $newsletterGroup->get(
                            '/newsletters/template/{id:[0-9]+}',
                            [NewsletterTemplateController::class, 'show']
                        );
                        $newsletterGroup->get(
                            '/newsletters/{id:[0-9]+}/check-lock',
                            [NewsletterController::class, 'checkLock']
                        );
                        $newsletterGroup->post(
                            '/newsletters/{id:[0-9]+}/renew-lock',
                            [NewsletterController::class, 'renewLock']
                        );
                        $newsletterGroup->post(
                            '/newsletters/{id:[0-9]+}/release-lock',
                            [NewsletterController::class, 'releaseLock']
                        );
                        $newsletterGroup->post(
                            '/newsletters/{id:[0-9]+}/force-unlock',
                            [NewsletterController::class, 'forceUnlock']
                        );
                        $newsletterGroup->post(
                            '/newsletters/{id:[0-9]+}/delete',
                            [NewsletterController::class, 'deleteDraft']
                        );

                        // Newsletter template management
                        $newsletterGroup->get('/newsletters/templates', [NewsletterTemplateController::class, 'index']);
                        $newsletterGroup->post('/newsletters/templates', [NewsletterTemplateController::class, 'store']);
                        $newsletterGroup->get(
                            '/newsletters/templates/{id:[0-9]+}/edit',
                            [NewsletterTemplateController::class, 'edit']
                        );
                        $newsletterGroup->post(
                            '/newsletters/templates/{id:[0-9]+}',
                            [NewsletterTemplateController::class, 'update']
                        );
                        $newsletterGroup->post(
                            '/newsletters/templates/{id:[0-9]+}/clone',
                            [NewsletterTemplateController::class, 'clone']
                        );
                    }
                )->add(new RoleMiddleware(gates: ['requiresNewsletterManagement']));
            }

            // Mail Queue Management
            $group->group(
                '',
                function (RouteCollectorProxy $mailQueueGroup) {
                    // Canonical admin URLs
                    $mailQueueGroup->get('/admin/mail-queue', [MailQueueController::class, 'index']);
                    $mailQueueGroup->get('/admin/mail-queue/{id:[0-9]+}', [MailQueueController::class, 'show']);
                    $mailQueueGroup->post('/admin/mail-queue/{id:[0-9]+}/retry', [MailQueueController::class, 'retrySingle']);
                    $mailQueueGroup->post('/admin/mail-queue/retry-all-dead', [MailQueueController::class, 'retryAllDead']);

                    // Backward-compatible aliases
                    $mailQueueGroup->get('/mail-queue', [MailQueueController::class, 'index']);
                    $mailQueueGroup->get('/mail-queue/{id:[0-9]+}', [MailQueueController::class, 'show']);
                    $mailQueueGroup->post('/mail-queue/{id:[0-9]+}/retry', [MailQueueController::class, 'retrySingle']);
                    $mailQueueGroup->post('/mail-queue/retry-all-dead', [MailQueueController::class, 'retryAllDead']);
                }
            )->add(new RoleMiddleware(gates: ['requiresMailQueueManagement']));

            // Backup management
            $group->group(
                '',
                function (RouteCollectorProxy $backupGroup) {
                    $backupGroup->get('/backups', [BackupController::class, 'index']);
                    $backupGroup->post('/backups', [BackupController::class, 'store']);
                    $backupGroup->post('/backups/{id:[A-Za-z0-9_]+}/restore', [BackupController::class, 'restore']);
                    $backupGroup->post('/backups/{id:[A-Za-z0-9_]+}/delete', [BackupController::class, 'delete']);
                    $backupGroup->get('/backups/{id:[A-Za-z0-9_]+}/download', [BackupController::class, 'download']);
                }
            )->add(new RoleMiddleware(gates: ['requiresBackupManagement']));

            // Speicherplatz-Übersicht
            $group->get('/storage', [StorageController::class, 'index'])
                ->add(new RoleMiddleware(gates: ['requiresStorageManagement']));

            // Dev-only seed endpoint, still protected by admin permission.
            $group->post('/dev/seed', [DevSeedController::class, 'run'])
                ->add(new RoleMiddleware(gates: ['requiresUserManagement']));
        }
    )->add(AuthMiddleware::class);
};
