<?php

declare(strict_types=1);

namespace App\Commands;

use App\Models\AppSetting;
use App\Services\MailDeliveryService;
use App\Util\DatabaseOutage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ProcessMailQueueCommand extends Command
{
    protected static string $defaultName = 'mail:process-queue';

    private readonly DatabaseOutage $outage;

    /**
     * @param string|null $outageMarkerPath Hält den Beginn eines Datenbankausfalls über die einzelnen
     *                                      Worker-Läufe hinweg fest; jeder Lauf ist ein eigener Prozess.
     */
    public function __construct(
        private readonly MailDeliveryService $deliveryService,
        private readonly LoggerInterface $logger,
        ?string $outageMarkerPath = null
    ) {
        $this->outage = new DatabaseOutage($outageMarkerPath ?? sys_get_temp_dir() . '/chormanager-mail-queue-db-outage');
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('mail:process-queue');
        $this->setDescription('Process pending mail queue entries.');
        $this->setHelp('Processes due mail queue entries with the configured batch size.');
    }

    protected function execute(InputInterface $input, OutputInterface $_output): int
    {
        // Null, solange die Batch-Größe nicht gelesen werden konnte (z. B. Datenbank beim Start nicht erreichbar).
        $batchSize = null;

        try {
            $batchSize = max(1, (int) AppSetting::text(AppSetting::KEY_MAILQUEUE_BATCH_SIZE, '50'));

            $this->logger->debug(
                'Starting mail queue processing.',
                [
                    'event' => 'mail_queue.process.start',
                    'batch_size' => $batchSize,
                ]
            );

            $repairedCount = $this->deliveryService->repairStaleSendingEntries();
            $this->logger->debug(
                'Stale sending entries repaired by watchdog.',
                [
                    'event' => 'mail_queue.watchdog.repaired',
                    'repaired_count' => $repairedCount,
                ]
            );

            $stats = $this->deliveryService->processDueEntries($batchSize);

            $this->logger->debug(
                'Mail queue processing completed.',
                [
                    'event' => 'mail_queue.process.completed',
                    'batch_size' => $batchSize,
                    'sent' => (int) ($stats['sent'] ?? 0),
                    'skipped' => (int) ($stats['skipped'] ?? 0),
                    'failed' => (int) ($stats['failed'] ?? 0),
                    'dead' => (int) ($stats['dead'] ?? 0),
                ]
            );

            $this->outage->end();

            return Command::SUCCESS;
        } catch (\Throwable $exception) {
            $context = [
                'event' => 'mail_queue.process.failed',
                'batch_size' => $batchSize,
                'exception' => $exception,
            ];

            if (DatabaseOutage::causedBy($exception)) {
                $context['outage_seconds'] = $this->outage->seconds();

                if ($this->outage->isTransient($context['outage_seconds'])) {
                    $context['event'] = 'mail_queue.process.db_unavailable';
                    $this->logger->warning('Mail queue processing skipped, database unavailable.', $context);

                    return Command::FAILURE;
                }
            }

            $this->logger->error('Mail queue processing failed.', $context);

            return Command::FAILURE;
        }
    }
}
