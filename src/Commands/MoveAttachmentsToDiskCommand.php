<?php

declare(strict_types=1);

namespace App\Commands;

use App\Models\Attachment;
use App\Services\AttachmentStore;
use App\Services\BackupLock;
use App\Services\BackupLockedException;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Collection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Zieht Anhänge aus der Datenbank (`file_content`) auf die Platte.
 *
 * Einbahn: Es gibt keinen Rückweg und keinen Schalter. Neue Anhänge landen
 * ohnehin auf der Platte; dieser Befehl ist für den Bestand und für Zeilen, die
 * ein alter Dump beim Restore zurückbringt. Wiederholbar - ein zweiter Lauf
 * findet nichts mehr, ein Abbruch mittendrin ist folgenlos, weil jede Zeile
 * ihren eigenen Ablageort trägt und bis zum Umschreiben aus der Datenbank
 * gelesen wird.
 *
 * Läuft unter der Backup-Sperre: Ein Restore zwischen dem Ablegen der Datei und
 * dem Umschreiben der Zeile könnte eine Zeile mit derselben ID, aber anderem
 * Inhalt zurückbringen, die dann auf eine fremde Datei zeigte.
 */
class MoveAttachmentsToDiskCommand extends Command
{
    protected static string $defaultName = 'attachments:move-to-disk';

    private const DEFAULT_BATCH = 50;

    /** Ergebnis je Zeile. */
    private const MOVED = 'moved';
    private const FAILED = 'failed';
    private const GONE = 'gone';

    public function __construct(
        private readonly AttachmentStore $store,
        private readonly BackupLock $lock,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('attachments:move-to-disk');
        $this->setDescription('Zieht Anhänge aus der Datenbank auf die Platte (Speicher der Dateiablage).');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Nur zählen, nichts schreiben.');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Höchstens so viele Anhänge bearbeiten.');
        $this->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Zeilen je Block.', (string) self::DEFAULT_BATCH);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $limitOption = $input->getOption('limit');
        $limit = $limitOption === null ? null : max(0, (int) $limitOption);
        $batch = max(1, (int) $input->getOption('batch'));

        if ($dryRun) {
            $output->writeln(sprintf(
                '<comment>Probelauf - es wird nichts geschrieben. Würde umziehen: %d</comment>',
                $this->remaining()
            ));

            return Command::SUCCESS;
        }

        try {
            return $this->lock->run(fn (): int => $this->moveAll($output, $limit, $batch));
        } catch (BackupLockedException) {
            $this->logger->warning('Attachment move skipped, a backup run holds the lock.', [
                'event' => 'attachment.move.skipped',
            ]);
            $output->writeln('<comment>Es läuft gerade ein Backup-Vorgang. Bitte später erneut starten.</comment>');

            return Command::FAILURE;
        }
    }

    private function moveAll(OutputInterface $output, ?int $limit, int $batch): int
    {
        $this->logger->info('Attachment move started.', ['event' => 'attachment.move.started', 'limit' => $limit]);

        $counts = [self::MOVED => 0, self::FAILED => 0, self::GONE => 0];
        Attachment::query()
            ->where('storage_driver', Attachment::DRIVER_DATABASE)
            ->select(['id', 'file_size'])
            ->chunkById($batch, function (Collection $rows) use (&$counts, $limit): bool {
                foreach ($rows as $row) {
                    if ($limit !== null && array_sum($counts) >= $limit) {
                        return false;
                    }
                    $counts[$this->moveOne((int) $row->id, (int) $row->file_size)]++;
                }

                return true;
            });

        $remaining = $this->remaining();
        $this->logger->info('Attachment move completed.', [
            'event' => 'attachment.move.completed',
            'moved' => $counts[self::MOVED],
            'failed' => $counts[self::FAILED],
            'skipped' => $counts[self::GONE],
            'remaining' => $remaining,
        ]);

        $output->writeln(sprintf('umgezogen: %d', $counts[self::MOVED]));
        $output->writeln(sprintf('fehlgeschlagen: %d', $counts[self::FAILED]));
        if ($counts[self::GONE] > 0) {
            $output->writeln(sprintf('übersprungen (inzwischen gelöscht): %d', $counts[self::GONE]));
        }
        $output->writeln(sprintf('verbleibend: %d', $remaining));
        if ($counts[self::FAILED] > 0) {
            $output->writeln(
                'Die fehlgeschlagenen Anhänge bleiben unverändert in der Datenbank und werden weiter von dort '
                . 'ausgeliefert. Gründe stehen im Protokoll (attachment.move.failed); danach erneut starten.'
            );
        }
        if ($counts[self::MOVED] > 0) {
            $output->writeln(
                'Hinweis: Die Tabelle schrumpft auf der Platte erst nach OPTIMIZE TABLE attachments; '
                . 'der nächste Dump ist sofort kleiner.'
            );
        }

        return $counts[self::FAILED] === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Eine Zeile: BLOB in eine temporäre Datei, Länge gegen `file_size`
     * prüfen, ablegen, zurücklesen und Prüfsumme vergleichen, dann die Zeile
     * umschreiben - nur wenn sie noch dieselbe ist. Jeder Fehler lässt die
     * Zeile unverändert und entfernt die neue Datei wieder. Eine inzwischen
     * gelöschte Zeile ist kein Fehler (`gone`).
     *
     * @return self::MOVED|self::FAILED|self::GONE
     */
    private function moveOne(int $id, int $fileSize): string
    {
        $row = DB::table('attachments')
            ->where('id', $id)
            ->where('storage_driver', Attachment::DRIVER_DATABASE)
            ->first(['file_content']);
        if ($row === null) {
            return self::GONE;
        }
        $content = (string) $row->file_content;
        unset($row);
        if (strlen($content) !== $fileSize) {
            return $this->fail($id, 'length_mismatch');
        }

        $source = tempnam(sys_get_temp_dir(), 'move-attachment-');
        if ($source === false) {
            return $this->fail($id, 'temp_file');
        }

        $storedPath = null;
        try {
            if (file_put_contents($source, $content) !== $fileSize) {
                // Meist eine volle Platte - mit eigenem Grund statt als
                // Prüfsummenfehler, der auf einen defekten Datenträger deutete.
                return $this->fail($id, 'temp_write');
            }
            // Ab hier zählt die Datei; der BLOB muss nicht ein zweites Mal im
            // Speicher liegen, während sie abgelegt und gegengeprüft wird.
            $expectedSha256 = hash('sha256', $content);
            unset($content);
            $stored = $this->store->store($source);
            $storedPath = $stored['storage_path'];

            $check = new Attachment();
            $check->forceFill([
                'id' => $id,
                'storage_driver' => Attachment::DRIVER_LOCAL,
                'storage_path' => $storedPath,
            ]);
            if ($this->store->sha256($check) !== $expectedSha256) {
                $this->store->deleteFile(Attachment::DRIVER_LOCAL, $storedPath);

                return $this->fail($id, 'checksum_mismatch');
            }

            $updated = DB::connection()->transaction(static fn (): int => DB::table('attachments')
                ->where('id', $id)
                ->where('storage_driver', Attachment::DRIVER_DATABASE)
                ->where('file_size', $fileSize)
                ->update([
                    'storage_driver' => Attachment::DRIVER_LOCAL,
                    'storage_path' => $storedPath,
                    'sha256' => $stored['sha256'],
                    'file_content' => null,
                ]));
            if ($updated !== 1) {
                $this->store->deleteFile(Attachment::DRIVER_LOCAL, $storedPath);

                return DB::table('attachments')->where('id', $id)->exists()
                    ? $this->fail($id, 'row_changed')
                    : self::GONE;
            }
        } catch (\Throwable $exception) {
            if ($storedPath !== null) {
                $this->store->deleteFile(Attachment::DRIVER_LOCAL, $storedPath);
            }
            $this->logger->error('Attachment move failed.', [
                'event' => 'attachment.move.failed',
                'attachment_id' => $id,
                'exception' => $exception,
            ]);

            return self::FAILED;
        } finally {
            @unlink($source);
        }

        $this->logger->debug('Attachment moved to disk.', ['event' => 'attachment.move.moved', 'attachment_id' => $id]);

        return self::MOVED;
    }

    /**
     * @return self::FAILED
     */
    private function fail(int $id, string $reason): string
    {
        $this->logger->warning('Attachment not moved.', [
            'event' => 'attachment.move.failed',
            'attachment_id' => $id,
            'reason' => $reason,
        ]);

        return self::FAILED;
    }


    private function remaining(): int
    {
        return Attachment::query()->where('storage_driver', Attachment::DRIVER_DATABASE)->count();
    }
}
