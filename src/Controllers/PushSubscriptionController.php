<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\NotificationService;
use App\Services\PushSubscriptionService;
use App\Util\InputValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * An- und Abmelden eines Geräts für Push, aufgerufen aus
 * `public/js/push-subscription.js` (Leiste, Profil, Abgleich, Logout).
 *
 * Der Body kommt als Formular (`endpoint`, `p256dh`, `auth`), wie bei den
 * übrigen fetch-Aufrufen der Anwendung; das CSRF-Token steht im Kopf.
 */
class PushSubscriptionController
{
    public function __construct(
        private readonly PushSubscriptionService $subscriptions,
        private readonly NotificationService $notifications,
        private readonly LoggerInterface $logger
    ) {
    }

    public function store(Request $request, Response $response): Response
    {
        if (!$this->notifications->isPushAvailable()) {
            return $this->json($response, ['ok' => false], 404);
        }

        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $data = (array) $request->getParsedBody();

        try {
            $this->subscriptions->register(
                $userId,
                InputValidator::asString($data['endpoint'] ?? null),
                InputValidator::asString($data['p256dh'] ?? null),
                InputValidator::asString($data['auth'] ?? null),
                $request->getHeaderLine('User-Agent')
            );
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('Push subscription rejected.', [
                'event' => 'push.subscription.rejected',
                'user_id' => $userId,
                'reason' => $e->getMessage(),
            ]);

            return $this->json($response, ['ok' => false], 422);
        }

        return $this->json($response, ['ok' => true, 'devices' => $this->subscriptions->countFor($userId)]);
    }

    public function delete(Request $request, Response $response): Response
    {
        if (!$this->notifications->isPushAvailable()) {
            return $this->json($response, ['ok' => false], 404);
        }

        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $data = (array) $request->getParsedBody();

        $this->subscriptions->remove($userId, InputValidator::asString($data['endpoint'] ?? null));

        return $this->json($response, ['ok' => true, 'devices' => $this->subscriptions->countFor($userId)]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(Response $response, array $data, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }
}
