<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\PushDeliveryService;
use App\Util\DatabaseOutage;
use App\Util\PushConfig;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Versendet fällige Push-Nachrichten. Läuft in der Schleife von
 * `bin/mail-queue-worker.sh` direkt nach der Mail-Warteschlange.
 *
 * Ohne VAPID-Schlüssel ist Push auf der Installation aus; der Befehl endet
 * dann still mit 0, damit der Worker nicht alle 20 Sekunden einen Fehler
 * schreibt.
 */
class ProcessPushQueueCommand extends Command
{
    private const BATCH_SIZE = 100;

    /** So lange bleiben zugestellte und aufgegebene Zeilen zur Fehlersuche stehen. */
    private const RETENTION_DAYS = 14;

    private readonly DatabaseOutage $outage;

    /**
     * @param string|null $outageMarkerPath Beginn eines Datenbankausfalls über die Worker-Läufe hinweg;
     *                                      eigene Datei, weil die Mail-Warteschlange ihre eigene führt.
     */
    public function __construct(
        private readonly PushDeliveryService $deliveryService,
        private readonly PushConfig $config,
        private readonly LoggerInterface $logger,
        ?string $outageMarkerPath = null
    ) {
        $this->outage = new DatabaseOutage($outageMarkerPath ?? sys_get_temp_dir() . '/chormanager-push-queue-db-outage');
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('push:process-queue');
        $this->setDescription('Send due push notifications.');
    }

    protected function execute(InputInterface $input, OutputInterface $_output): int
    {
        if (!$this->config->isConfigured()) {
            return Command::SUCCESS;
        }

        try {
            $this->deliveryService->processDueEntries(self::BATCH_SIZE);
            $this->deliveryService->pruneFinished(self::RETENTION_DAYS);
        } catch (\Throwable $e) {
            $context = [
                'event' => 'push.queue_failed',
                'exception' => $e,
            ];

            if (DatabaseOutage::causedBy($e)) {
                $context['outage_seconds'] = $this->outage->seconds();

                if ($this->outage->isTransient($context['outage_seconds'])) {
                    $context['event'] = 'push.queue_db_unavailable';
                    $this->logger->warning('Push queue processing skipped, database unavailable.', $context);

                    return Command::FAILURE;
                }
            }

            $this->logger->error('Push queue processing failed.', $context);

            return Command::FAILURE;
        }

        $this->outage->end();

        return Command::SUCCESS;
    }
}
