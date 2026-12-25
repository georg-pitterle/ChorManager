<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Util\OfflinePurgeSignal;
use App\Util\PasswordHasher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use App\Queries\UserQuery;
use App\Models\User;
use App\Models\Role;
use App\Services\RememberLoginRestoreService;
use App\Services\RememberLoginService;
use App\Services\SessionAuthService;
use App\Services\RateLimiterService;
use App\Services\PasswordPolicyService;
use App\Services\PushSubscriptionService;
use App\Util\ClientIpResolver;
use App\Util\Csrf;
use App\Util\InputValidator;
use App\Util\SafeRedirect;
use Psr\Log\LoggerInterface;

class AuthController
{
    private const ATTENDANCE_SELECTED_EVENT_SESSION_KEY = 'attendance_selected_event_id';

    /**
     * Zwei Stufen. Je Quell-IP gilt eine strenge Grenze: Sie bremst den
     * gewöhnlichen Rateversuch. Je Zielkonto, gezählt über alle IPs, gilt eine
     * lockere: Sie fängt den verteilten Versuch, der die IP bei jedem Anlauf
     * wechselt.
     *
     * Die Kontogrenze lag früher bei denselben zehn Versuchen. Dann konnte jeder,
     * der eine Adresse kannte, das Konto von einem einzigen Rechner aus dauerhaft
     * aussperren. Bei hundert braucht ein Angreifer dafür viele Adressen - und
     * zehn Versuche je Adresse sind für das Raten eines Passworts wertlos.
     */
    public const LOGIN_ATTEMPTS_PER_IP = 10;
    public const LOGIN_ATTEMPTS_PER_ACCOUNT = 100;
    private const LOGIN_WINDOW_SECONDS = 900;

    private Twig $view;
    private UserQuery $userQuery;
    private RememberLoginService $rememberLoginService;
    private SessionAuthService $sessionAuthService;
    private RememberLoginRestoreService $rememberLoginRestoreService;
    private RateLimiterService $rateLimiterService;
    private PasswordPolicyService $passwordPolicyService;
    private LoggerInterface $logger;
    private PushSubscriptionService $pushSubscriptions;

    public function __construct(
        Twig $view,
        UserQuery $userQuery,
        RememberLoginService $rememberLoginService,
        SessionAuthService $sessionAuthService,
        RateLimiterService $rateLimiterService,
        PasswordPolicyService $passwordPolicyService,
        LoggerInterface $logger,
        ?PushSubscriptionService $pushSubscriptions = null
    ) {
        $this->view = $view;
        $this->userQuery = $userQuery;
        $this->rememberLoginService = $rememberLoginService;
        $this->sessionAuthService = $sessionAuthService;
        // Gebaut statt übergeben, aus demselben Grund wie in der AuthMiddleware:
        // Der Dienst braucht genau die drei Mitarbeiter, die hier ohnehin
        // ankommen.
        $this->rememberLoginRestoreService = new RememberLoginRestoreService(
            $rememberLoginService,
            $userQuery,
            $sessionAuthService
        );
        $this->rateLimiterService = $rateLimiterService;
        $this->passwordPolicyService = $passwordPolicyService;
        $this->logger = $logger;
        $this->pushSubscriptions = $pushSubscriptions ?? new PushSubscriptionService();
    }

    public function showLogin(Request $request, Response $response): Response
    {
        // Redirect to setup if no users exist
        if (User::count() === 0) {
            return $response->withHeader('Location', '/setup')->withStatus(302);
        }

        if (isset($_SESSION['user_id'])) {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        if ($this->tryAutoLoginFromRememberCookie($request)) {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        $error = $_SESSION['error'] ?? null;
        unset($_SESSION['error']);

        $redirect = SafeRedirect::sanitize(InputValidator::asString($request->getQueryParams()['redirect'] ?? null));

        return $this->view->render($response, 'auth/login.twig', [
            'error' => $error,
            'redirect' => $redirect
        ]);
    }

    public function processLogin(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $email = InputValidator::validateEmail($data['email'] ?? null);
        $password = InputValidator::asString($data['password'] ?? null);
        $remember = isset($data['remember']) && $data['remember'] === '1';

        $failureLocation = '/login';
        $redirect = SafeRedirect::sanitize(InputValidator::asString($data['redirect'] ?? null));
        if ($redirect !== null) {
            $failureLocation = '/login?redirect=' . rawurlencode($redirect);
        }

        // If email is invalid, return generic error (don't reveal if email exists)
        if ($email === null) {
            $_SESSION['error'] = 'Ungültige E-Mail-Adresse oder Passwort.';
            return $response->withHeader('Location', $failureLocation)->withStatus(302);
        }

        $clientIp = $this->resolveClientIp($request);
        $ipLimit = $this->rateLimiterService->hit(
            'auth:login:' . $clientIp,
            self::LOGIN_ATTEMPTS_PER_IP,
            self::LOGIN_WINDOW_SECONDS
        );
        // Zusätzlich pro Zielkonto begrenzen: ein verteilter Brute-Force-Versuch wechselt die
        // Quell-IP pro Versuch und liefe sonst am reinen IP-Limit vorbei.
        $emailLimit = $this->rateLimiterService->hit(
            'auth:login:email:' . $email,
            self::LOGIN_ATTEMPTS_PER_ACCOUNT,
            self::LOGIN_WINDOW_SECONDS
        );
        if (!$ipLimit['allowed'] || !$emailLimit['allowed']) {
            // WARNING statt INFO (Owner-Entscheidung): ein überschrittenes Rate-Limit ist ein
            // Brute-Force-Signal und muss auch dann sichtbar bleiben, wenn der Level auf WARNING
            // gesetzt wird, um Rauschen zu reduzieren - konsistent mit security.csrf.rejected und
            // security.upload.rejected.
            $this->logger->warning('Sign-in blocked by rate limit.', [
                'event' => 'auth.login.rate_limited',
            ]);

            $_SESSION['error'] = 'Zu viele Anmeldeversuche. Bitte versuche es in wenigen Minuten erneut.';
            return $response->withHeader('Location', $failureLocation)->withStatus(302);
        }

        $user = $this->userQuery->findByEmail($email);

        // Auch ohne Konto wird geprüft. Sonst kostet der unbekannte Weg nur die
        // Abfrage, der bekannte zusätzlich einen bcrypt-Durchlauf - und die
        // Antwortdauer verrät, welche Adressen es gibt. Siehe
        // PasswordHasher::dummyHash().
        $passwordMatches = password_verify($password, $user?->password ?? PasswordHasher::dummyHash());

        if ($user && $passwordMatches) {
            session_regenerate_id(true);
            Csrf::rotate();
            $this->sessionAuthService->setAuthenticatedUser($user);
            User::recordLogin((int) $user->id);
            unset($_SESSION[self::ATTENDANCE_SELECTED_EVENT_SESSION_KEY]);

            if ($remember) {
                $tokenValue = $this->rememberLoginService->issueForUser((int) $user->id, $request);
                $this->rememberLoginService->setRememberCookie($tokenValue);
            } else {
                $existingRememberCookie = $_COOKIE[RememberLoginService::COOKIE_NAME] ?? '';
                if (is_string($existingRememberCookie) && $existingRememberCookie !== '') {
                    $this->rememberLoginService->invalidateByCookieValue($existingRememberCookie);
                }
                $this->rememberLoginService->clearRememberCookie();
            }

            $this->rateLimiterService->reset('auth:login:' . $clientIp);
            $this->rateLimiterService->reset('auth:login:email:' . $email);

            $this->logger->info('User signed in.', [
                'event' => 'auth.login.succeeded',
                'user_id' => (int) $user->id,
                'remember_me' => $remember,
            ]);

            return $response->withHeader('Location', $redirect ?? '/dashboard')->withStatus(302);
        }

        $this->logger->info('Sign-in attempt rejected.', [
            'event' => 'auth.login.failed',
            'reason' => $this->loginFailureReason($user, $email),
            'email' => $email,
        ]);

        $_SESSION['error'] = 'Ungültige E-Mail-Adresse oder Passwort.';
        return $response->withHeader('Location', $failureLocation)->withStatus(302);
    }

    public function showSetup(Request $request, Response $response): Response
    {
        // Only allow setup if no users exist
        if (User::count() > 0) {
            return $response->withHeader('Location', '/login')->withStatus(302);
        }

        $error = $_SESSION['error'] ?? null;
        unset($_SESSION['error']);

        return $this->view->render($response, 'auth/setup.twig', [
            'error' => $error
        ]);
    }

    public function processSetup(Request $request, Response $response): Response
    {
        // Protect against running setup if users already exist
        if (User::count() > 0) {
            return $response->withHeader('Location', '/login')->withStatus(302);
        }

        $data = (array) $request->getParsedBody();
        $firstName = InputValidator::validateRequired($data['first_name'] ?? null, 255);
        $lastName = InputValidator::validateRequired($data['last_name'] ?? null, 255);
        $email = InputValidator::validateEmail($data['email'] ?? null);
        $password = InputValidator::asString($data['password'] ?? null);

        if ($firstName === null || $lastName === null || $email === null || $password === '') {
            $_SESSION['error'] = 'Alle Felder sind Pflichtfelder.';
            return $response->withHeader('Location', '/setup')->withStatus(302);
        }

        $passwordError = $this->passwordPolicyService->validate($password);
        if ($passwordError !== null) {
            $_SESSION['error'] = $passwordError;
            return $response->withHeader('Location', '/setup')->withStatus(302);
        }

        try {
            // First create the Admin Role
            // Die Erstinstallation braucht eine Rolle mit allen Rechten: seit dem Wegfall der
            // impliziten Level- und Admin-Fallbacks schaltet kein Recht mehr ein anderes frei.
            $adminRole = Role::firstOrCreate(['name' => 'Admin'], [
                'hierarchy_level' => 100,
                'can_manage_users' => 1,
                'can_manage_roles' => 1,
                'can_edit_users' => 1,
                'can_manage_attendance_all' => 1,
                'can_manage_events' => 1,
                'can_manage_project_members' => 1,
                'can_read_finances' => 1,
                'can_manage_finances' => 1,
                'can_manage_master_data' => 1,
                'can_manage_sponsoring' => 1,
                'can_create_own_sponsorships' => 1,
                'can_manage_song_library' => 1,
                'can_manage_newsletters' => 1,
                'can_manage_mail_queue' => 1,
                'can_manage_sheet_archive' => 1,
                'can_manage_budget' => 1,
                'can_manage_tasks' => 1,
                'can_manage_backups' => 1,
                'can_manage_files' => 1,
                'can_manage_storage' => 1,
                'can_manage_own_voice_group' => 1,
                'can_manage_polls' => 1,
                'can_manage_programs' => 1,
                'can_manage_grants' => 1
            ]);

            // Create the first user
            $user = User::create([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'password' => PasswordHasher::hash($password),
                'is_active' => 1
            ]);

            // Assign Admin role
            $user->roles()->attach($adminRole->id);

            // Log them in immediately
            session_regenerate_id(true);
            Csrf::rotate();
            $this->sessionAuthService->setAuthenticatedUser($user->load(['roles', 'voiceGroups']));
            User::recordLogin((int) $user->id);

            $_SESSION['success'] = 'Administratorkonto erfolgreich erstellt!';
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        } catch (\Exception $e) {
            $this->logger->error(
                'Initial setup failed while creating first admin account.',
                [
                    'event' => 'auth.setup.failed',
                    'email' => $email,
                    'exception' => $e,
                ]
            );
            $_SESSION['error'] = 'Fehler beim Erstellen des Kontos.';
            return $response->withHeader('Location', '/setup')->withStatus(302);
        }
    }

    public function logout(Request $request, Response $response): Response
    {
        // Das Push-Abo dieses Geräts gehört ab jetzt niemandem mehr. Gelöscht
        // wird hier, solange die Sitzung noch weiß, wer abmeldet - ein eigener
        // Aufruf aus dem Browser käme womöglich erst danach an. Das Browser-Abo
        // bleibt; nach dem nächsten Login meldet push-subscription.js es neu an.
        $pushEndpoint = ((array) $request->getParsedBody())['push_endpoint'] ?? '';
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        if (is_string($pushEndpoint) && $pushEndpoint !== '' && $userId > 0) {
            $this->pushSubscriptions->remove($userId, $pushEndpoint);
        }

        $rememberCookie = $_COOKIE[RememberLoginService::COOKIE_NAME] ?? '';
        if (is_string($rememberCookie) && $rememberCookie !== '') {
            $this->rememberLoginService->invalidateByCookieValue($rememberCookie);
        }

        $this->rememberLoginService->clearRememberCookie();
        $this->sessionAuthService->clearSession();

        $this->logger->info('User signed out.', [
            'event' => 'auth.logout',
        ]);

        if ($userId > 0) {
            $response = OfflinePurgeSignal::attach($request, $response);
        }

        return $response->withHeader('Location', '/login')->withStatus(302);
    }

    private function tryAutoLoginFromRememberCookie(Request $request): bool
    {
        if (!$this->rememberLoginRestoreService->restoreFromCookie($request)) {
            return false;
        }

        // Die gewählte Anwesenheitsliste gehört zur vorigen Sitzung und nicht zur
        // neuen. Sie bleibt hier und wandert nicht in den gemeinsamen Dienst: Der
        // Schlüssel ist eine Eigenheit der Anwesenheitsverwaltung, nicht des
        // Anmeldewegs.
        unset($_SESSION[self::ATTENDANCE_SELECTED_EVENT_SESSION_KEY]);

        return true;
    }

    private function resolveClientIp(Request $request): string
    {
        return ClientIpResolver::resolve($request);
    }

    /**
     * Distinguishes the three auth.login.failed reasons for the audit log only.
     * The response to the client never depends on this - it stays the same
     * generic error message either way, so nothing leaks about whether an
     * account exists or is deactivated.
     */
    private function loginFailureReason(?User $user, string $email): string
    {
        if ($user !== null) {
            return 'bad_credentials';
        }

        return $this->userQuery->existsInactiveByEmail($email) ? 'inactive' : 'unknown_user';
    }
}
