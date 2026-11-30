<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Attachment;
use App\Services\EntityAttachmentService;
use App\Services\EntityCleanupService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\MovesAttachmentsToDisk;
use Tests\Unit\Bootstrap;

/**
 * Jeder Löschweg eines Anhangs entfernt auch seine Datei auf der Platte.
 * Bulk-Deletes feuern keine Model-Events - aufgeräumt wird deshalb im Dienst.
 */
final class AttachmentDeleteRemovesFileFeatureTest extends TestCase
{
    use MovesAttachmentsToDisk;

    private const ENTITY_TYPE = 'task';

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

    public function testDeleteForEntityRemovesFile(): void
    {
        [$id, $path] = $this->attachmentOnDisk(9101);

        $this->assertTrue($this->service()->deleteForEntity(self::ENTITY_TYPE, 9101, $id));

        $this->assertFalse($this->attachmentFileExists($path));
    }

    public function testDeleteManyRemovesFiles(): void
    {
        [$first, $firstPath] = $this->attachmentOnDisk(9102);
        [$second, $secondPath] = $this->attachmentOnDisk(9102);
        [, $foreignPath] = $this->attachmentOnDisk(9103);

        $this->assertSame(2, $this->service()->deleteManyForEntity(self::ENTITY_TYPE, 9102, [$first, $second]));

        $this->assertFalse($this->attachmentFileExists($firstPath));
        $this->assertFalse($this->attachmentFileExists($secondPath));
        $this->assertTrue($this->attachmentFileExists($foreignPath), 'Fremde Anhänge bleiben liegen.');
    }

    public function testDeleteAllForEntitiesRemovesFiles(): void
    {
        [, $a] = $this->attachmentOnDisk(9104);
        [, $b] = $this->attachmentOnDisk(9104);
        [, $c] = $this->attachmentOnDisk(9105);
        [, $other] = $this->attachmentOnDisk(9106);

        $this->assertSame(3, $this->service()->deleteAllForEntities(self::ENTITY_TYPE, [9104, 9105]));

        $this->assertFalse($this->attachmentFileExists($a));
        $this->assertFalse($this->attachmentFileExists($b));
        $this->assertFalse($this->attachmentFileExists($c));
        $this->assertTrue($this->attachmentFileExists($other));
    }

    public function testEntityCleanupRemovesFiles(): void
    {
        [, $path] = $this->attachmentOnDisk(9107);

        (new EntityCleanupService())->purgeForEntities(self::ENTITY_TYPE, [9107]);

        $this->assertFalse($this->attachmentFileExists($path));
    }

    public function testDeleteAttachmentRemovesFile(): void
    {
        [$id, $path] = $this->attachmentOnDisk(9108);

        $this->service()->deleteAttachment(Attachment::query()->findOrFail($id));

        $this->assertNull(Attachment::query()->find($id));
        $this->assertFalse($this->attachmentFileExists($path));
    }

    /**
     * Rollt die umschließende Transaktion zurück, kommen die Zeilen wieder -
     * ihre Dateien müssen dann noch da sein. Gelöscht wird erst, wenn die
     * Arbeit erfolgreich zurückkehrt.
     */
    public function testRolledBackTransactionKeepsTheFiles(): void
    {
        [$id, $path] = $this->attachmentOnDisk(9110);
        $cleanup = new EntityCleanupService($this->service());

        try {
            $cleanup->deferringFileDeletes(static function () use ($cleanup): void {
                Capsule::connection()->transaction(static function () use ($cleanup): void {
                    $cleanup->purgeForEntities(self::ENTITY_TYPE, [9110]);
                    throw new \RuntimeException('Abbruch nach dem Löschen der Anhänge');
                });
            });
            $this->fail('Die Ausnahme muss durchgereicht werden.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Abbruch nach dem Löschen der Anhänge', $exception->getMessage());
        }

        $this->assertNotNull(Attachment::query()->find($id), 'Die Zeile ist zurückgerollt.');
        $this->assertTrue($this->attachmentFileExists($path), 'Ihre Datei muss noch da sein.');
    }

    public function testCommittedTransactionRemovesTheFilesAfterwards(): void
    {
        [, $path] = $this->attachmentOnDisk(9111);
        $cleanup = new EntityCleanupService($this->service());

        $cleanup->deferringFileDeletes(static function () use ($cleanup, $path): void {
            Capsule::connection()->transaction(static function () use ($cleanup): void {
                $cleanup->purgeForEntities(self::ENTITY_TYPE, [9111]);
            });
        });

        $this->assertFalse($this->attachmentFileExists($path));
    }

    /**
     * Mit dem Transaktionsmanager der Produktion (Dependencies.php) braucht
     * ein Aufrufer den Rahmen nicht mehr selbst: Ohne offene Transaktion geht
     * die Datei sofort, in einer zurückgerollten bleibt sie liegen.
     *
     * Der Manager kommt hier erst nach der Testtransaktion dazu und kennt sie
     * deshalb nicht - für ihn ist der Test auf Ebene 0, wie die Produktion.
     */
    public function testWithTransactionManagerFilesFollowTheTransaction(): void
    {
        [, $direct] = $this->attachmentOnDisk(9112);
        [, $rolledBack] = $this->attachmentOnDisk(9113);
        $connection = Capsule::connection();
        $connection->setTransactionManager(new \Illuminate\Database\DatabaseTransactionsManager());

        try {
            $this->service()->deleteAllForEntities(self::ENTITY_TYPE, [9112]);
            try {
                $connection->transaction(function (): void {
                    $this->service()->deleteAllForEntities(self::ENTITY_TYPE, [9113]);
                    throw new \RuntimeException('zurückrollen');
                });
            } catch (\RuntimeException) {
                // erwartet
            }
        } finally {
            $connection->unsetTransactionManager();
        }

        $this->assertFalse($this->attachmentFileExists($direct), 'Ohne offene Transaktion sofort gelöscht.');
        $this->assertTrue($this->attachmentFileExists($rolledBack), 'Zurückgerollt: Die Datei bleibt.');
    }

    public function testDatabaseRowDeleteStillWorks(): void
    {
        $id = $this->attachmentRow(9109);

        $this->assertTrue($this->service()->deleteForEntity(self::ENTITY_TYPE, 9109, $id));
        $this->assertNull(Attachment::query()->find($id));
    }

    private function service(): EntityAttachmentService
    {
        return new EntityAttachmentService(new NullLogger());
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function attachmentOnDisk(int $entityId): array
    {
        $id = $this->attachmentRow($entityId);

        return [$id, $this->moveAttachmentToDisk($id)];
    }

    private function attachmentRow(int $entityId): int
    {
        return (int) Attachment::create([
            'entity_type' => self::ENTITY_TYPE,
            'entity_id' => $entityId,
            'filename' => bin2hex(random_bytes(8)) . '_notiz.pdf',
            'original_name' => 'notiz.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 6,
            'file_content' => 'Inhalt',
        ])->id;
    }
}
