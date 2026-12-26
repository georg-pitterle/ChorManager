<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\NewsletterController;
use App\Controllers\NewsletterTemplateController;
use App\Models\MailQueue;
use App\Models\Newsletter;
use App\Models\NewsletterTemplate;
use App\Models\User;
use App\Services\NewsletterLockingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Was in Newsletter und Vorlagen gelangt, ist geprüft und gesäubert, und wer die
 * Bearbeitungssperre nicht hält, ändert und versendet nichts.
 *
 * Diese Regeln standen bis Dezember 2026 nur als Textsuche in der Suite: Fünf davon ließen
 * sich im Controller abschalten, ohne dass ein Test rot wurde.
 */
final class NewsletterWriteRulesFeatureTest extends TestCase
{
    use RendersRealPages;

    private const JSON = ['Accept' => 'application/json'];

    private User $editor;

    private function draft(string $content = '<p>Alt</p>'): Newsletter
    {
        $this->editor = $this->person('Redaktion');

        return Newsletter::create([
            'title' => 'Alter Titel',
            'content_html' => $content,
            'status' => Newsletter::STATUS_DRAFT,
            'created_by' => $this->editor->id,
        ]);
    }

    private function lockFor(Newsletter $newsletter, User $user): void
    {
        $this->assertTrue($this->container->get(NewsletterLockingService::class)->acquireLock($newsletter, (int) $user->id));
    }

    /** @param array<string, mixed> $body */
    private function call(string $controller, string $action, ?Newsletter $newsletter, array $body): ResponseInterface
    {
        $session = ['user_id' => (int) $this->editor->id, 'can_manage_newsletters' => true];
        $request = $this->makeRequest('POST', '/newsletters', $body, [], self::JSON);

        return $this->controllerFor($controller, $session)->{$action}(
            $newsletter === null ? $request : $request->withAttribute('id', (string) $newsletter->id),
            $this->makeResponse()
        );
    }

    public function testOnlyTheHolderOfTheLockSaves(): void
    {
        $newsletter = $this->draft();
        $body = ['title' => 'Neuer Titel', 'content_html' => '<p>Neu</p>'];

        $this->assertSame(403, $this->call(NewsletterController::class, 'update', $newsletter, $body)->getStatusCode());
        $this->assertSame('Alter Titel', $newsletter->fresh()?->title);

        $this->lockFor($newsletter, $this->editor);
        $this->assertSame(200, $this->call(NewsletterController::class, 'update', $newsletter, $body)->getStatusCode());
        $this->assertSame('Neuer Titel', $newsletter->fresh()?->title);
    }

    #[DataProvider('mailingActions')]
    public function testALockOfAnotherPersonStopsTheMailing(string $action): void
    {
        $newsletter = $this->draft();
        $this->lockFor($newsletter, $this->person('Andere'));
        $before = MailQueue::count();

        $response = $this->call(NewsletterController::class, $action, $newsletter, []);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('anderen Person', json_decode((string) $response->getBody(), true)['error']);
        $this->assertSame($before, MailQueue::count());
        $this->assertSame(Newsletter::STATUS_DRAFT, $newsletter->fresh()?->status);
    }

    /** @return iterable<string, array{string}> */
    public static function mailingActions(): iterable
    {
        yield 'Versand' => ['send'];
        yield 'Testmail' => ['testMail'];
    }

    #[DataProvider('drafts')]
    public function testADraftNeedsATitleThatFitsAndSomeContent(string $title, string $content, bool $accepted): void
    {
        $this->draft();
        $before = Newsletter::count();

        $response = $this->call(NewsletterController::class, 'store', null, [
            'title' => $title,
            'content_html' => $content,
        ]);

        $this->assertSame($accepted ? $before + 1 : $before, Newsletter::count());
        $this->assertSame(!$accepted, $response->getStatusCode() === 422);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function drafts(): iterable
    {
        yield 'längster Titel' => [str_repeat('ä', 255), '<p>Text</p>', true];
        yield 'zu langer Titel' => [str_repeat('ä', 256), '<p>Text</p>', false];
        yield 'kein Titel' => [' ', '<p>Text</p>', false];
        yield 'leerer Absatz' => ['Titel', '<p> </p>', false];
        yield 'nur ein Bild' => ['Titel', '<p><img src="/logo" alt="Plakat"></p>', true];
    }

    /** Eine Vorlage landet in jedem Newsletter, der auf ihr aufbaut. */
    public function testTemplatesAreStoredWithoutScripts(): void
    {
        $dirty = '<p>Hallo</p><script>alert(1)</script><p onclick="alert(2)">Chor</p>';
        $newsletter = $this->draft($dirty);
        $name = 'Vorlage ' . bin2hex(random_bytes(4));

        $this->call(NewsletterTemplateController::class, 'store', null, ['name' => $name, 'content_html' => $dirty]);
        $this->call(NewsletterTemplateController::class, 'storeFromNewsletter', $newsletter, [
            'template_name' => $name . ' aus Newsletter',
        ]);

        $stored = NewsletterTemplate::where('name', 'like', $name . '%')->pluck('content_html');
        $this->assertCount(2, $stored);
        foreach ($stored as $html) {
            $this->assertStringContainsString('Hallo', $html);
            $this->assertStringNotContainsString('script', $html);
            $this->assertStringNotContainsString('onclick', $html);
        }
    }

    #[DataProvider('templates')]
    public function testTemplateNameAndTitleMustFitTheirColumns(string $name, string $title, int $status): void
    {
        $this->draft();
        $before = NewsletterTemplate::count();

        $response = $this->call(NewsletterTemplateController::class, 'store', null, [
            'name' => $name,
            'default_title' => $title,
            'content_html' => '<p>Text</p>',
        ]);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame($status === 201 ? $before + 1 : $before, NewsletterTemplate::count());
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function templates(): iterable
    {
        yield 'beide gerade noch' => [str_repeat('ä', 255), str_repeat('ö', 255), 201];
        yield 'Name zu lang' => [str_repeat('ä', 256), '', 422];
        yield 'Titel zu lang' => ['Name', str_repeat('ö', 256), 422];
        yield 'ohne Name' => ['', '', 422];
    }
}
