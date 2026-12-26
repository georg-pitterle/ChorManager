<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

class NewsletterFeatureTest extends TestCase
{
    public function testNewsletterKnowsExactlyTwoStatuses(): void
    {
        $this->assertSame('draft', \App\Models\Newsletter::STATUS_DRAFT);
        $this->assertSame('sent', \App\Models\Newsletter::STATUS_SENT);
        $this->assertSame(['draft', 'sent'], \App\Models\Newsletter::SUPPORTED_STATUSES);
    }

    public function testLockingServiceNoLongerOffersGetLockInfo(): void
    {
        // getLockInfo() gab es einmal, aufgerufen wurde es nirgends - und es
        // schrieb beim bloßen Nachfragen (releaseLock() in einer Abfrage). Es ist
        // entfernt; die Zusicherung hält fest, dass es nicht unbemerkt
        // zurückkehrt.
        $this->assertFalse(method_exists(\App\Services\NewsletterLockingService::class, 'getLockInfo'));
    }

    public function testMigrationAddsQueuedNewsletterRecipientStatusForQueueWorkflow(): void
    {
        $migrationPath = dirname(__DIR__) . '/../db/migrations/20260419223000_add_queued_status_to_newsletter_recipients.php';

        $this->assertFileExists($migrationPath);

        $migrationContent = file_get_contents($migrationPath);
        $this->assertIsString($migrationContent);
        $this->assertStringContainsString("enum('pending','queued','sent','failed')", $migrationContent);
        $this->assertStringContainsString('ALTER TABLE newsletter_recipients', $migrationContent);
    }

    /**
     * Test newsletter schema does not expose removed legacy statuses
     */
    public function testNewsletterMigrationOmitsLegacyStatuses(): void
    {
        $migrationContent = file_get_contents(dirname(__DIR__) . '/../db/migrations/20260314130000_initial.php');

        $this->assertIsString($migrationContent);
        $this->assertStringContainsString("status enum('draft','sent')", $migrationContent);
        $this->assertStringNotContainsString("scheduled', 'sent', 'archived", $migrationContent);
    }

    public function testEnvExampleDocumentsDisableMailSendParameter(): void
    {
        $envExample = file_get_contents(dirname(__DIR__) . '/../.env.example');
        $this->assertIsString($envExample);
        $this->assertStringContainsString('DISABLE_MAIL_SEND=true', $envExample);
    }

    public function testNewsletterRecipientSourcesMigrationExistsAndContainsDataBackfill(): void
    {
        $migrationPath = dirname(__DIR__) . '/../db/migrations/20260513220000_add_newsletter_recipient_sources.php';
        $this->assertFileExists($migrationPath);

        $migrationContent = file_get_contents($migrationPath);
        $this->assertIsString($migrationContent);
        $this->assertStringContainsString('newsletter_recipient_sources', $migrationContent);
        $this->assertStringContainsString("'project_members'", $migrationContent);
        $this->assertStringContainsString("'event_attendees'", $migrationContent);
        $this->assertStringContainsString('removeColumn(\'event_id\')', $migrationContent);
        $this->assertStringContainsString('INNER JOIN newsletter_recipient_sources', $migrationContent);
    }

    public function testNewsletterScriptsBuildSourcePayloadAndCallPreviewEndpoint(): void
    {
        $createScriptContent = file_get_contents(dirname(__DIR__) . '/../public/js/newsletters-create.js');
        $editScriptContent = file_get_contents(dirname(__DIR__) . '/../public/js/newsletters-edit.js');

        $this->assertIsString($createScriptContent);
        $this->assertIsString($editScriptContent);

        $this->assertStringContainsString('audiencePayload', $createScriptContent);
        $this->assertStringContainsString('/newsletters/resolve-recipients-preview', $createScriptContent);
        $this->assertStringContainsString('recipient-count-badge', $createScriptContent);

        $this->assertStringContainsString('audiencePayload', $editScriptContent);
        $this->assertStringContainsString('/newsletters/resolve-recipients-preview', $editScriptContent);
        $this->assertStringContainsString('recipient-count-badge', $editScriptContent);
    }
}
