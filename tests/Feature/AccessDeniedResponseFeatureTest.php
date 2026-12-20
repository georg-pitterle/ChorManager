<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\GrantItemAssignmentMiddleware;
use App\Middleware\RoleMiddleware;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Beide Rechte-Wächter weisen gleich ab.
 *
 * Die RoleMiddleware steht an 21 Routen, die GrantItemAssignmentMiddleware an
 * einer - und beide schrieben ihre Abweisung selbst: Statuscode, Rumpf,
 * Inhaltstyp und die eine Protokollzeile. Die zweite Abschrift ließ dabei die
 * JSON-Form weg. Heute fällt das niemandem auf, weil hinter ihr ein klassisch
 * abgeschicktes Formular hängt; die nächste per `fetch` aufgerufene Route dort
 * bekäme aber text/plain, und die Oberfläche zeigte statt des Grundes ein
 * pauschales "Speichern fehlgeschlagen" (genau der Befund, der die JSON-Form in
 * der RoleMiddleware überhaupt nötig machte).
 *
 * Geprüft wird deshalb nicht die Hilfsklasse, sondern dass beide Wächter
 * dasselbe antworten.
 */
final class AccessDeniedResponseFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = ['user_id' => 7];
    }

    protected function tearDown(): void
    {
        RoleMiddleware::setDefaultLogger(null);
        $_SESSION = [];
    }

    /**
     * @return array<string, array{0: callable(Logger): MiddlewareInterface, 1: string}>
     */
    public static function guards(): array
    {
        return [
            'RoleMiddleware' => [
                static fn (Logger $logger): MiddlewareInterface => new RoleMiddleware(
                    gates: ['requiresFinanceManagement'],
                    logger: $logger
                ),
                'can_manage_finances',
            ],
            'GrantItemAssignmentMiddleware' => [
                static fn (Logger $logger): MiddlewareInterface => new GrantItemAssignmentMiddleware($logger),
                'can_manage_grants',
            ],
        ];
    }

    /**
     * @param callable(Logger): MiddlewareInterface $build
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('guards')]
    public function testEachGuardAnswersAFetchCallWithJson(callable $build, string $permission): void
    {
        $response = $build(new Logger('test'))->process(
            (new ServerRequestFactory())
                ->createServerRequest('POST', '/finances/bulk-grant-item')
                ->withHeader('Accept', 'application/json'),
            self::passThrough()
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));

        $payload = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($payload);
        // `error` liest newsletters.js, `message` liest users.js - beide tragen denselben Text.
        $this->assertArrayHasKey('error', $payload);
        $this->assertArrayHasKey('message', $payload);
        $this->assertSame($payload['error'], $payload['message']);
        $this->assertStringStartsWith('Zugriff verweigert:', (string) $payload['error']);
    }

    /**
     * @param callable(Logger): MiddlewareInterface $build
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('guards')]
    public function testEachGuardAnswersABrowserWithPlainTextAndCharset(callable $build, string $permission): void
    {
        $response = $build(new Logger('test'))->process(
            (new ServerRequestFactory())->createServerRequest('POST', '/finances/bulk-grant-item'),
            self::passThrough()
        );

        $this->assertSame(403, $response->getStatusCode());
        // Ohne Zeichensatzangabe zeigt der Browser die Umlaute der Meldung als Ersatzzeichen an.
        $this->assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertStringStartsWith('Zugriff verweigert:', (string) $response->getBody());
    }

    /**
     * @param callable(Logger): MiddlewareInterface $build
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('guards')]
    public function testEachGuardLogsExactlyOneDenialWithThePermission(callable $build, string $permission): void
    {
        $handler = new TestHandler();
        $logger = new Logger('test', [$handler]);

        $build($logger)->process(
            (new ServerRequestFactory())->createServerRequest('POST', '/finances/bulk-grant-item'),
            self::passThrough()
        );

        $records = $handler->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('authz.denied', $records[0]['context']['event'] ?? null);
        $this->assertSame($permission, $records[0]['context']['permission'] ?? null);
    }

    private static function passThrough(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
    }
}
