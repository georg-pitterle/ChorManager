<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\MailBadgeRefreshMiddleware;
use App\Models\User;
use App\Models\UserMailAccount;
use App\Services\MailBadgeService;
use App\Services\MailBadgeViewService;
use App\Services\MailCredentialCryptoService;
use App\Services\UserMailAccountProvider;
use App\Util\AfterResponse;
use App\Util\MailBadgeRefresh;
use App\Util\PasswordHasher;
use Carbon\Carbon;
use DI\ContainerBuilder;
use Dotenv\Dotenv;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Response;
use Tests\Unit\Bootstrap;

/**
 * Die Postfach-Zeile einer Anfrage wird einmal gelesen.
 *
 * Zwei Stellen brauchen sie bei jedem angemeldeten Seitenaufruf und lasen sie
 * getrennt: Die MailBadgeRefreshMiddleware, um zu entscheiden, ob abgeglichen
 * wird, und der MailBadgeViewService, um die Zahl anzuzeigen. Gemessen waren das
 * zwei identische `select * from user_mail_accounts where user_id = ? limit 1`
 * je Seite - dieselbe Zeile, derselbe Schlüssel, zweimal.
 *
 * Geteilt wird der Anbieter, nicht die Entscheidung: Ob abgeglichen wird,
 * entscheidet weiterhin allein die Middleware.
 *
 * Der Badge-Endpunkt bekommt einen eigenen Test, aber nicht den schärfsten.
 * Er gleicht bewusst **vor** dem Handler ab, damit seine Antwort schon die neue
 * Zahl trägt; dass der geteilte Anbieter das nicht kaputtmacht, hängt daran,
 * dass `MailBadgeService::refresh()` den neuen Stand auch in die Datenbank
 * schreibt - ein Leser bekommt ihn deshalb so oder so. Gegen eine eigene Kopie
 * je Leser läuft dieser Test folglich nicht rot; dafür stehen die beiden
 * Abfragezähler darüber und darunter.
 *
 * Er bleibt trotzdem, weil er einen Fehler abfängt, den es hier schon einmal
 * gab: Wird der Zählerstand wieder zu früh ermittelt - etwa beim Bau von Twig
 * statt beim Rendern -, zeigt der Endpunkt den Stand von vor dem Abgleich.
 */
final class MailAccountProviderFeatureTest extends TestCase
{
    use TestHttpHelpers;

    private const ENV_KEY = 'MAIL_CREDENTIAL_KEY';

    private ?User $user = null;
    private ?string $originalEnvValue = null;
    private bool $hadEnvValue = false;
    private AfterResponse $afterResponse;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();

        $this->hadEnvValue = array_key_exists(self::ENV_KEY, $_ENV);
        $this->originalEnvValue = $_ENV[self::ENV_KEY] ?? null;

        $generatedKey = base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $_ENV[self::ENV_KEY] = $generatedKey;
        $_SERVER[self::ENV_KEY] = $generatedKey;
        putenv(self::ENV_KEY . '=' . $generatedKey);

        $_SESSION = [];

        $this->afterResponse = new AfterResponse(static function (): void {
        }, false);
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        $connection->disableQueryLog();
        $connection->flushQueryLog();

        if ($this->user !== null) {
            UserMailAccount::query()->where('user_id', $this->user->id)->delete();
            $this->user->delete();
            $this->user = null;
        }

        if ($this->hadEnvValue) {
            $_ENV[self::ENV_KEY] = $this->originalEnvValue;
            $_SERVER[self::ENV_KEY] = $this->originalEnvValue;
            putenv(self::ENV_KEY . '=' . $this->originalEnvValue);
        } else {
            unset($_ENV[self::ENV_KEY], $_SERVER[self::ENV_KEY]);
            putenv(self::ENV_KEY);
        }

        $_SESSION = [];

        parent::tearDown();
    }

    public function testOnePageViewReadsTheMailAccountRowOnce(): void
    {
        $user = $this->createUserWithAccount(unseen: 3, checkedMinutesAgo: 2);
        $_SESSION['user_id'] = $user->id;

        $provider = new UserMailAccountProvider();
        $middleware = $this->makeMiddleware($provider, $this->neverRefreshing());
        $badgeView = new MailBadgeViewService(new NullLogger(), $provider);

        $reads = $this->countAccountReads(function () use ($middleware, $badgeView): void {
            // Genau die Reihenfolge einer echten Seite: erst die global hängende
            // Middleware, dann das Template über die Twig-Globale `mail_badge()`.
            $middleware->process($this->makeRequest('GET', '/dashboard'), $this->makeHandler());
            $badgeView->forCurrentUser();
            $badgeView->forCurrentUser();
        });

        $this->assertSame(1, $reads, 'Die Postfach-Zeile darf je Anfrage nur einmal gelesen werden.');
    }

    public function testTheBadgeEndpointStillReportsTheRefreshedCount(): void
    {
        $user = $this->createUserWithAccount(unseen: 3, checkedMinutesAgo: 10);
        $_SESSION['user_id'] = $user->id;

        $provider = new UserMailAccountProvider();
        $badgeView = new MailBadgeViewService(new NullLogger(), $provider);
        $middleware = $this->makeMiddleware($provider, $this->refreshingTo(7));

        // Der Handler steht für den MailBadgeController: Er liest den Zähler erst,
        // wenn die Middleware ihren Abgleich hinter sich hat.
        $seen = null;
        $handler = new class ($badgeView, $seen) implements RequestHandlerInterface {
            public function __construct(private MailBadgeViewService $badgeView, public ?int &$seen)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->seen = $this->badgeView->forCurrentUser()['unseen_count'];

                return (new Response())->withStatus(200);
            }
        };

        $middleware->process($this->makeRequest('GET', MailBadgeRefresh::PATH), $handler);

        $this->assertSame(7, $handler->seen, 'Der Badge-Endpunkt muss den eben abgeglichenen Stand zeigen.');
    }

    /**
     * Der Kern der Umstellung, geprüft am gebauten Container.
     *
     * Beide Leser nehmen den Anbieter als Parameter mit Ersatzwert, und dass die
     * Autowiring-Reflexion einen solchen Parameter überspringt, sieht man den
     * Klassen selbst nicht an - der MailBadgeViewService ist deshalb in
     * Dependencies.php von Hand verdrahtet. Ohne diese Zeile bekäme er seinen
     * eigenen Anbieter, läse wieder für sich, und die zweite Abfrage wäre still
     * zurück. Dieselbe Falle und dieselbe Absicherung wie beim
     * AppSettingsProvider (Antwort 3B aus Review-Lauf 96).
     */
    public function testBothReadersFromTheContainerShareOneProvider(): void
    {
        $container = $this->buildContainer();
        $user = $this->createUserWithAccount(unseen: 4, checkedMinutesAgo: 2);
        $_SESSION['user_id'] = $user->id;

        $this->assertSame(
            $container->get(UserMailAccountProvider::class),
            $container->get(UserMailAccountProvider::class),
            'Der Anbieter muss je Anfrage eine Instanz sein.'
        );

        $badgeView = $container->get(MailBadgeViewService::class);
        $this->assertInstanceOf(MailBadgeViewService::class, $badgeView);

        // Steht für die global hängende Middleware: Sie liest die Zeile als Erste.
        $container->get(UserMailAccountProvider::class)->forCurrentUser();

        $reads = $this->countAccountReads(static function () use ($badgeView): void {
            $badgeView->forCurrentUser();
        });

        $this->assertSame(
            0,
            $reads,
            'Der MailBadgeViewService aus dem Container liest die Postfach-Zeile noch einmal selbst.'
        );
        $this->assertSame(4, $badgeView->forCurrentUser()['unseen_count']);
    }

    public function testALoginArrivingLaterInTheSameRequestGetsItsOwnLookup(): void
    {
        $user = $this->createUserWithAccount(unseen: 5, checkedMinutesAgo: 2);

        $provider = new UserMailAccountProvider();

        // Vor der Anmeldung: Die global hängende Middleware läuft vor der
        // AuthMiddleware, eine per Remember-Me wiederhergestellte Anmeldung kommt
        // also erst danach. Ein Merker ohne Benutzerkennung dürfte sie nicht
        // aussperren.
        unset($_SESSION['user_id']);
        $this->assertNull($provider->forCurrentUser());

        $_SESSION['user_id'] = $user->id;
        $account = $provider->forCurrentUser();

        $this->assertNotNull($account, 'Nach der Anmeldung muss der Anbieter neu nachsehen.');
        $this->assertSame(5, (int) $account->mail_last_unseen_count);
    }

    /**
     * @param \Closure(): MailBadgeService $serviceFactory
     */
    private function makeMiddleware(UserMailAccountProvider $provider, \Closure $serviceFactory): MailBadgeRefreshMiddleware
    {
        return new MailBadgeRefreshMiddleware(
            $serviceFactory,
            new NullLogger(),
            $this->afterResponse,
            $provider
        );
    }

    /** @return \Closure(): MailBadgeService */
    private function neverRefreshing(): \Closure
    {
        return static fn (): MailBadgeService => throw new \RuntimeException(
            'In diesem Test darf kein Abgleich stattfinden.'
        );
    }

    /** @return \Closure(): MailBadgeService */
    private function refreshingTo(int $unseen): \Closure
    {
        return static fn (): MailBadgeService => new class (
            new MailCredentialCryptoService(),
            new NullLogger(),
            1,
            null,
            $unseen
        ) extends MailBadgeService {
            public function __construct(
                MailCredentialCryptoService $crypto,
                \Psr\Log\LoggerInterface $logger,
                int $connectTimeoutSeconds,
                ?\Closure $connector,
                private readonly int $unseen
            ) {
                parent::__construct($crypto, $logger, $connectTimeoutSeconds, $connector);
            }

            /** Dasselbe, was der echte Abgleich bei Erfolg tut: diese Instanz beschreiben. */
            public function refresh(UserMailAccount $account): bool
            {
                $account->mail_last_unseen_count = $this->unseen;
                $account->mail_last_checked_at = Carbon::now();
                $account->save();

                return true;
            }
        };
    }

    private function countAccountReads(callable $work): int
    {
        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $work();
            $log = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        return count(array_filter($log, static function (array $entry): bool {
            $query = strtolower((string) $entry['query']);

            return str_contains($query, 'user_mail_accounts') && str_starts_with(trim($query), 'select');
        }));
    }

    private function createUserWithAccount(int $unseen, int $checkedMinutesAgo): User
    {
        $this->user = User::create([
            'first_name' => 'Badge',
            'last_name' => 'Anbieter',
            'email' => 'badge.provider.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('test123'),
            'is_active' => 1,
        ]);

        UserMailAccount::create([
            'user_id' => $this->user->id,
            'imap_host' => 'imap.example.test',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => 'badge@example.test',
            'imap_password_enc' => (new MailCredentialCryptoService())->encrypt('irrelevant'),
            'imap_enabled' => true,
            'mail_badge_enabled' => true,
            'mail_last_unseen_count' => $unseen,
            'mail_last_uid_seen' => '42',
            'mail_last_checked_at' => Carbon::now()->subMinutes($checkedMinutesAgo),
        ]);

        return $this->user;
    }

    private function buildContainer(): \Psr\Container\ContainerInterface
    {
        $builder = new ContainerBuilder();
        Dotenv::createImmutable(dirname(__DIR__, 2))->safeLoad();
        (require dirname(__DIR__, 2) . '/src/Settings.php')($builder);
        (require dirname(__DIR__, 2) . '/src/Dependencies.php')($builder);

        return $builder->build();
    }

    private function makeHandler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response())->withStatus(200);
            }
        };
    }
}
