<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Newsletter;
use App\Models\NewsletterRecipientSource;
use App\Models\Project;
use App\Models\User;
use App\Services\HtmlSanitizer;
use App\Services\Mailer;
use App\Services\MailQueueService;
use App\Services\NameFormatterService;
use App\Services\NewsletterAttachmentService;
use App\Services\NewsletterMailRenderer;
use App\Services\NewsletterPlaceholderService;
use App\Services\NewsletterRecipientService;
use App\Services\NewsletterService;
use App\Util\PasswordHasher;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Der Anspruch auf den Entwurf muss auch dann zurückfallen, wenn der Versand an
 * etwas scheitert, das keine `Exception` ist.
 *
 * `send()` setzt den Newsletter vor dem Einreihen auf "versendet", damit ein
 * Doppelklick ihn nicht zweimal verschickt. Ein `TypeError` aus einer Vorlage
 * oder einem Platzhalter ist ein `Error`, keine `Exception` - blieb er
 * ungefangen, stand der Newsletter dauerhaft als versendet da, ohne dass je
 * eine Mail eingereiht wurde. Über die Oberfläche liess er sich danach weder
 * senden noch bearbeiten.
 */
final class NewsletterSendClaimReleaseFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();

        $_ENV['DISABLE_MAIL_SEND'] = $_SERVER['DISABLE_MAIL_SEND'] = 'true';

        Bootstrap::getCapsule()?->connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = Bootstrap::getCapsule()?->connection();
        if ($connection !== null && $connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    private function makeServiceWithFailingRenderer(): NewsletterService
    {
        $twig = Twig::create(dirname(__DIR__, 2) . '/templates');

        $renderer = new class ($twig) extends NewsletterMailRenderer {
            public function renderHtml(
                Newsletter $newsletter,
                string $subject,
                string $contentHtml,
                string $baseUrl,
                bool $includeBrowseLink = true,
                array $linkedFiles = []
            ): string {
                throw new \Error('Rendering ist an einem Fehler ausserhalb der Exception-Hierarchie gescheitert.');
            }
        };

        return new NewsletterService(
            new NewsletterRecipientService(),
            new Mailer(new NullLogger()),
            new HtmlSanitizer(),
            new MailQueueService(),
            new NullLogger(),
            new NewsletterPlaceholderService(new NameFormatterService()),
            $renderer,
            new NewsletterAttachmentService()
        );
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(6));

        return User::create([
            'email' => "claim_release_{$suffix}@example.test",
            'password' => PasswordHasher::hash('secret'),
            'first_name' => 'Test',
            'last_name' => 'User',
            'is_active' => 1,
        ]);
    }

    public function testDraftIsReleasedWhenDeliveryFailsWithAnError(): void
    {
        $project = Project::create(['name' => 'Claim Release ' . bin2hex(random_bytes(4))]);
        $member = $this->createUser();
        $project->users()->attach($member->id);

        $newsletter = Newsletter::create([
            'project_id' => $project->id,
            'title' => 'Entwurf mit scheiterndem Versand',
            'content_html' => '<p>Hallo Chor!</p>',
            'status' => Newsletter::STATUS_DRAFT,
            'created_by' => $member->id,
        ]);

        (new \App\Services\Audience\AudienceFilterService())->create(['project' => [(int) $project->id]], 'newsletter_id', (int) $newsletter->id);

        $thrown = null;
        try {
            $this->makeServiceWithFailingRenderer()->send($newsletter, (int) $member->id, 'https://chor.example');
        } catch (\Throwable $exception) {
            $thrown = $exception;
        }

        $this->assertNotNull($thrown, 'Ein gescheiterter Versand muss nach aussen sichtbar bleiben.');

        $stored = Newsletter::query()->find($newsletter->id);
        $this->assertNotNull($stored);
        $this->assertSame(
            Newsletter::STATUS_DRAFT,
            $stored->status,
            'Nach einem gescheiterten Versand muss der Newsletter wieder Entwurf sein.'
        );
        $this->assertNull($stored->sent_at);
    }
}
