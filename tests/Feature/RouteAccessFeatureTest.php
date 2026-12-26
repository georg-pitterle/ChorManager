<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\AuthMiddleware;
use App\Middleware\RoleMiddleware;
use App\Models\Role;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Interfaces\RouteInterface;
use Slim\Routing\RoutingResults;
use Tests\Support\TestContainer;

/**
 * Jede Route verlangt genau die vorgesehenen Rechte.
 *
 * Vorher suchten rund vierzig Tests in `Routes.php` nach Pfaden und Rechte-Namen als Text.
 * Sie blieben grün, wenn das Recht an der falschen Gruppe hing. Hier läuft jede Route durch
 * ihre echte Middleware, nur die Controller-Aktion am Ende ist ersetzt.
 *
 * Eine neue Route ohne Eintrag in RULES macht den Test rot: Wer sie anlegt, entscheidet
 * bewusst, wem sie offensteht.
 */
final class RouteAccessFeatureTest extends TestCase
{
    use TestHttpHelpers;

    /** Ohne eigenes Recht erreichbar; wo nötig, entscheidet eine Policy im Controller. */
    private const OPEN = [];
    private const EVENTS = ['can_manage_events'];
    private const FILES = ['can_manage_files'];
    private const MASTER_DATA = ['can_manage_master_data'];
    private const FINANCE_READ = ['can_read_finances', 'can_manage_finances'];
    private const FINANCE_WRITE = ['can_manage_finances'];
    private const SPONSORING = ['can_manage_sponsoring', 'can_create_own_sponsorships'];

    /**
     * "Methode Pfad" ohne Anmeldung erreichbar. Alles andere muss die Anmeldung verlangen.
     *
     * @var list<string>
     */
    private const PUBLIC_ROUTES = [
        '(GET|POST) /(login|setup|forgot-password|reset-password)',
        'POST /logout',
        'GET /(|logo|theme\.css|health|offline)',
        'GET /(events|tasks)/export/\{token\}\.ics',
        // WebDAV meldet sich selbst an, mit eigenem Zugangsschlüssel.
        '[A-Z]+ /webdav.*',
        '(GET|POST) /s/\{token\}(/(download|view))?',
        '(GET|POST) /wopi/files/\{id\}(/contents)?',
        'POST /mail/delivery/(webhook|dsn|scaleway)',
        'GET /\.well-known/openid-configuration',
        '(GET|POST) /oidc/(jwks\.json|token|userinfo|logout)',
    ];

    /**
     * "Methode Pfad" => Rechte, von denen eines genügt. Der erste Treffer zählt.
     *
     * @var array<string, list<string>>
     */
    private const RULES = [
        // Für alle Mitglieder
        'GET /(dashboard|oidc/authorize)' => self::OPEN,
        '(GET|POST) /(profile|notifications|help|registrations|attachments|downloads|evaluations)(/.*)?' => self::OPEN,
        'POST /audience-preview' => self::OPEN,
        'GET /newsletters/(archive|\{id\}/(preview|read|preview-frame))' => self::OPEN,
        // Termine
        '(GET|POST) /event-types.*' => self::EVENTS,
        'GET /events/\{id\}/edit' => self::EVENTS,
        'POST /events(/\{id\}/(update|delete|delete-series))?' => self::EVENTS,
        'GET /events(/\{id\})?' => self::OPEN,
        'POST /events/(calendar-subscription|\{id\}/notes.*)' => self::OPEN,
        '(GET|POST) /attendance.*' => ['can_manage_attendance_all', 'can_manage_own_voice_group'],
        // Dateien
        'POST /files/(roots|folders/\{id\}/quota)' => self::FILES,
        '(GET|POST) /files.*' => self::OPEN,
        // Mitglieder, Rollen, Stammdaten
        '(GET|POST) /users.*' => ['can_manage_users', 'can_manage_own_voice_group'],
        '(GET|POST) /voice-group-lists.*' => ['can_keep_voice_group_lists'],
        '(GET|POST) /roles.*' => ['can_manage_roles'],
        '(GET|POST) /(voice-groups|settings)(/.*)?' => self::MASTER_DATA,
        '(GET|POST) /projects(/\{id\})?/members.*' => [
            'can_manage_project_members', 'can_assign_own_voice_group_to_project',
        ],
        '(GET|POST) /projects/\{project_id\}/tasks' => ['can_manage_tasks'],
        '(GET|POST) /projects.*' => self::MASTER_DATA,
        // Aufgaben: ansehen und Status setzen dürfen auch die Zuständigen (TaskPolicy).
        '(GET /tasks/\{id\}|POST /tasks/\{id\}/status)' => self::OPEN,
        'POST /tasks/.*' => ['can_manage_tasks'],
        // Umfragen: lesen und abstimmen darf die Zielgruppe (PollPolicy).
        '(GET /polls(/\{id\})?|POST /polls/\{id\}/vote)' => self::OPEN,
        '(GET|POST) /polls.*' => ['can_manage_polls'],
        // Finanzen
        'GET /finances.*' => self::FINANCE_READ,
        'POST /finances.*' => self::FINANCE_WRITE,
        'GET /budget' => ['can_read_finances', 'can_manage_finances', 'can_manage_budget'],
        'POST /budget/.*' => ['can_manage_budget'],
        '(GET|POST) /grants.*' => ['can_manage_grants'],
        // Sponsoring
        '(GET /sponsoring/payments|POST /sponsoring/sponsorships/\{id\}/paid)' => [
            'can_manage_finances', 'can_manage_sponsoring', 'can_create_own_sponsorships',
        ],
        'POST /sponsoring/(packages.*|sponsors/\{id\}/delete|projects/.*|sponsorship-benefits/.*)'
            => ['can_manage_sponsoring'],
        'POST /sponsoring/sponsorships/\{id\}/assignee' => ['can_manage_sponsoring'],
        '(GET|POST) /sponsoring.*' => self::SPONSORING,
        // Repertoire, Programme, Newsletter
        '(GET|POST) /song-library.*' => ['can_manage_song_library'],
        '(GET|POST) /programs.*' => ['can_manage_programs'],
        '(GET|POST) /newsletters.*' => ['can_manage_newsletters'],
        // Betrieb
        '(GET|POST) (/admin)?/mail-queue.*' => ['can_manage_mail_queue'],
        '(GET|POST) /backups.*' => ['can_manage_backups'],
        'GET /storage' => ['can_manage_storage'],
        'POST /dev/seed' => ['can_manage_users'],
    ];

    /** Das Notenarchiv liegt im Repertoire und verlangt beide Rechte zugleich. */
    private const NEEDS_BOTH = [
        'POST /song-library/songs/{songId}/archive/save',
        'GET /song-library/archive/voice-categories',
    ];

    private static ?App $app = null;

    /** @var array<string, array{route: RouteInterface, handler: mixed}> */
    private static array $routes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        if (self::$app === null) {
            $this->loadRoutes();
        }
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        self::$app = null;
        self::$routes = [];
        // Routes.php setzt den Logger für den ganzen Prozess.
        RoleMiddleware::setDefaultLogger(null);
    }

    private function loadRoutes(): void
    {
        $app = AppFactory::create(container: $this->containerWithAllModules());
        (require dirname(__DIR__, 2) . '/src/Routes.php')($app);

        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            $handler = $route->getCallable();
            // Nicht `static`: Slim bindet die Funktion an den Container.
            $route->setCallable(
                fn (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
                    => $response->withStatus(204)
            );
            $path = (string) preg_replace('/\{(\w+):(?:[^{}]|\{[^{}]*\})*\}/', '{$1}', $route->getPattern());
            foreach ($route->getMethods() as $method) {
                self::$routes[$method . ' ' . $path] = ['route' => $route, 'handler' => $handler];
            }
        }
        self::$app = $app;
    }

    private function containerWithAllModules(): ContainerInterface
    {
        $container = TestContainer::build();
        $settings = $container->get('settings');
        $settings['modules'] = array_fill_keys(array_keys($settings['modules']), true);
        $container->set('settings', $settings);
        $container->set(LoggerInterface::class, new NullLogger());
        // Die Anmeldung selbst prüfen die Tests der AuthMiddleware; hier zählt, wo sie hängt.
        $container->set(AuthMiddleware::class, new class implements MiddlewareInterface {
            public function process(
                ServerRequestInterface $request,
                RequestHandlerInterface $handler
            ): ResponseInterface {
                return isset($_SESSION['user_id'])
                    ? $handler->handle($request)
                    : (new \Slim\Psr7\Response())->withStatus(401);
            }
        });

        return $container;
    }

    /** @param array<string, mixed> $session */
    private function statusFor(string $name, array $session): int
    {
        $_SESSION = $session;
        [$method] = explode(' ', $name);

        return self::$routes[$name]['route']->run($this->makeRequest($method, '/'))->getStatusCode();
    }

    /** @param list<string> $permissions */
    private function isOpenWith(string $name, array $permissions): bool
    {
        return $this->statusFor($name, ['user_id' => 1] + array_fill_keys($permissions, true)) === 204;
    }

    /** Auch von ForeignRecordAccessFeatureTest gefragt. */
    public static function isPublic(string $name): bool
    {
        return preg_match('#^(?:' . implode('|', self::PUBLIC_ROUTES) . ')$#', $name) === 1;
    }

    public function testOnlyTheListedRoutesWorkWithoutLogin(): void
    {
        $wrong = [];
        foreach (array_keys(self::$routes) as $name) {
            if (($this->statusFor($name, []) === 204) !== self::isPublic($name)) {
                $wrong[] = $name;
            }
        }

        $this->assertSame([], $wrong);
    }

    public function testEveryRouteOpensWithExactlyTheIntendedRights(): void
    {
        $wrong = [];
        foreach (array_keys(self::$routes) as $name) {
            if (self::isPublic($name) || in_array($name, self::NEEDS_BOTH, true)) {
                continue;
            }

            $expected = null;
            foreach (self::RULES as $pattern => $permissions) {
                if (preg_match('#^(?:' . $pattern . ')$#', $name) === 1) {
                    $expected = $permissions;
                    break;
                }
            }

            $actual = $this->isOpenWith($name, []) ? self::OPEN : array_values(array_filter(
                Role::PERMISSIONS,
                fn (string $permission): bool => $this->isOpenWith($name, [$permission])
            ));
            // Ohne jedes passende Recht gesperrt ist nicht dasselbe wie offen.
            $locked = $actual === [] && !$this->isOpenWith($name, []);
            $differs = $expected === null
                || array_diff($expected, $actual) !== []
                || array_diff($actual, $expected) !== [];
            if ($locked || $differs) {
                $wrong[$name] = ['vorgesehen' => $expected, 'tatsächlich' => $locked ? 'gesperrt' : $actual];
            }
        }

        $this->assertSame([], $wrong);
    }

    public function testTheSheetArchiveNeedsBothRights(): void
    {
        foreach (self::NEEDS_BOTH as $name) {
            $this->assertFalse($this->isOpenWith($name, ['can_manage_song_library']), $name);
            $this->assertFalse($this->isOpenWith($name, ['can_manage_sheet_archive']), $name);
            $this->assertTrue($this->isOpenWith($name, ['can_manage_song_library', 'can_manage_sheet_archive']), $name);
        }
    }

    /** Ein Tippfehler im Aktionsnamen fiele sonst erst beim ersten Klick auf. */
    public function testEveryRoutePointsAtAnActionThatExists(): void
    {
        $missing = [];
        foreach (self::$routes as $name => ['handler' => $handler]) {
            if (is_array($handler) && !(new \ReflectionClass($handler[0]))->hasMethod($handler[1])) {
                $missing[] = $name;
            }
        }

        $this->assertSame([], $missing);
    }

    /** Ein Bild auf einer fremden Seite darf niemanden abmelden. */
    public function testLogoutOnlyWorksByPost(): void
    {
        $this->assertArrayHasKey('POST /logout', self::$routes);
        $this->assertArrayNotHasKey('GET /logout', self::$routes);
    }

    /** SVG kann Skripte tragen; die Hilfe liefert deshalb nur Rasterbilder aus. */
    public function testHelpImagesNeverServeSvg(): void
    {
        $status = static fn (string $path): int => self::$app->getRouteResolver()
            ->computeRoutingResults($path, 'GET')->getRouteStatus();

        $this->assertSame(RoutingResults::FOUND, $status('/help/images/roles/overview.png'));
        $this->assertSame(RoutingResults::NOT_FOUND, $status('/help/images/roles/overview.svg'));
    }
}
