<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\SponsorshipController;
use App\Models\Sponsor;
use App\Models\Sponsorship;
use App\Services\EntityAttachmentService;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\Unit\Bootstrap;

class SponsoringFeatureTest extends TestCase
{
    use TestHttpHelpers;
    use BuildsControllers;

    /**
     * Die Sitzung startet leer, statt zu übernehmen, was eine andere Testklasse
     * im selben Prozess hinterlassen hat.
     *
     * Konkret hing daran ein Test, der nur im parallelen Lauf und nur manchmal
     * rot wurde: Ein geerbtes `$_SESSION['user_id']` zeigt auf ein Mitglied, das
     * es in dieser Datenbank nicht (mehr) gibt. Es geht als
     * `created_by_user_id` in `Sponsorship::create()`, der Fremdschlüssel weist
     * die Zeile ab, der `try`-Block schluckt die Ausnahme - und die Anhänge,
     * um die es dem Test geht, werden nie verarbeitet. Die Zusicherung fiel
     * damit über eine Ursache, die zwei Testklassen weiter lag.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
    }

    public function testCreateSponsorshipLogsUploadRejectedForOversizedAttachmentWithoutFilename(): void
    {
        Bootstrap::setupTestDatabase();

        $sponsor = Sponsor::create(['name' => 'Upload-Ablehnungs-Test ' . bin2hex(random_bytes(4))]);

        $handlerLog = new TestHandler();
        $logger = new Logger('test');
        $logger->pushHandler($handlerLog);
        $_SESSION['can_manage_sponsoring'] = true;
        $controller = $this->sponsorshipController(['attachments' => new EntityAttachmentService($logger)]);

        $oversizedContent = str_repeat('x', (10 * 1024 * 1024) + 1);
        $stream = (new StreamFactory())->createStream($oversizedContent);
        $uploadedFile = new UploadedFile(
            $stream,
            'geheimer-vertrag.pdf',
            'application/pdf',
            strlen($oversizedContent),
            UPLOAD_ERR_OK
        );

        $request = $this->makeRequest('POST', '/sponsoring/sponsorships', [
            'sponsor_id' => (string) $sponsor->id,
            'amount' => '100',
        ])->withUploadedFiles(['attachments' => [$uploadedFile]]);

        try {
            $controller->create($request, $this->makeResponse());

            $records = $handlerLog->getRecords();
            $match = array_values(array_filter(
                $records,
                static fn ($record): bool => ($record->context['event'] ?? null) === 'security.upload.rejected'
            ));

            $this->assertNotEmpty($match);
            $this->assertSame('size_exceeded', $match[0]->context['reason']);

            foreach ($records as $record) {
                $this->assertStringNotContainsString('geheimer-vertrag', (string) json_encode($record->context));
            }
        } finally {
            Sponsorship::where('sponsor_id', $sponsor->id)->delete();
            $sponsor->delete();
        }
    }

    public function testSponsoringControllersAndMethodsExist(): void
    {
        // Ausliefern kann nur noch AttachmentController - siehe DownloadFeatureTest.
        $this->assertFalse(method_exists(\App\Controllers\SponsorshipController::class, 'downloadAttachment'));
    }

    public function testSponsoringRoutesAndTemplatesExist(): void
    {
        $routesContent = file_get_contents(dirname(__DIR__) . '/../src/Routes.php');
        $this->assertIsString($routesContent);
        $this->assertStringContainsString("'/sponsoring'", $routesContent);
        $this->assertStringContainsString("'/sponsors'", $routesContent);
        $this->assertStringContainsString("'/sponsorships'", $routesContent);
        $this->assertStringContainsString("'/contacts'", $routesContent);
        $this->assertStringContainsString("'/contacts/{id:[0-9]+}'", $routesContent);
        $this->assertStringContainsString("SponsoringContactController::class, 'update'", $routesContent);
        $this->assertStringContainsString("'/packages'", $routesContent);

        $this->assertTrue(is_dir(dirname(__DIR__) . '/../templates/sponsoring'));
        $this->assertTrue(is_dir(dirname(__DIR__) . '/../templates/sponsoring/sponsors'));
    }
}
