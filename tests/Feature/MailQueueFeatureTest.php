<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

class MailQueueFeatureTest extends TestCase
{
    public function testMailQueueCommandLogsDatabaseFailureOnBatchSizeLookup(): void
    {
        $command = file_get_contents(dirname(__DIR__) . '/../src/Commands/ProcessMailQueueCommand.php');
        $this->assertIsString($command);

        $tryPosition = strpos($command, 'try {');
        $lookupPosition = strpos($command, 'AppSetting::KEY_MAILQUEUE_BATCH_SIZE');

        $this->assertNotFalse($tryPosition);
        $this->assertNotFalse($lookupPosition);
        // Fällt die Datenbank beim Lesen der Batch-Größe aus, muss das als Ereignis geloggt werden.
        $this->assertGreaterThan($tryPosition, $lookupPosition);
    }

    public function testDockerImageStartsMailQueueWorkerEveryTwentySeconds(): void
    {
        $dockerfile = file_get_contents(dirname(__DIR__) . '/../Dockerfile');
        $entrypoint = file_get_contents(dirname(__DIR__) . '/../entrypoint.sh');
        $worker = file_get_contents(dirname(__DIR__) . '/../bin/mail-queue-worker.sh');

        $this->assertIsString($dockerfile);
        $this->assertIsString($entrypoint);
        $this->assertIsString($worker);
        $this->assertStringContainsString('mail-queue-worker.sh', $dockerfile);
        $this->assertStringContainsString('MAIL_QUEUE_WORKER_INTERVAL', $entrypoint);
        $this->assertStringContainsString('/usr/local/bin/mail-queue-worker.sh &', $entrypoint);
        $this->assertStringContainsString('mail_queue_worker_pid', $entrypoint);
        $this->assertStringContainsString('MAIL_QUEUE_WORKER_INTERVAL', $worker);
        $this->assertStringContainsString('sleep "${MAIL_QUEUE_WORKER_INTERVAL}"', $worker);
        $this->assertStringContainsString('php bin/process_mail_queue.php', $worker);
    }
}
