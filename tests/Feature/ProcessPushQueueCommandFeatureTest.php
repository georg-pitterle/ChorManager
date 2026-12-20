<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Commands\ProcessPushQueueCommand;
use App\Services\PushDeliveryService;
use App\Util\PushConfig;
use Illuminate\Database\QueryException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Die Push-Warteschlange läuft im selben Worker direkt nach der Mail-Warteschlange und
 * trifft beim Neustart des db-Containers (Deploy) auf denselben kurzen Ausfall. Sie darf
 * darauf genauso nur warnen - ein ERROR löst das Grafana-Alerting aus.
 */
final class ProcessPushQueueCommandFeatureTest extends TestCase
{
    private string $markerPath;
    private TestHandler $logHandler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markerPath = sys_get_temp_dir() . '/chormanager_push_queue_outage_test_' . bin2hex(random_bytes(4));
        $this->logHandler = new TestHandler();
    }

    protected function tearDown(): void
    {
        if (is_file($this->markerPath)) {
            unlink($this->markerPath);
        }

        parent::tearDown();
    }

    private function runWith(PushDeliveryService $service): int
    {
        $command = new ProcessPushQueueCommand(
            $service,
            new PushConfig('public', 'private', 'mailto:test@example.org'),
            new Logger('test', [$this->logHandler]),
            $this->markerPath
        );

        return (new CommandTester($command))->execute([]);
    }

    private function failingService(\Throwable $exception): PushDeliveryService
    {
        $service = $this->createStub(PushDeliveryService::class);
        $service->method('processDueEntries')->willThrowException($exception);

        return $service;
    }

    private function missingSocket(): QueryException
    {
        return new QueryException(
            'default',
            'update push_queue set status = ?',
            [],
            new \PDOException('SQLSTATE[HY000] [2002] No such file or directory', 2002)
        );
    }

    public function testShortDatabaseOutageIsLoggedAsWarningOnly(): void
    {
        $exitCode = $this->runWith($this->failingService($this->missingSocket()));

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertFalse($this->logHandler->hasErrorRecords());
        $this->assertTrue($this->logHandler->hasWarningThatPasses(
            fn ($record) => $record->context['event'] === 'push.queue_db_unavailable'
                && isset($record->context['exception'])
        ));
        $this->assertFileExists($this->markerPath);
    }

    public function testLongDatabaseOutageEscalatesToError(): void
    {
        file_put_contents($this->markerPath, (string) (time() - 301));

        $this->runWith($this->failingService($this->missingSocket()));

        $this->assertTrue($this->logHandler->hasErrorThatPasses(
            fn ($record) => $record->context['event'] === 'push.queue_failed'
                && $record->context['outage_seconds'] >= 301
        ));
    }

    public function testOtherFailuresStayErrorsImmediately(): void
    {
        $this->runWith($this->failingService(new \RuntimeException('Push-Dienst kaputt')));

        $this->assertTrue($this->logHandler->hasErrorThatPasses(
            fn ($record) => $record->context['event'] === 'push.queue_failed'
        ));
        $this->assertFileDoesNotExist($this->markerPath);
    }

    public function testSuccessfulRunEndsTheOutage(): void
    {
        file_put_contents($this->markerPath, (string) (time() - 120));
        $service = $this->createStub(PushDeliveryService::class);
        $service->method('processDueEntries')->willReturn([]);
        $service->method('pruneFinished')->willReturn(0);

        $exitCode = $this->runWith($service);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertFileDoesNotExist($this->markerPath);
        $this->assertFalse($this->logHandler->hasErrorRecords());
    }
}
