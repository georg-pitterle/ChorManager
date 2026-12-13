<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\MailQueueProcessingMiddleware;
use App\Middleware\NotificationReminderMiddleware;
use App\Middleware\RegistrationReminderMiddleware;
use App\Models\AppSetting;
use App\Util\AfterResponse;
use App\Util\OpportunisticRunGate;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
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
 * Eine Abfrage je Wartezeit-Prüfung, nicht zwei oder drei.
 *
 * Die drei nebenbei erledigten Arbeiten lasen ihre Einstellungen einzeln: Die
 * Mailwarteschlange die Obergrenze an Läufen, dann die Betriebsart, dann ihren
 * Merker; die beiden Erinnerungen je Betriebsart und Merker. Nach jeder Antwort
 * standen damit sieben SELECTs auf `app_settings` - und drei davon holten
 * dieselbe Zeile `mailqueue_trigger_mode`.
 *
 * Gelesen wird jetzt gebündelt: Jede Prüfung holt ihre Schlüssel in einer
 * Abfrage, wie es `MailBranding` für Name und Farbe längst tut. Aus sieben
 * Abfragen werden drei - eine je Arbeit.
 *
 * Gemessen wird mit gesetzten Merkern und auf `hybrid` stehender Betriebsart:
 * Genau dann läuft jede Prüfung bis zum Ende durch und liest alles, was sie
 * braucht, ohne dass eine davon den Merker schreibt. Das ist der Normalfall -
 * die Wartezeit läuft, gearbeitet wird nicht.
 */
final class OpportunisticRunGateQueryCountFeatureTest extends TestCase
{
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
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAWaitingPeriodCheckCostsOneQuery(): void
    {
        AppSetting::putText('mailqueue_trigger_mode', 'hybrid');
        AppSetting::putText('probe_marker_key', Carbon::now()->format('Y-m-d H:i:s'));

        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $claimed = OpportunisticRunGate::tryClaim('probe_marker_key', 3600);
            $queries = $this->settingQueries($connection->getQueryLog());
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $this->assertFalse($claimed, 'Der Merker steht auf jetzt - die Wartezeit muss bremsen.');
        $this->assertCount(
            1,
            $queries,
            'Betriebsart und Merker gehören in eine Abfrage: ' . implode(' | ', $queries)
        );
    }

    /**
     * Der Normalfall einer Anfrage: Alle drei Wartezeiten laufen, gearbeitet
     * wird nicht - und das kostet drei Abfragen, nicht sieben.
     */
    public function testOneRequestAsksTheSettingsThreeTimesNotSeven(): void
    {
        AppSetting::putText('mailqueue_trigger_mode', 'hybrid');
        foreach (self::MARKER_KEYS as $markerKey) {
            AppSetting::putText($markerKey, Carbon::now()->format('Y-m-d H:i:s'));
        }

        $afterResponse = new AfterResponse(static function (): void {
        }, false);

        $neverCalled = static function (): never {
            throw new RuntimeException('Die Wartezeit läuft - es darf kein Dienst entstehen.');
        };

        $middlewares = [
            new MailQueueProcessingMiddleware($neverCalled, new NullLogger(), $afterResponse),
            new RegistrationReminderMiddleware($neverCalled, new NullLogger(), $afterResponse),
            new NotificationReminderMiddleware($neverCalled, new NullLogger(), $afterResponse),
        ];

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/dashboard');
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

            $queries = $this->settingQueries($connection->getQueryLog());
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $this->assertCount(
            3,
            $queries,
            'Eine Abfrage je Arbeit, nicht je Schlüssel: ' . implode(' | ', $queries)
        );
    }

    /**
     * @param list<array{query: string, bindings: array, time: float}> $log
     * @return list<string>
     */
    private function settingQueries(array $log): array
    {
        return array_values(array_map(
            static fn (array $entry): string => (string) $entry['query'],
            array_filter(
                $log,
                static fn (array $entry): bool => str_contains((string) $entry['query'], 'app_settings')
            )
        ));
    }
}
