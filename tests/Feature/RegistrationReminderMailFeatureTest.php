<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MailQueue;
use App\Services\MailQueueService;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

class RegistrationReminderMailFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        Bootstrap::setupTestDatabase();
    }

    public function testReminderTemplateExistsWithDirectLink(): void
    {
        $path = dirname(__DIR__) . '/../templates/emails/notification_event_registration_due.twig';
        $this->assertFileExists($path);

        $template = file_get_contents($path);
        $this->assertIsString($template);
        // Der Link steckt seit dem gemeinsamen Mail-Layout im Button- und im Fallback-Baustein.
        $this->assertStringContainsString('ui.action_button(link,', $template);
        $this->assertStringContainsString('ui.fallback_url(link)', $template);
        $this->assertStringContainsString('Anmeldeschluss', $template);
    }
}
