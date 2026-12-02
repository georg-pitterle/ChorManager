<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Files;

use App\Services\BackupLock;
use App\Services\Files\DeferredFileDeletes;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Die Vormerkliste entscheidet, ob die Datei eines gelöschten Anhangs sofort von
 * der Platte geht oder liegen bleibt, bis das laufende Backup sie im Pool hat.
 *
 * Die Richtung ist unsymmetrisch, und daran hängen diese Tests: Eine zu Unrecht
 * liegengebliebene Datei kostet Platz und findet der Aufräumlauf
 * (purge_file_trash.php --orphans); eine zu Unrecht gelöschte ist weg, und
 * bemerkt wird das erst bei einem Restore, der eine Zeile ohne ihre Datei
 * zurückbringt.
 */
final class DeferredFileDeletesTest extends TestCase
{
    private const PATH = 'ab/cd/0123456789abcdef0123456789abcdef';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/chormanager_deferred_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0750, true);
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->dir) ?: [], ['.', '..']) as $entry) {
            unlink($this->dir . '/' . $entry);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }

        parent::tearDown();
    }

    private function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<string, mixed>}> */
            public array $records = [];

            /**
             * @param mixed $level
             * @param string|\Stringable $message
             * @param array<string, mixed> $context
             */
            public function log($level, $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }

            /** @return list<string> */
            public function events(): array
            {
                return array_map(
                    static fn (array $record): string => (string) ($record['context']['event'] ?? ''),
                    $this->records
                );
            }
        };
    }

    public function testWithoutLockFileNoBackupIsRunning(): void
    {
        $deferred = new DeferredFileDeletes($this->dir);

        $this->assertFalse($deferred->backupRunning());
    }

    public function testAFreeLockFileMeansNoBackupIsRunning(): void
    {
        touch($this->dir . '/' . BackupLock::LOCK_FILE);
        $deferred = new DeferredFileDeletes($this->dir);

        $this->assertFalse($deferred->backupRunning());
    }

    /**
     * Antwort 1 aus Review-Lauf 92: Lässt sich die Sperrdatei nicht öffnen, gilt
     * das als laufendes Backup.
     *
     * Vorher hieß "nicht lesbar" dasselbe wie "keine Sperre" - die Datei wurde
     * sofort gelöscht, also genau in der Lage, für die es die Liste gibt, und
     * ohne eine Spur im Protokoll.
     */
    public function testAnUnreadableLockFileCountsAsARunningBackup(): void
    {
        touch($this->dir . '/' . BackupLock::LOCK_FILE);
        $logger = $this->logger();
        $deferred = new DeferredFileDeletes($this->dir, $logger, static fn (): false => false);

        $this->assertTrue($deferred->backupRunning());
        $this->assertContains('backup.lock.unreadable', $logger->events());
    }

    public function testDeferredPathsComeBackOnceAndClearTheList(): void
    {
        $deferred = new DeferredFileDeletes($this->dir);
        $deferred->defer([self::PATH]);
        $deferred->defer([self::PATH]);

        $this->assertSame([self::PATH], $deferred->take(), 'Ein doppelt vorgemerkter Pfad steht einmal.');
        $this->assertSame([], $deferred->take(), 'Die Liste ist danach leer.');
    }

    public function testAPathOutsideTheSchemeIsNeverRecorded(): void
    {
        $deferred = new DeferredFileDeletes($this->dir);
        $deferred->defer(['../../etc/passwd', '']);

        $this->assertSame([], $deferred->take());
    }

    /**
     * Antwort 1 aus Review-Lauf 92, zweite Hälfte: Scheitert das Vormerken,
     * bleibt es bei einer Protokollzeile.
     *
     * Das Löschen läuft nach dem Commit der Zeile (EntityAttachmentService über
     * den Transaktionsmanager). Eine Ausnahme von hier käme also, wenn die
     * Löschung schon geschrieben ist, und machte aus einer stillen Lücke eine
     * Fehlerseite. Die Datei bleibt in beiden Fällen liegen - das ist die
     * Richtung, die zählt.
     */
    public function testAFailedRecordingIsLoggedInsteadOfThrown(): void
    {
        // Das Verzeichnis gibt es nicht und es lässt sich nicht anlegen, weil
        // schon eine Datei an der Stelle des übergeordneten Ordners liegt.
        $blocked = $this->dir . '/blocker';
        touch($blocked);
        $logger = $this->logger();
        $deferred = new DeferredFileDeletes($blocked . '/backups', $logger);

        $deferred->defer([self::PATH]);

        $this->assertContains('backup.files.defer_failed', $logger->events());
    }
}
