<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\CsrfMiddleware;
use App\Middleware\MailQueueProcessingMiddleware;
use App\Middleware\NotificationReminderMiddleware;
use App\Middleware\RegistrationReminderMiddleware;
use App\Models\AppSetting;
use App\Util\AfterResponse;
use App\Util\MachineRequestPaths;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;
use Tests\Unit\Bootstrap;

/**
 * Von Maschine zu Maschine wird nebenbei nichts erledigt.
 *
 * Die drei nebenbei erledigten Arbeiten - Mailwarteschlange, Anmelde-Erinnerung,
 * Benachrichtigungs-Erinnerung - hingen ohne jede Pfad-Prüfung global und
 * fragten nach **jeder** Antwort ihre Wartezeit ab. Bezahlt hat das auch jeder
 * PROPFIND des Noten-Ordners (ein einziges Auflisten fragt viele Pfade
 * nacheinander ab), jedes Speichern aus Collabora über WOPI, jede Rückmeldung
 * der Mailprovider und der Token-Endpunkt des OIDC-Providers. Keine dieser
 * Anfragen ist je die, auf die ein Mitglied wartet - und keine kommt von einem
 * Browser, der die Seite danach noch braucht.
 *
 * Die Liste dieser Pfade führte die CsrfMiddleware ohnehin schon, aus demselben
 * Grund: Dort weist sich der Absender über Basic-Auth, Zugangstoken, Signatur
 * oder Client-Secret aus und nie über eine Sitzung. Zwei Abschriften derselben
 * Liste heißen zwei Stellen, an denen ein neuer Endpunkt in der einen landet und
 * in der anderen vergessen wird. Sie steht deshalb in `MachineRequestPaths`, und
 * dieser Test hält beide Seiten daran fest: Was von der CSRF-Prüfung
 * ausgenommen ist, bleibt auch von der Nebenbei-Arbeit verschont.
 */
final class OpportunisticWorkSkipsMachinePathsFeatureTest extends TestCase
{
    /** @var list<string> */
    private const MARKER_KEYS = [
        'mailqueue_last_opportunistic_run_at',
        'registration_reminder_last_check_at',
        'notification_reminder_last_check_at',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        AppSetting::query()->whereIn('setting_key', self::MARKER_KEYS)->delete();
        AppSetting::query()->where('setting_key', 'mailqueue_trigger_mode')->delete();
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function machinePathProvider(): iterable
    {
        yield 'Noten-Ordner (WebDAV-Wurzel)' => ['/webdav'];
        yield 'Noten-Ordner (Datei im Baum)' => ['/webdav/Projekt/Lied.pdf'];
        yield 'Collabora (WOPI)' => ['/wopi/files/7/contents'];
        yield 'Zustellrückmeldung' => ['/mail/delivery/webhook'];
        yield 'Unzustellbarkeit' => ['/mail/delivery/dsn'];
        yield 'Scaleway Topics and Events' => ['/mail/delivery/scaleway'];
        yield 'OIDC-Token-Endpunkt' => ['/oidc/token'];
    }

    #[DataProvider('machinePathProvider')]
    public function testNoOpportunisticWorkIsDoneForAMachinePath(string $path): void
    {
        $this->assertTrue(
            MachineRequestPaths::matches($path),
            $path . ' gilt nicht als Maschinen-Pfad.'
        );

        $queries = $this->countSettingQueriesFor($path);

        $this->assertSame(
            0,
            $queries,
            $path . ' darf keine einzige Abfrage auf app_settings kosten.'
        );
    }

    /**
     * Die Gegenprobe: Auf einer echten Seite wird weiterhin nebenbei gearbeitet.
     * Ohne sie bliebe ein Überspringen unbemerkt, das alle Pfade erwischt.
     */
    public function testAnOrdinaryPageStillReachesTheWaitingPeriodCheck(): void
    {
        $this->assertFalse(MachineRequestPaths::matches('/dashboard'));

        $this->assertGreaterThan(
            0,
            $this->countSettingQueriesFor('/dashboard'),
            'Eine gewöhnliche Seite muss die Wartezeit weiterhin prüfen.'
        );
    }

    /**
     * Ein Pfad, der nur mit einem Maschinen-Pfad anfängt, ist keiner. Dieselbe
     * Grenze zieht die CsrfMiddleware: `/mail/delivery/webhook/x` bleibt
     * geschützt, und hier bleibt er Arbeit wie jede andere Seite.
     */
    public function testAPathThatMerelyStartsLikeAMachinePathIsNotOne(): void
    {
        $this->assertFalse(MachineRequestPaths::matches('/mail/delivery/webhook/x'));
        $this->assertFalse(MachineRequestPaths::matches('/webdavage'));
        $this->assertFalse(MachineRequestPaths::matches('/oidc/authorize'));
    }

    /**
     * Beide Seiten derselben Liste.
     *
     * Jeder Pfad, den die Nebenbei-Arbeit überspringt, muss auch ohne
     * CSRF-Token durch die CsrfMiddleware kommen - sonst sind es doch wieder
     * zwei Listen, und ein neuer Endpunkt landet in einer davon.
     */
    #[DataProvider('machinePathProvider')]
    public function testEveryMachinePathIsAlsoExemptFromTheCsrfCheck(string $path): void
    {
        $reached = false;
        $handler = new class ($reached) implements RequestHandlerInterface {
            public function __construct(private bool &$reached)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->reached = true;

                return new SlimResponse(200);
            }
        };

        $response = (new CsrfMiddleware())->process(
            (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost' . $path),
            $handler
        );

        $this->assertTrue($reached, $path . ' kam nicht ohne CSRF-Token durch.');
        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * Zählt die Abfragen auf `app_settings`, die ein Durchlauf der drei
     * Middlewares für diesen Pfad auslöst - Arbeit und Wartezeit-Prüfung
     * zusammen.
     */
    private function countSettingQueriesFor(string $path): int
    {
        $afterResponse = new AfterResponse(static function (): void {
        }, false);

        $neverCalled = static function (): never {
            throw new RuntimeException('Für einen Maschinen-Pfad darf kein Dienst entstehen.');
        };

        $middlewares = [
            new MailQueueProcessingMiddleware($neverCalled, new NullLogger(), $afterResponse),
            new RegistrationReminderMiddleware($neverCalled, new NullLogger(), $afterResponse),
            new NotificationReminderMiddleware($neverCalled, new NullLogger(), $afterResponse),
        ];

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost' . $path);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new SlimResponse(200);
            }
        };

        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            foreach ($middlewares as $middleware) {
                $middleware->process($request, $handler);
            }

            $afterResponse->runPending();

            $settingQueries = array_filter(
                $connection->getQueryLog(),
                static fn (array $entry): bool => str_contains((string) $entry['query'], 'app_settings')
            );
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        return count($settingQueries);
    }
}
