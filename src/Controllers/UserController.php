<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\AccessDenial;
use App\Controllers\Concerns\FlashMessages;
use App\Util\PasswordHasher;
use App\Util\SessionRights;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use App\Queries\UserQuery;
use App\Logging\ExceptionLogContext;
use App\Persistence\UserPersistence;
use App\Persistence\ProjectPersistence;
use App\Policies\RoleAssignmentPolicy;
use App\Policies\UserEditPolicy;
use App\Models\User;
use App\Models\Role;
use App\Models\VoiceGroup;
use App\Models\SubVoice;
use App\Models\Project;
use App\Services\ModalFormService;
use App\Models\AppSetting;
use App\Models\InvitationToken;
use App\Services\Mailer;
use App\Services\MailQueueService;
use App\Services\NameFormatterService;
use App\Util\AppUrlResolver;
use App\Util\InvitationHandoffLink;
use App\Util\MailBranding;
use App\Util\InputValidator;
use Psr\Log\LoggerInterface;

class UserController
{
    use AccessDenial;
    use FlashMessages;

    /** Sperrgrund, wenn sonst niemand mehr an die Mitgliederverwaltung käme. */
    private const LAST_MANAGER_MESSAGE = 'Das ist das letzte Mitglied mit Mitgliederverwaltung. '
        . 'Vergib das Recht zuerst an ein anderes Mitglied.';

    /** Sperrgrund, solange das Mitglied noch mehr als die einfache Mitgliedschaft hält. */
    private const ELEVATED_ROLE_MESSAGE = 'Dieses Mitglied hält noch eine Rolle mit erweiterten Rechten. '
        . 'Nimm ihm zuerst alle Rollen bis auf die einfache Mitgliedschaft ab, dann lässt es sich archivieren.';

    private Twig $view;
    private UserQuery $userQuery;
    private UserPersistence $userPersistence;
    private ProjectPersistence $projectPersistence;
    private MailQueueService $mailQueueService;
    private LoggerInterface $logger;
    private UserEditPolicy $userEditPolicy;

    /** Merker für minimalRoleLevel(); null heißt "noch nicht ermittelt". */
    private ?int $minimalRoleLevel = null;

    /**
     * Aus dem Container, damit die Namen in den Meldungen der Sammelaktionen dem
     * eingestellten Namensformat folgen - wie überall sonst.
     */
    private NameFormatterService $nameFormatter;

    public function __construct(
        Twig $view,
        UserQuery $userQuery,
        UserPersistence $userPersistence,
        ProjectPersistence $projectPersistence,
        MailQueueService $mailQueueService,
        LoggerInterface $logger,
        UserEditPolicy $userEditPolicy,
        NameFormatterService $nameFormatter
    ) {
        $this->nameFormatter = $nameFormatter;
        $this->view = $view;
        $this->userQuery = $userQuery;
        $this->userPersistence = $userPersistence;
        $this->projectPersistence = $projectPersistence;
        $this->mailQueueService = $mailQueueService;
        $this->logger = $logger;
        $this->userEditPolicy = $userEditPolicy;
    }

    public function index(Request $request, Response $response): Response
    {
        $canManageUsers = SessionRights::current()->has('can_manage_users');
        $userLevel = SessionRights::current()->level();
        $myVgs = SessionRights::current()->voiceGroupIds();

        $params = $request->getQueryParams();
        $showArchived = isset($params['archived']) && $params['archived'] === '1';

        if ($showArchived && !$canManageUsers) {
            $showArchived = false;
        }

        if ($showArchived) {
            // Das Archiv steht ohnehin nur dem übergreifenden Recht offen, siehe oben.
            $users = $this->userQuery->getArchivedUsers();
        } elseif ($canManageUsers) {
            $users = $this->userQuery->getActiveUsers();
        } else {
            // Die Einschränkung läuft in der Abfrage, nicht als filter() über alle
            // aktiven Mitglieder: die Datenbank liefert gleich nur die eigenen
            // Stimmgruppen. Ohne eigene Stimmgruppe bleibt die Liste leer.
            $users = $this->userQuery->getUsersForVoiceGroups($myVgs);
        }

        $roles = Role::orderBy('hierarchy_level')->orderBy('name')->get();
        $voiceGroups = VoiceGroup::orderBy('id')->get();
        $subVoices = SubVoice::orderBy('name')->get();
        $projects = Project::query()->chronological()->get();

        foreach ($users as $user) {
            $user->setAttribute('project_ids', $user->projects->pluck('id')->toArray());
            $user->setAttribute('voice_group_ids', $user->voiceGroups->pluck('id')->toArray());
            $pivots = [];
            foreach ($user->voiceGroups as $vg) {
                $pivots[$vg->id] = $vg->pivot->sub_voice_id;
            }
            $user->setAttribute('voice_group_pivots', $pivots);
        }

        if (!$canManageUsers) {
            $roles = $roles->filter(fn($r) => $r->hierarchy_level < $userLevel);
            $voiceGroups = $voiceGroups->filter(fn($vg) => in_array($vg->id, $myVgs));
        }

        ['success' => $success, 'error' => $error] = $this->takeFlash();

        // Get create form state
        $createService = new ModalFormService('user_create');
        $createState = $createService->getState();
        $createService->clear();

        // Edit form state is consumed by the lazy-loaded fragment endpoint
        // (editForm()), not here, so index() must not read or clear it. On a
        // validation error update() redirects to /users?edit={id}; the shell
        // auto-opens and the fragment reads the scoped state on its own request.
        $hasModalError = $createState['open_modal'];

        $canEditMember = [];
        // Ob archiviert werden darf, hängt auch an den Rollen des Mitglieds -
        // die Liste zeigt den Knopf deshalb nur, wo der Klick auch durchgeht.
        // Absichtlich ohne die Prüfung auf den letzten Mitgliederverwalter: die
        // kostet zwei Abfragen je Zeile, und sie trifft genau ein Mitglied, das
        // beim Klick eine eigene Meldung bekommt.
        $canArchiveMember = [];
        $minimalRoleLevel = $this->minimalRoleLevel();
        foreach ($users as $user) {
            if ($this->userEditPolicy->canEdit($user)) {
                $canEditMember[(int) $user->id] = true;
            }

            if ($this->userEditPolicy->canDeactivate($user, $minimalRoleLevel)) {
                $canArchiveMember[(int) $user->id] = true;
            }
        }

        $openEditUserId = null;
        $requestedEditId = (int) ($params['edit'] ?? 0);
        if ($requestedEditId > 0 && !$showArchived && isset($canEditMember[$requestedEditId])) {
            $openEditUserId = $requestedEditId;
        }

        return $this->view->render($response, 'users/manage.twig', [
            'users' => $users,
            'roles' => $roles,
            'voice_groups' => $voiceGroups,
            'sub_voices' => $subVoices,
            'projects' => $projects,
            // Kein rohes Sitzungsflag mehr: Ob eine Zeile bearbeitbar ist, steht in
            // `can_edit_member` und kommt aus derselben Policy, die editForm() und
            // update() vor dem Schreiben befragen. `can_edit_users` war weder das
            // eine noch das andere - für jede Sitzung ohne can_manage_users stand
            // es hart auf `true`, und die Vorlage hing die Knöpfe jeder Zeile
            // daran. `can_manage_project_members` ging danach als einziges noch
            // roh mit und entschied über die Spalte "Laufendes Projekt"; es war
            // gegenüber `can_edit_member` redundant, denn wer das Recht hält, bei
            // dem ist canEditProjects() für jede aktive Zeile wahr und damit auch
            // canEdit(). Die Spalte hängt deshalb allein an dieser Antwort.
            // Die Freigabe des Projektfelds im Anlegen-Dialog kommt aus derselben
            // Policy wie die Schreibprüfung in create(). Die Vorlage setzte sie
            // zuvor selbst aus zwei Sitzungsschlüsseln zusammen.
            'can_assign_projects_on_create' => $this->userEditPolicy->canAssignProjectsOnCreate(),
            'show_archived' => $showArchived,
            'success' => $success,
            'error' => $error,
            'has_modal_error' => $hasModalError,
            'modal_form_create' => $createState,
            'can_edit_member' => $canEditMember,
            'can_archive_member' => $canArchiveMember,
            'open_edit_user_id' => $openEditUserId,
            'default_role_ids' => $this->defaultRoleIds($roles, $minimalRoleLevel),
            // Das Anlegen-Formular bietet nur an, was create() auch übernimmt.
            'assignable_role_ids' => $this->assignableRoleIds($roles),
        ]);
    }

    /**
     * Die Rolle, die der Anlegen-Dialog vorkreuzt: die einfache Mitgliedschaft.
     *
     * Rollen sind pro Installation frei, einen festen Namen gibt es nicht. Als
     * einfache Mitgliedschaft gilt die Rolle auf der niedrigsten Stufe - so hält
     * es auch die Archivier-Regel. Teilen sich zwei Rollen diese Stufe, ist nicht
     * eindeutig, welche gemeint ist; dann bleibt nichts vorgekreuzt.
     *
     * @param iterable<Role> $roles
     * @return list<int>
     */
    private function defaultRoleIds(iterable $roles, int $minimalRoleLevel): array
    {
        $lowest = [];
        foreach ($roles as $role) {
            if ((int) $role->hierarchy_level === $minimalRoleLevel) {
                $lowest[] = (int) $role->id;
            }
        }

        return count($lowest) === 1 ? $lowest : [];
    }

    public function create(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $submitAction = InputValidator::asString($data['submit_action'] ?? 'save');

        $firstName = trim(InputValidator::asString($data['first_name'] ?? null));
        $lastName = trim(InputValidator::asString($data['last_name'] ?? null));
        $emailInput = trim(InputValidator::asString($data['email'] ?? null));

        $roleIds = $data['roles'] ?? [];
        $voiceGroupIds = $data['voice_groups'] ?? [];
        $subVoices = $data['sub_voices'] ?? [];

        $canManageUsers = SessionRights::current()->has('can_manage_users');
        $userLevel = SessionRights::current()->level();
        $myVgs = SessionRights::current()->voiceGroupIds();

        $formData = [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $emailInput,
            'roles' => array_map('intval', (array) $roleIds),
            'voice_groups' => array_map('intval', (array) $voiceGroupIds),
            'sub_voices' => array_map('intval', (array) $subVoices),
        ];

        if (!$canManageUsers) {
            $allowedRoles = Role::where('hierarchy_level', '<', $userLevel)->pluck('id')->toArray();
            $roleIds = array_intersect((array) $roleIds, $allowedRoles);

            $voiceGroupIds = array_intersect((array) $voiceGroupIds, $myVgs);
            if (empty($voiceGroupIds)) {
                $createService = new ModalFormService('user_create');
                $createService->setError('Du musst mindestens eine deiner Stimmgruppen zuweisen.', $formData);
                return $response->withHeader('Location', '/users')->withStatus(302);
            }
        }

        // Never allow assigning a role that outranks the actor's own hierarchy level.
        $roleIds = $this->capRoleIdsToActorLevel($roleIds);

        if (!$firstName || !$lastName || !$emailInput || empty($roleIds)) {
            $createService = new ModalFormService('user_create');
            $createService->setError('Bitte fülle alle Pflichtfelder aus (inkl. mind. einer Rolle).', $formData);
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        // Die Spalte fasst 255 Zeichen; ohne diese Grenze käme ein zu langer Wert
        // als QueryException und damit als 500 zurück statt als Formularhinweis.
        // Kleingeschrieben gespeichert, über InputValidator::validateEmail(): Das
        // Zurücksetzen des Passworts schreibt die Adresse seit immer klein
        // (sendResetLink), das Anlegen bisher so, wie sie eingegeben wurde. Heute
        // fällt das nicht auf, weil die Kollation der Tabelle Groß- und
        // Kleinschreibung gleich behandelt - würde die Datenbank je auf eine
        // _bin-Kollation umgestellt, fände das Zurücksetzen das Konto nicht mehr.
        // Der Aufruf prüft zugleich die Form, deshalb entfällt das frühere
        // filter_var() an dieser Stelle; die Längengrenze bleibt, weil
        // validateEmail() sie nicht kennt.
        $email = InputValidator::validateEmail($emailInput);
        if ($email === null || strlen($email) > 254) {
            $createService = new ModalFormService('user_create');
            $createService->setError('Bitte gib eine gültige E-Mail-Adresse ein.', $formData);
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        if (User::where('email', $email)->exists()) {
            $createService = new ModalFormService('user_create');
            $createService->setError('Diese E-Mail-Adresse wird bereits verwendet.', $formData);
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        try {
            $user = new User();
            $user->first_name = $firstName;
            $user->last_name = $lastName;
            $user->email = $email;
            // users.password is NOT NULL in the current schema; generate an internal one-time placeholder hash
            $temporaryPassword = bin2hex(random_bytes(32));
            $user->password = PasswordHasher::hash($temporaryPassword);
            $user->is_active = 1;

            // Gleich ins laufende Projekt setzen statt anlegen, suchen, bearbeiten.
            // Dieselbe Rechteregel wie in update(), und jetzt auch wirklich
            // dieselbe: Hier stand sie als vierte Fassung aus der Sitzung
            // zusammengesetzt, und zwar eine weitere als die drei, die der
            // Review-Lauf 59 beim Bearbeiten zusammengezogen hat.
            $projectIds = $this->userEditPolicy->canAssignProjectsOnCreate()
                ? (array) ($data['projects'] ?? [])
                : null;

            // Konto, Rollen, Stimmgruppen und Projekte in einer Transaktion: Scheitert
            // die Zuordnung, bleibt kein Mitglied ohne sie zurück. Protokolliert wird
            // erst danach - vorher stünde "User created" für ein Konto, das es nicht gibt.
            $this->userPersistence->saveWithAssignments(
                $user,
                array_values($roleIds),
                self::buildVoiceGroupPivot((array) $voiceGroupIds, (array) $subVoices),
                $projectIds
            );

            $this->logger->info('User created.', [
                'event' => 'user.created',
                'user_id' => (int) $user->id,
            ]);

            foreach (array_map('intval', $roleIds) as $assignedRoleId) {
                $this->logger->info('Role assigned to user.', [
                    'event' => 'user.role.assigned',
                    'user_id' => (int) $user->id,
                    'role_id' => $assignedRoleId,
                ]);
            }

            // Einladen nur mit Mitgliederverwaltung - dieselbe Regel wie invite()
            // und bulkInvite(). Ohne das Recht wird angelegt, aber nichts verschickt.
            if ($submitAction === 'save_and_invite' && $canManageUsers) {
                $inviteResult = $this->sendInvitationEmail($user, $request);
                if ($inviteResult['success']) {
                    $_SESSION['success'] = 'Mitglied erfolgreich angelegt und Einladungs-E-Mail gesendet.';
                } else {
                    $_SESSION['success'] = 'Mitglied erfolgreich angelegt.';
                    $_SESSION['error'] = $inviteResult['message'] ?? 'Einladungs-E-Mail konnte nicht gesendet werden.';
                }
            } else {
                $_SESSION['success'] = 'Mitglied erfolgreich angelegt.';
            }
        } catch (\Exception $e) {
            $this->logger->error(
                'User creation failed.',
                [
                    'event' => 'user.create.failed',
                    'email' => $email,
                ] + ExceptionLogContext::build($e)
            );
            $createService = new ModalFormService('user_create');
            $createService->setError('Fehler beim Anlegen des Mitglieds.', $formData);
        }

        return $response->withHeader('Location', '/users')->withStatus(302);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $canManageUsers = SessionRights::current()->has('can_manage_users');
        $userLevel = SessionRights::current()->level();
        $myVgs = SessionRights::current()->voiceGroupIds();

        $userId = (int) $args['id'];
        $targetUser = $this->userQuery->findIncludingArchived($userId);

        if (!$targetUser) {
            $_SESSION['error'] = 'Nutzer nicht gefunden.';
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        $targetVgIds = $targetUser->voiceGroups->pluck('id')->toArray();

        // Die Policy entscheidet über jede Stufe, damit Mitgliederliste, Formular
        // und Speichern nicht auseinanderlaufen: canEdit() öffnet das Formular,
        // canEditProfile() erlaubt das Schreiben der Mitgliedsdaten,
        // canEditProjects() das der Projektzuordnung.
        //
        // Die Rollenhierarchie stand hier zuvor als eigene Abweisung davor, und
        // zwar für das ganze Formular. Sie ist weg, weil sie zwei Dinge auf
        // einmal tat: Die Mitgliedsdaten schützt canEditProfile() selbst - ab
        // hier ist kein Weg mehr erreichbar, der an ihm vorbeiführt -, und für
        // die Projektzuordnung soll sie laut Antwort A aus Review-Lauf 87 gar
        // nicht mehr gelten. Als Sammelabweisung hätte sie die erlaubte
        // Zuordnung mitgesperrt, und die Begründung dafür stünde an einer
        // Stelle, die von der Policy nichts weiß.
        $canEditProjects = $this->userEditPolicy->canEditProjects($targetUser);
        $canEditProfile = $this->userEditPolicy->canEditProfile($targetUser);
        $canEditEmail = $this->userEditPolicy->canEditEmail($targetUser);

        if (!$canEditProfile && !$canEditProjects) {
            $this->logAccessDenied(['reason' => 'user.update.forbidden', 'user_id' => $userId]);
            $_SESSION['error'] = 'Du hast keine Berechtigung, dieses Mitglied zu bearbeiten.';
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        $data = (array) $request->getParsedBody();
        $firstName = trim(InputValidator::asString($data['first_name'] ?? null));
        $lastName = trim(InputValidator::asString($data['last_name'] ?? null));

        // Ohne can_edit_users bleibt die Adresse, wie sie ist. Ein übermittelter
        // Wert wird verworfen statt abgewiesen: das Formular zeigt das Feld dann
        // nur lesend an, ein trotzdem gesendeter Wert stammt nicht aus der
        // Oberfläche und darf die erlaubten Änderungen nicht blockieren.
        // Nur der eingereichte Wert wird normalisiert. Die gespeicherte Adresse
        // bleibt unangetastet, wenn das Feld gar nicht bearbeitet werden darf -
        // sonst schriebe ein Speichern, das die Adresse nicht anfasst, sie
        // kleingeschrieben zurück und löste ein `user.email.changed` aus.
        $emailInput = $canEditEmail
            ? trim(InputValidator::asString($data['email'] ?? null))
            : (string) $targetUser->email;

        $roleIds = $data['roles'] ?? [];
        $voiceGroupIds = $data['voice_groups'] ?? [];
        $subVoices = $data['sub_voices'] ?? [];
        $projectIds = array_values(array_filter(
            array_map('intval', (array) ($data['projects'] ?? [])),
            fn(int $id): bool => $id > 0
        ));

        // Wer nur can_manage_project_members hält, ändert ausschließlich die
        // Projektzuordnung. Die übrigen Formularfelder werden bewusst verworfen
        // statt validiert: sie stehen dieser Rolle nicht zu, und eine E-Mail-Kollision
        // im Zielkonto dürfte die erlaubte Projektzuordnung nicht blockieren.
        if (!$canEditProfile) {
            $this->projectPersistence->setUserProjects($userId, $projectIds);

            $this->logger->info('User project assignment changed.', [
                'event' => 'user.projects.changed',
                'user_id' => $userId,
                'project_ids' => $projectIds,
            ]);

            $_SESSION['success'] = 'Projektzuordnung erfolgreich aktualisiert.';
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        $formData = [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $emailInput,
            'roles' => array_map('intval', (array) $roleIds),
            'voice_groups' => array_map('intval', (array) $voiceGroupIds),
            'sub_voices' => array_map('intval', (array) $subVoices),
        ];

        if (!$canManageUsers) {
            $allowedRoles = Role::where('hierarchy_level', '<', $userLevel)->pluck('id')->toArray();

            $unmanageableRoles = $targetUser->roles->where('hierarchy_level', '>=', $userLevel)->pluck('id')->toArray();
            $roleIds = array_merge(array_intersect((array) $roleIds, $allowedRoles), $unmanageableRoles);

            $unmanageableVgs = array_diff($targetVgIds, $myVgs);
            $voiceGroupIds = array_merge(array_intersect((array) $voiceGroupIds, $myVgs), $unmanageableVgs);

            foreach ($unmanageableVgs as $uVg) {
                // Keep the old subvoice for unmanageable voice groups
                $vgPivot = $targetUser->voiceGroups->firstWhere('id', $uVg);
                if ($vgPivot && $vgPivot->pivot->sub_voice_id) {
                    $subVoices[$uVg] = $vgPivot->pivot->sub_voice_id;
                }
            }
        }

        // Never allow assigning a role that outranks the actor's own hierarchy level,
        // regardless of whether the actor is a global user manager.
        $roleIds = $this->capRoleIdsToActorLevel($roleIds);

        // Was der Handelnde nicht vergeben darf, darf er auch nicht wegnehmen: Das
        // Formular bietet solche Rollen nur gesperrt an, ihr Kästchen kommt also
        // nie mit. Ohne diese Zeile verlöre ein gleichrangiges Mitglied beim
        // Speichern still seine Rolle mit Rechten, die der Handelnde nicht hat.
        $roleIds = array_values(array_unique(array_merge(
            $roleIds,
            $this->lockedRoleIds($targetUser)
        )));

        // Gleichrangige dürfen einander verwalten - sonst könnten zwei Vorstände
        // einander nie vertreten. Damit lässt sich aber auch dem letzten
        // verbleibenden Mitgliederverwalter sein Recht entziehen, und danach kommt
        // niemand mehr an die Mitgliederverwaltung heran.
        if ($this->wouldDropLastUserManager($targetUser, $roleIds)) {
            $editService = new ModalFormService('user_edit_' . $userId);
            $editService->setError(
                'Das ist die letzte Rolle mit Mitgliederverwaltung. Vergib das Recht zuerst an '
                . 'ein anderes Mitglied.',
                $formData,
                [],
                false
            );
            return $response->withHeader('Location', '/users?edit=' . $userId)->withStatus(302);
        }

        if (!$firstName || !$lastName || !$emailInput || empty($roleIds)) {
            $editService = new ModalFormService('user_edit_' . $userId);
            $editService->setError(
                'Bitte fülle alle Pflichtfelder aus (inkl. mind. einer Rolle).',
                $formData,
                [],
                false
            );
            return $response->withHeader('Location', '/users?edit=' . $userId)->withStatus(302);
        }

        // Die Spalte fasst 255 Zeichen; ohne diese Grenze käme ein zu langer Wert
        // als QueryException und damit als 500 zurück statt als Formularhinweis.
        // Zur Kleinschreibung siehe create() - hier gilt sie nur für den
        // eingereichten Wert, siehe $emailInput oben.
        $email = $canEditEmail ? InputValidator::validateEmail($emailInput) : $emailInput;
        if ($email === null || strlen($email) > 254) {
            $editService = new ModalFormService('user_edit_' . $userId);
            $editService->setError('Bitte gib eine gültige E-Mail-Adresse ein.', $formData, [], false);
            return $response->withHeader('Location', '/users?edit=' . $userId)->withStatus(302);
        }

        // Email uniqueness check (excluding self)
        if (User::where('email', $email)->where('id', '!=', $userId)->exists()) {
            $editService = new ModalFormService('user_edit_' . $userId);
            $editService->setError('Diese E-Mail-Adresse wird bereits verwendet.', $formData, [], false);
            return $response->withHeader('Location', '/users?edit=' . $userId)->withStatus(302);
        }

        // Captured before the target is mutated below, so the log calls after a successful
        // save can report what actually changed instead of re-deriving it from the request.
        $previousEmail = $targetUser->email;
        $previousRoleIds = $targetUser->roles->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        try {
            // Passwords are never set here - members choose their own via the invitation
            // or password reset link, so no administrator ever learns another member's password.
            $targetUser->first_name = $firstName;
            $targetUser->last_name = $lastName;
            $targetUser->email = $email;


            // $voiceGroupIds steht bereits fest: Für einen globalen Verwalter ist es die
            // Auswahl aus dem Formular, sonst hat der Block oben die eigenen Gruppen mit
            // den nicht verwaltbaren zusammengeführt und deren Untergruppen in $subVoices
            // gesichert. Die frühere zweite Berechnung an dieser Stelle war Wort für Wort
            // dieselbe und lieferte zwangsläufig dasselbe Ergebnis.
            //
            // can_manage_project_members reicht projektübergreifend, deshalb wird die
            // Projektauswahl hier nicht mehr auf die eigenen Projekte gefiltert.
            //
            // Die Policy entscheidet allein; das rohe `can_edit_users` aus der
            // Sitzung lag hier zuvor als zweite Bedingung daneben, und editForm()
            // schaltete die Kästchen nach einer dritten Regel frei. Eine Quelle -
            // sonst zeigt das Formular ein Feld, das das Speichern still verwirft.
            //
            // Konto, Rollen, Stimmgruppen und Projekte in einer Transaktion: Scheitert
            // die Zuordnung, bleiben Name und Rollen beim alten Stand. Protokolliert
            // wird erst danach.
            $this->userPersistence->saveWithAssignments(
                $targetUser,
                $roleIds,
                self::buildVoiceGroupPivot((array) $voiceGroupIds, (array) $subVoices),
                $canEditProjects ? $projectIds : null
            );

            if ($previousEmail !== $email) {
                $this->logger->info('User email changed.', [
                    'event' => 'user.email.changed',
                    'user_id' => (int) $targetUser->id,
                    'old_email' => $previousEmail,
                    'new_email' => $email,
                ]);
            }

            $newRoleIds = array_map('intval', $roleIds);
            foreach (array_diff($newRoleIds, $previousRoleIds) as $assignedRoleId) {
                $this->logger->info('Role assigned to user.', [
                    'event' => 'user.role.assigned',
                    'user_id' => (int) $targetUser->id,
                    'role_id' => $assignedRoleId,
                ]);
            }
            foreach (array_diff($previousRoleIds, $newRoleIds) as $revokedRoleId) {
                $this->logger->info('Role revoked from user.', [
                    'event' => 'user.role.revoked',
                    'user_id' => (int) $targetUser->id,
                    'role_id' => $revokedRoleId,
                ]);
            }

            $_SESSION['success'] = 'Mitglied erfolgreich aktualisiert.';
        } catch (\Exception $e) {
            $this->logger->error(
                'User update failed.',
                [
                    'event' => 'user.update.failed',
                    'user_id' => $userId,
                    'exception' => $e,
                ]
            );
            $editService = new ModalFormService('user_edit_' . $userId);
            $editService->setError('Fehler beim Speichern.', $formData, [], false);
            return $response->withHeader('Location', '/users?edit=' . $userId)->withStatus(302);
        }

        return $response->withHeader('Location', '/users')->withStatus(302);
    }

    /**
     * Renders the edit form for a single member as an HTML fragment, loaded lazily
     * into the shared #editUserModal shell on /users. Rendering the form once per
     * request (instead of once per user inline) keeps the /users response small
     * enough to stay inside nginx's FastCGI memory buffer.
     */
    public function editForm(Request $request, Response $response, array $args): Response
    {
        $userId = (int) $args['id'];
        $targetUser = $this->userQuery->findIncludingArchived($userId);

        if (!$targetUser) {
            $response->getBody()->write(
                '<div class="modal-content"><div class="modal-body">'
                . '<div class="alert alert-danger mb-0">Mitglied nicht gefunden.</div>'
                . '</div></div>'
            );
            return $response->withStatus(404);
        }

        // Mirror update()'s guards: never expose an editable form the actor could not save.
        if (!$this->userEditPolicy->canEdit($targetUser)) {
            $this->logAccessDenied(['reason' => 'user.edit_form.forbidden', 'user_id' => $userId]);
            $response->getBody()->write(
                '<div class="modal-content"><div class="modal-body">'
                . '<div class="alert alert-danger mb-0">Keine Berechtigung, dieses Mitglied zu bearbeiten.</div>'
                . '</div></div>'
            );
            return $response->withStatus(403);
        }

        $canManageUsers = SessionRights::current()->has('can_manage_users');
        $userLevel = SessionRights::current()->level();
        $myVgs = SessionRights::current()->voiceGroupIds();
        // Deckt sich mit der Schreibprüfung in update(): ohne dieses Recht zeigt das
        // Formular nur die Projektzuordnung, damit niemand Felder ausfüllt, die beim
        // Speichern stillschweigend verworfen würden.
        $canEditProfile = $this->userEditPolicy->canEditProfile($targetUser);

        $roles = Role::orderBy('hierarchy_level')->orderBy('name')->get();
        $voiceGroups = VoiceGroup::orderBy('id')->get();
        $subVoices = SubVoice::orderBy('name')->get();
        $projects = Project::query()->chronological()->get();

        if (!$canManageUsers) {
            $roles = $roles->filter(fn($r) => $r->hierarchy_level < $userLevel);
            $voiceGroups = $voiceGroups->filter(fn($vg) => in_array($vg->id, $myVgs));
        }

        // Angeboten wird, was update() übernimmt. Eine Rolle des Mitglieds, die die
        // Sitzung nicht vergeben darf, bleibt sichtbar, aber gesperrt - update()
        // lässt sie ohnehin stehen.
        $assignableRoleIds = $this->assignableRoleIds($roles);
        $lockedRoleIds = $this->lockedRoleIds($targetUser);
        $roles = $roles->filter(
            static fn($r): bool => in_array((int) $r->id, $assignableRoleIds, true)
                || in_array((int) $r->id, $lockedRoleIds, true)
        );
        $lockedRoleIds = array_values(array_filter(
            $lockedRoleIds,
            static fn (int $id): bool => $roles->contains('id', $id)
        ));

        $targetUser->setAttribute('project_ids', $targetUser->projects->pluck('id')->toArray());
        $targetUser->setAttribute('voice_group_ids', $targetUser->voiceGroups->pluck('id')->toArray());
        $pivots = [];
        foreach ($targetUser->voiceGroups as $vg) {
            $pivots[$vg->id] = $vg->pivot->sub_voice_id;
        }
        $targetUser->setAttribute('voice_group_pivots', $pivots);

        $editService = new ModalFormService('user_edit_' . $userId);
        $editState = $editService->getState();
        $editService->clear();

        return $this->view->render($response, 'partials/user_edit_form.twig', [
            'user' => $targetUser,
            'roles' => $roles->values(),
            'locked_role_ids' => $lockedRoleIds,
            'voice_groups' => $voiceGroups->values(),
            'sub_voices' => $subVoices,
            'projects' => $projects,
            'can_edit_profile' => $canEditProfile,
            // Adresse und Einladung hängen an der Mitgliederverwaltung, nicht am
            // Bearbeiten-Recht: siehe UserEditPolicy::canEditEmail().
            'can_edit_email' => $this->userEditPolicy->canEditEmail($targetUser),
            // Woran die gesperrte Adresse liegt: an der Stufe des Ziels oder am
            // fehlenden Recht. Der Hinweis unter dem Feld nannte zuvor immer das
            // Recht - bei einem Gleichrangigen also genau das, was die Person hält.
            'email_locked_by_rank' => $this->userEditPolicy->emailLockedByRank($targetUser),
            'can_invite' => $canManageUsers,
            // Dieselbe Antwort, die update() vor dem Schreiben einholt. Zuvor stand
            // hier `can_edit_users`, und zwar auf `true` gesetzt für jede Sitzung ohne
            // can_manage_users: die Projekt-Kästchen standen damit auch einer
            // Stimmvertretung offen, deren Speichern sie stillschweigend verwarf.
            'can_edit_projects' => $this->userEditPolicy->canEditProjects($targetUser),
            'edit_state' => $editState,
            'default_role_ids' => $this->defaultRoleIds($roles, $this->minimalRoleLevel()),
        ]);
    }

    public function deactivate(Request $request, Response $response, array $args): Response
    {
        $userId = (int) $args['id'];

        if ($userId === (int) ($_SESSION['user_id'] ?? 0)) {
            $_SESSION['error'] = 'Du kannst dein eigenes Konto nicht archivieren.';
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        $targetUser = $this->userQuery->findIncludingArchived($userId);
        if (!$targetUser) {
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        // Dieselbe Befugnis wie beim Wiederherstellen und bei der Sammelaktion.
        // Sie hier ein drittes Mal aus der Sitzung zusammenzusetzen war der Weg,
        // auf dem die Liste einen Archivieren-Knopf anbieten konnte, den der
        // Klick danach abwies.
        if (!$this->canArchiveTargetUser($targetUser)) {
            $this->logAccessDenied(['reason' => 'user.archive.forbidden', 'user_id' => $userId]);
            $_SESSION['error'] = 'Du hast keine Berechtigung, dieses Mitglied zu archivieren.';
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        if ($this->isLastUserManager($targetUser)) {
            $_SESSION['error'] = self::LAST_MANAGER_MESSAGE;
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        // Eigene Meldung statt der Sammelabweisung aus canDeactivateTargetUser():
        // hier ist nichts verboten, sondern nur noch nicht vorbereitet, und die
        // Meldung sagt, was zu tun ist.
        if ($this->userEditPolicy->holdsRoleAboveMinimalLevel($targetUser, $this->minimalRoleLevel())) {
            $_SESSION['error'] = self::ELEVATED_ROLE_MESSAGE;
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        $targetUser->is_active = 0;
        $this->userPersistence->save($targetUser);

        $this->logger->info('User deactivated.', [
            'event' => 'user.deactivated',
            'user_id' => (int) $targetUser->id,
        ]);

        $_SESSION['success'] = 'Mitglied wurde archiviert. Im Archiv lässt es sich jederzeit wiederherstellen.';
        return $response->withHeader('Location', '/users')->withStatus(302);
    }

    public function bulkDeactivate(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $sourceIds = $data['user_ids'] ?? [];

        if (is_string($sourceIds)) {
            $sourceIds = explode(',', $sourceIds);
        }

        $ids = array_values(array_filter(array_map('intval', (array) $sourceIds)));

        if (empty($ids)) {
            $_SESSION['error'] = 'Keine Mitglieder ausgewählt.';
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        $processed = 0;
        $skipped = [];

        foreach ($ids as $id) {
            if ($id === (int) ($_SESSION['user_id'] ?? 0)) {
                $skipped[] = 'dein eigenes Konto';
                continue;
            }

            $targetUser = $this->userQuery->findIncludingArchived($id);
            if (!$targetUser) {
                $skipped[] = 'ein nicht mehr vorhandenes Mitglied';
                continue;
            }

            if (!$this->canDeactivateTargetUser($targetUser)) {
                $skipped[] = $this->skippedMember($targetUser, $this->archiveSkipReason($targetUser));
                continue;
            }

            $targetUser->is_active = 0;
            $this->userPersistence->save($targetUser);

            $this->logger->info('User deactivated.', [
                'event' => 'user.deactivated',
                'user_id' => (int) $targetUser->id,
            ]);

            $processed++;
        }

        $_SESSION['success'] = sprintf('%d archiviert.', $processed) . $this->skippedSummary($skipped);

        return $response->withHeader('Location', '/users')->withStatus(302);
    }

    /**
     * Einladung an die ausgewählten Mitglieder.
     *
     * Dieselben Regeln wie invite(): nur mit Mitgliederverwaltung, kein
     * archiviertes und kein ranghöheres Konto. Das eigene Konto fällt ebenfalls
     * heraus - die Einladung setzte das eigene Passwort zurück. Was nicht geht,
     * wird übersprungen und gezählt; ein Fehlschlag beim Einreihen ebenso.
     */
    public function bulkInvite(Request $request, Response $response): Response
    {
        if (!SessionRights::current()->has('can_manage_users')) {
            $this->logAccessDenied(['reason' => 'user.bulk_invite.forbidden', 'permission' => 'can_manage_users']);
            $_SESSION['error'] = 'Du hast keine Berechtigung, Einladungen zu verschicken.';
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        $data = (array) $request->getParsedBody();
        $sourceIds = $data['user_ids'] ?? [];
        if (is_string($sourceIds)) {
            $sourceIds = explode(',', $sourceIds);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $sourceIds))));

        if ($ids === []) {
            $_SESSION['error'] = 'Keine Mitglieder ausgewählt.';
            return $response->withHeader('Location', '/users')->withStatus(302);
        }

        $sent = 0;
        $skipped = [];
        $actorId = (int) ($_SESSION['user_id'] ?? 0);

        foreach ($ids as $id) {
            if ($id === $actorId) {
                $skipped[] = 'dein eigenes Konto';
                continue;
            }

            $targetUser = $this->userQuery->findIncludingArchived($id);
            if (!$targetUser) {
                $skipped[] = 'ein nicht mehr vorhandenes Mitglied';
                continue;
            }

            if (!(bool) $targetUser->is_active) {
                $skipped[] = $this->skippedMember($targetUser, 'archiviert');
                continue;
            }

            if ($this->outranksActor($targetUser)) {
                $skipped[] = $this->skippedMember($targetUser, 'keine Berechtigung');
                continue;
            }

            if ($targetUser->usesApp()) {
                $skipped[] = $this->skippedMember($targetUser, 'nutzt die App schon');
                continue;
            }

            if ($this->sendInvitationEmail($targetUser, $request)['success']) {
                $sent++;
            } else {
                $skipped[] = $this->skippedMember($targetUser, 'Versand fehlgeschlagen');
            }
        }

        $_SESSION['success'] = sprintf(
            'Einladung an %d %s verschickt.',
            $sent,
            $sent === 1 ? 'Mitglied' : 'Mitglieder'
        ) . $this->skippedSummary($skipped);

        return $response->withHeader('Location', '/users')->withStatus(302);
    }

    /**
     * Warum eine Sammelaktion ein Mitglied nicht archiviert hat - in derselben
     * Reihenfolge wie die Prüfungen in deactivate(). Die Meldung zählte vorher
     * nur "1 übersprungen", und wer wissen wollte, wen es traf, musste die
     * Auswahl Zeile für Zeile nachprüfen.
     */
    private function archiveSkipReason(User $targetUser): string
    {
        if (!$this->canArchiveTargetUser($targetUser)) {
            return 'keine Berechtigung';
        }

        if ($this->isLastUserManager($targetUser)) {
            return 'letzte Person mit Mitgliederverwaltung';
        }

        if ($this->userEditPolicy->holdsRoleAboveMinimalLevel($targetUser, $this->minimalRoleLevel())) {
            return 'hält noch eine erweiterte Rolle';
        }

        return 'keine Berechtigung';
    }

    private function skippedMember(User $targetUser, string $reason): string
    {
        return $this->nameFormatter->formatPerson($targetUser) . ' (' . $reason . ')';
    }

    /**
     * "Übersprungen: A (Grund), B (Grund) und 3 weitere." - höchstens fünf
     * Namen, damit die Meldung bei einer großen Auswahl lesbar bleibt.
     *
     * @param list<string> $skipped
     */
    private function skippedSummary(array $skipped): string
    {
        if ($skipped === []) {
            return '';
        }

        $shown = array_slice($skipped, 0, 5);
        $rest = count($skipped) - count($shown);

        return ' Übersprungen: ' . implode(', ', $shown) . ($rest > 0 ? ' und ' . $rest . ' weitere' : '') . '.';
    }

    public function restore(Request $request, Response $response, array $args): Response
    {
        $userId = (int) $args['id'];
        $targetUser = $this->userQuery->findIncludingArchived($userId);

        if (!$targetUser || (bool) $targetUser->is_active) {
            $_SESSION['error'] = 'Mitglied nicht gefunden oder bereits aktiv.';
            return $response->withHeader('Location', '/users?archived=1')->withStatus(302);
        }

        // Dieselbe Befugnis wie beim Archivieren: wer stilllegen darf, muss das
        // auch zurücknehmen können.
        if (!$this->canArchiveTargetUser($targetUser)) {
            $this->logAccessDenied(['reason' => 'user.restore.forbidden', 'user_id' => $userId]);
            $_SESSION['error'] = 'Du hast keine Berechtigung, dieses Mitglied wiederherzustellen.';
            return $response->withHeader('Location', '/users?archived=1')->withStatus(302);
        }

        $targetUser->is_active = 1;
        $this->userPersistence->save($targetUser);

        $this->logger->info('User activated.', [
            'event' => 'user.activated',
            'user_id' => (int) $targetUser->id,
        ]);

        $_SESSION['success'] = 'Mitglied wurde erfolgreich wiederhergestellt.';
        return $response->withHeader('Location', '/users?archived=1')->withStatus(302);
    }

    /**
     * Die Stimmgruppen-Zuordnung für `syncVoiceGroups()`: je Stimmgruppe die
     * gewählte Untergruppe, oder null.
     *
     * Eine Untergruppe, die nicht zu ihrer Stimmgruppe gehört, wird still
     * verworfen - dieselbe Wahl wie bei den Rollen und Stimmgruppen darüber: Ein
     * Wert, der so nicht aus der Oberfläche kommt, soll die erlaubten Änderungen
     * derselben Maske nicht blockieren.
     *
     * Vorher wurde die Untergruppe übernommen, wie sie hereinkam. Über das
     * Formular fällt das nicht auf - es bietet je Stimmgruppe nur deren eigene
     * Untergruppen an -, über einen zusammengebauten Beitrag schon: Danach trug
     * ein Bass die Untergruppe "Sopran 1", und Anwesenheitsliste und
     * Auswertungen zeigten sie so an. Der Fremdschlüssel hält das nicht auf,
     * `user_voice_groups.sub_voice_id` zeigt auf `sub_voices` und nicht auf das
     * Paar aus Gruppe und Untergruppe.
     *
     * Eine Abfrage für alle Paare, nicht eine je Stimmgruppe. Stand zuvor
     * zweimal wortgleich in create() und update().
     *
     * @param array<array-key, mixed> $voiceGroupIds
     * @param array<array-key, mixed> $subVoices Untergruppe je Stimmgruppen-Kennung
     * @return array<int, array{sub_voice_id: int|null}>
     */
    private static function buildVoiceGroupPivot(array $voiceGroupIds, array $subVoices): array
    {
        $groupIds = [];
        $requested = [];

        foreach ($voiceGroupIds as $rawGroupId) {
            $groupId = (int) $rawGroupId;
            if ($groupId <= 0) {
                continue;
            }

            $groupIds[] = $groupId;

            // Der Zugriff mit dem rohen Schlüssel genügt: PHP führt den
            // Array-Schlüssel "3" und 3 auf dasselbe Fach.
            $subVoiceId = empty($subVoices[$rawGroupId]) ? 0 : (int) $subVoices[$rawGroupId];
            if ($subVoiceId > 0) {
                $requested[$groupId] = $subVoiceId;
            }
        }

        $groupOfSubVoice = [];
        if ($requested !== []) {
            $groupOfSubVoice = SubVoice::query()
                ->whereIn('id', array_values($requested))
                ->whereIn('voice_group_id', array_keys($requested))
                ->pluck('voice_group_id', 'id')
                ->map(static fn ($groupId): int => (int) $groupId)
                ->all();
        }

        $pivot = [];
        foreach ($groupIds as $groupId) {
            $subVoiceId = $requested[$groupId] ?? null;
            $belongsToGroup = $subVoiceId !== null && ($groupOfSubVoice[$subVoiceId] ?? null) === $groupId;

            $pivot[$groupId] = ['sub_voice_id' => $belongsToGroup ? $subVoiceId : null];
        }

        return $pivot;
    }

    /**
     * True when the target user holds a role that outranks the acting user's own level.
     *
     * Die Regel steht in der Policy und wird hier nur durchgereicht. Vorher stand
     * sie zweimal im Projekt - einmal dort, einmal hier samt eigener Ermittlung
     * des höchsten Rollen-Levels. Zwei Quellen für dieselbe Sicherheitsregel
     * laufen beim nächsten Eingriff auseinander.
     */
    private function outranksActor(User $targetUser): bool
    {
        return $this->userEditPolicy->targetOutranksActor($targetUser);
    }

    /**
     * Restrict the given role ids to those at or below the acting user's hierarchy level,
     * preventing privilege escalation by assigning roles that outrank the actor.
     *
     * @param array<int|string> $roleIds
     * @return array<int>
     */
    private function capRoleIdsToActorLevel(array $roleIds): array
    {
        // Stufe und Rechte zugleich, siehe RoleAssignmentPolicy: Die Stufe allein
        // ließ eine gleichrangige Rolle mit fremden Rechten durch.
        $allowedIds = $this->assignableRoleIds(Role::all());

        return array_values(array_intersect(
            array_map('intval', $roleIds),
            $allowedIds
        ));
    }

    /**
     * @param iterable<Role> $roles
     * @return list<int>
     */
    private function assignableRoleIds(iterable $roles): array
    {
        return (new RoleAssignmentPolicy($_SESSION))->assignableIds($roles);
    }

    /**
     * Die Rollen des Mitglieds, die die Sitzung nicht vergeben darf - und deshalb
     * auch nicht wegnehmen.
     *
     * @return list<int>
     */
    private function lockedRoleIds(User $targetUser): array
    {
        $policy = new RoleAssignmentPolicy($_SESSION);
        $locked = [];
        foreach ($targetUser->roles as $role) {
            if (!$policy->canAssign($role)) {
                $locked[] = (int) $role->id;
            }
        }

        return $locked;
    }

    /**
     * Darf dieses Mitglied archiviert werden? Befugnis, letzter Verwalter und
     * die Rollenregel in einem - für die Sammelaktion, die pro Eintrag keinen
     * eigenen Grund meldet, sondern nur zählt. deactivate() prüft dieselben drei
     * Punkte einzeln, um jeden mit seiner eigenen Meldung zu beantworten.
     */
    private function canDeactivateTargetUser(User $targetUser): bool
    {
        if ($this->isLastUserManager($targetUser)) {
            return false;
        }

        return $this->userEditPolicy->canDeactivate($targetUser, $this->minimalRoleLevel());
    }

    /**
     * Das niedrigste vergebene Rollen-Level, einmal je Anfrage ermittelt. Die
     * Mitgliederliste fragt für jede Zeile danach; ohne diesen Merker stünde
     * dieselbe Abfrage einmal pro Mitglied in der Liste.
     */
    private function minimalRoleLevel(): int
    {
        if ($this->minimalRoleLevel === null) {
            $this->minimalRoleLevel = Role::minimalHierarchyLevel();
        }

        return $this->minimalRoleLevel;
    }

    /**
     * Archivieren und Wiederherstellen sind dieselbe Befugnis in zwei Richtungen.
     * Wäre nur das Archivieren erlaubt, könnte ein Stimmgruppen-Verwalter ein
     * Mitglied stilllegen, aber nicht mehr zurückholen.
     *
     * Die Regel selbst steht in UserEditPolicy::canArchive() - dieselben zwei
     * Rechte und dieselbe Rollenhierarchie wie beim Bearbeiten. Hier stand sie
     * zuvor ein zweites Mal ausgeschrieben.
     */
    private function canArchiveTargetUser(User $targetUser): bool
    {
        return $this->userEditPolicy->canArchive($targetUser);
    }

    /**
     * Ist dieses Mitglied das letzte aktive, das über eine Rolle die
     * Mitgliederverwaltung hält?
     */
    private function isLastUserManager(User $targetUser): bool
    {
        if (!$this->holdsUserManagement($targetUser->roles->pluck('id')->all())) {
            return false;
        }

        return !$this->otherActiveUserManagerExists((int) $targetUser->id);
    }

    /**
     * Würde dieser Rollensatz dem letzten Mitgliederverwalter sein Recht nehmen?
     *
     * @param array<int|string> $newRoleIds
     */
    private function wouldDropLastUserManager(User $targetUser, array $newRoleIds): bool
    {
        if (!$this->isLastUserManager($targetUser)) {
            return false;
        }

        return !$this->holdsUserManagement($newRoleIds);
    }

    /**
     * @param array<int|string> $roleIds
     */
    private function holdsUserManagement(array $roleIds): bool
    {
        $ids = array_values(array_filter(array_map('intval', $roleIds)));
        if ($ids === []) {
            return false;
        }

        return Role::whereIn('id', $ids)->where('can_manage_users', 1)->exists();
    }

    private function otherActiveUserManagerExists(int $exceptUserId): bool
    {
        return User::where('is_active', 1)
            ->where('id', '!=', $exceptUserId)
            ->whereHas('roles', static function ($query): void {
                $query->where('can_manage_users', 1);
            })
            ->exists();
    }

    public function invite(Request $request, Response $response, array $args): Response
    {
        $canManageUsers = SessionRights::current()->has('can_manage_users');

        $userId = (int) $args['id'];
        $targetUser = $this->userQuery->findIncludingArchived($userId);

        if (!$targetUser) {
            $response->getBody()->write((string) json_encode(['success' => false, 'message' => 'Nutzer nicht gefunden.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }

        if ($this->outranksActor($targetUser)) {
            $this->logAccessDenied(['reason' => 'user.invite.outranked', 'user_id' => $userId]);
            $response->getBody()->write((string) json_encode(['success' => false, 'message' => 'Keine Berechtigung.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }

        // Ein archiviertes Konto kann sich nicht anmelden, und der Einladungslink
        // ist für es seit dem Archiv-Riegel in PasswordResetController nicht mehr
        // einlösbar. Die Mail ginge an jemanden hinaus, der nicht mehr im Chor ist.
        if (!(bool) $targetUser->is_active) {
            $response->getBody()->write((string) json_encode([
                'success' => false,
                'message' => 'Dieses Mitglied ist archiviert. Bitte zuerst wiederherstellen, dann einladen.',
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(409);
        }

        // Die Einladung setzt das Passwort des Zielkontos neu. Zusammen mit einer
        // änderbaren Adresse wäre das ein Übernahmepfad; deshalb bleibt sie der
        // Mitgliederverwaltung vorbehalten, so wie die Adresse selbst an
        // can_edit_users hängt (siehe UserEditPolicy::canEditEmail()).
        if (!$canManageUsers) {
            $this->logAccessDenied([
                'reason' => 'user.invite.forbidden',
                'permission' => 'can_manage_users',
                'user_id' => $userId,
            ]);
            $response->getBody()->write((string) json_encode(['success' => false, 'message' => 'Keine Berechtigung.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }

        $inviteResult = $this->sendInvitationEmail($targetUser, $request);
        if (!$inviteResult['success']) {
            $response->getBody()->write((string) json_encode([
                'success' => false,
                'message' => $inviteResult['message'] ?? 'Fehler beim Senden der E-Mail.',
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }

        $response->getBody()->write((string) json_encode([
            'success' => true,
            'message' => 'Einladungs-E-Mail wurde gesendet.',
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(200);
    }

    private function sendInvitationEmail(User $targetUser, Request $request): array
    {
        try {
            $token = bin2hex(random_bytes(32));

            InvitationToken::where('user_id', $targetUser->id)->delete();

            InvitationToken::create([
                'user_id'    => $targetUser->id,
                'selector'   => bin2hex(random_bytes(9)),
                'token_hash' => PasswordHasher::hash($token),
                'expires_at' => date('Y-m-d H:i:s', strtotime('+7 days')),
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            $appUrl = AppUrlResolver::resolveBaseUrl($request);
            $inviteLink = $appUrl . '/reset-password?token=' . $token . '&email=' . urlencode($targetUser->email);
            $branding = $this->resolveInvitationBranding();
            $handoff = InvitationHandoffLink::resolve();

            if ($handoff === null && InvitationHandoffLink::isMisconfigured()) {
                $this->logger->warning('Invitation handoff link ignored: URL is not an absolute http(s) URL.', [
                    'event' => 'invitation.handoff_link.invalid',
                    'env_key' => InvitationHandoffLink::ENV_URL,
                ]);
            }

            // Die Markendaten als Ganzes übergeben wie in den anderen Mails: Einzeln
            // aufgezählt fehlten hier die Logo-Maße, und der Kopf quetschte das Logo ins Quadrat.
            $htmlBody = $this->view->fetch('emails/invitation.twig', array_merge($branding, [
                'user'        => $targetUser,
                'invite_link' => $inviteLink,
                'handoff_url' => $handoff['url'] ?? '',
                'handoff_label' => $handoff['label'] ?? '',
            ]));

            $this->mailQueueService->enqueueInvitationMail(
                recipientEmail: $targetUser->email,
                subject: 'Einladung zu ' . $branding['app_name'],
                bodyHtml: $htmlBody,
                userId: (int) $targetUser->id
            );

            $this->logger->info('Invitation created.', [
                'event' => 'invitation.created',
                'user_id' => (int) $targetUser->id,
            ]);

            return [
                'success' => true,
                'message' => 'Einladungs-E-Mail wurde zur Queue hinzugefügt.',
            ];
        } catch (\Throwable $e) {
            $this->logger->error(
                'Invitation email enqueue failed.',
                [
                    'event' => 'user.invitation.failed',
                    'user_id' => (int) $targetUser->id,
                    'recipient_email' => (string) $targetUser->email,
                    'exception' => $e,
                ]
            );
            return [
                'success' => false,
                'message' => 'Fehler beim Senden der E-Mail.',
            ];
        }
    }

    /**
     * Die Auflösung liegt in MailBranding, damit alle Systemmails dieselbe Quelle nutzen.
     *
     * @return array{
     *     app_name: string,
     *     primary_color: string,
     *     primary_strong: string,
     *     primary_tint: string,
     *     primary_edge: string,
     *     logo_src: string,
     *     logo_width: int,
     *     logo_height: int
     * }
     */
    private function resolveInvitationBranding(): array
    {
        return MailBranding::resolve();
    }
}
