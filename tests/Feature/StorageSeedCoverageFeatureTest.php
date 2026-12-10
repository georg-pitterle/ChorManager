<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Finance;
use App\Models\Song;
use App\Models\Sponsor;
use App\Models\Sponsorship;
use App\Models\Task;
use PHPUnit\Framework\TestCase;

/**
 * Jede Kategorie der Speicherübersicht soll auf einer frisch geseedeten
 * Installation einen Wert größer 0 haben. Geprüft wird die Quelle der Seeds,
 * damit eine gelöschte Fixture auffällt, bevor die Übersicht leer aussieht.
 */
final class StorageSeedCoverageFeatureTest extends TestCase
{
    public function testSeedsFeedEveryStorageCategory(): void
    {
        $seed = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Services/DevSeedService.php');

        // Das Speicherplatz-Recht hält der Seed-Admin wie jedes Recht - siehe DevSeedAdminRoleFeatureTest.
        $this->assertStringContainsString('array_fill_keys(Role::PERMISSIONS, 1)', $seed);
        $this->assertGreaterThanOrEqual(
            2,
            substr_count($seed, "'Ave verum corpus - Partitur.pdf'"),
            'ältere Versionen'
        );
        $this->assertStringContainsString('$this->fileService->trashFile(', $seed, 'gelöschte Datei');
        $this->assertStringContainsString('$this->fileFolderService->trash(', $seed, 'gelöschter Ordner');
        // Benannt, nicht ausgeschrieben - wie die Logo-Dateien eine Zeile tiefer
        // schon immer. Seit der Nacharbeit zu Lauf 100 nimmt der Seed die
        // ENTITY_TYPE-Konstante des jeweiligen Modells.
        $entityTypes = [
            'Event' => Event::ENTITY_TYPE,
            'Finance' => Finance::ENTITY_TYPE,
            'Song' => Song::ENTITY_TYPE,
            'Sponsor' => Sponsor::ENTITY_TYPE,
            'Sponsorship' => Sponsorship::ENTITY_TYPE,
            'Task' => Task::ENTITY_TYPE,
        ];
        foreach ($entityTypes as $model => $type) {
            $this->assertStringContainsString(
                "'entity_type' => {$model}::ENTITY_TYPE",
                $seed,
                sprintf('Anhänge %s', $type)
            );
        }
        $this->assertStringContainsString('NewsletterAttachmentService::ENTITY_TYPE', $seed);
        $this->assertStringContainsString("'entity_type' => Sponsor::LOGO_ENTITY_TYPE", $seed, 'Logo-Dateien');
        $this->assertStringContainsString('$this->seedMailQueue(', $seed);
        $this->assertStringContainsString('$this->seedUserNotifications(', $seed);
    }
}
