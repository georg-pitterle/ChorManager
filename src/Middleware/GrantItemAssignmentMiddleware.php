<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Policies\GrantPolicy;
use App\Util\LoginRedirect;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Response as SlimResponse;

/**
 * Wer den Posten für Förderungen an Buchungen setzen darf (GrantPolicy::canAssignItem).
 *
 * Eine eigene Middleware statt eines Gates der RoleMiddleware: Dort genügt je Gate
 * eines der Rechte, hier braucht es entweder `can_manage_finances` oder
 * `can_read_finances` **und** `can_manage_grants`.
 */
final class GrantItemAssignmentMiddleware implements MiddlewareInterface
{
    private const MESSAGE = 'Zugriff verweigert: Sie dürfen den Posten für Förderungen nicht setzen.';

    private LoggerInterface $logger;

    public function __construct(?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? new NullLogger();
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        if (!isset($_SESSION['user_id'])) {
            return LoginRedirect::respond($request);
        }

        // Die Sitzung erst hier lesen: Beim Registrieren der Route gibt es noch keine.
        if ((new GrantPolicy($_SESSION))->canAssignItem()) {
            return $handler->handle($request);
        }

        $this->logger->info('Access denied.', [
            'event' => 'authz.denied',
            'permission' => 'can_manage_grants',
        ]);

        $response = new SlimResponse();
        $response->getBody()->write(self::MESSAGE);

        return $response
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withStatus(403);
    }
}
