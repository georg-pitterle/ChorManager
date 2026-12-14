<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Models\PushQueueEntry;
use App\Services\PushSubscriptionService;
use App\Util\PushConfig;
use GuzzleHttp\Client;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;

/**
 * Zustellung über `minishlink/web-push`: verschlüsselt den Inhalt für das
 * Gerät (RFC 8291) und weist sich mit den VAPID-Schlüsseln der Installation
 * beim Push-Dienst aus.
 */
final class WebPushSender implements PushSender
{
    /** Ein Termin von gestern hilft niemandem mehr. */
    private const TTL_SECONDS = 86400;

    /** Ein hängender Push-Dienst darf den Worker nicht aufhalten. */
    private const TIMEOUT_SECONDS = 10;

    /** Höchstlänge eines Topic-Headers laut RFC 8030. */
    private const TOPIC_LENGTH = 32;

    /**
     * @param ClientInterface|null $http nur für Tests; sonst ein Guzzle-Client
     *        ohne Weiterleitungen und mit kurzem Timeout
     */
    public function __construct(
        private readonly PushConfig $config,
        private readonly ?ClientInterface $http = null
    ) {
    }

    public function send(array $entries): array
    {
        $webPush = new WebPush([
            'VAPID' => [
                'subject' => $this->config->subject,
                'publicKey' => $this->config->publicKey,
                'privateKey' => $this->config->privateKey,
            ],
        ], ['TTL' => self::TTL_SECONDS, 'urgency' => 'normal'], $this->http ?? new Client([
            'timeout' => self::TIMEOUT_SECONDS,
            'connect_timeout' => self::TIMEOUT_SECONDS,
            // Keine Weiterleitung: Sonst führte ein erlaubter Host den Versand
            // an eine Adresse, die die Liste nie gesehen hat.
            'allow_redirects' => false,
            'http_errors' => false,
        ]));

        $results = [];

        foreach ($entries as $entry) {
            $subscription = $entry->subscription;
            // Zweite Prüfung beim Versand: Eine Zeile, die an der Anmeldung
            // vorbei in die Tabelle kam, bekommt trotzdem keine Anfrage.
            $host = $subscription !== null ? (string) parse_url($subscription->endpoint, PHP_URL_HOST) : '';
            if ($subscription === null || !PushSubscriptionService::isAllowedHost($host)) {
                $results[(int) $entry->id] = new PushSendResult(false, true, 'endpoint not allowed');
                continue;
            }

            // Jedes Gerät einzeln: Die Bibliothek verschlüsselt erst beim Senden,
            // und ein kaputter Geräteschlüssel wirft dabei eine Ausnahme. Im
            // gemeinsamen flush() risse sie alle übrigen Geräte des Laufs mit.
            // Als "verschwunden" gilt das Gerät dabei nicht - dieselbe Ausnahme
            // kommt auch von falschen VAPID-Schlüsseln, und dann wären sonst
            // alle Geräte gelöscht.
            try {
                $report = $webPush->sendOneNotification(
                    new Subscription($subscription->endpoint, $subscription->public_key, $subscription->auth_token, 'aes128gcm'),
                    (string) json_encode($entry->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ['topic' => self::topic((string) ($entry->payload['tag'] ?? ''))]
                );
            } catch (\Throwable $e) {
                $results[(int) $entry->id] = new PushSendResult(false, false, mb_substr($e->getMessage(), 0, 500));
                continue;
            }

            $results[(int) $entry->id] = $report->isSuccess()
                ? new PushSendResult(true, false)
                : new PushSendResult(false, $report->isSubscriptionExpired(), mb_substr($report->getReason(), 0, 500));
        }

        return $results;
    }

    /**
     * Der Topic-Header erlaubt nur Base64url und höchstens 32 Zeichen; der Tag
     * wird deshalb gehasht. Gleicher Tag, gleiches Topic: Der Push-Dienst
     * ersetzt eine noch nicht zugestellte ältere Nachricht.
     */
    private static function topic(string $tag): string
    {
        $hash = rtrim(strtr(base64_encode(hash('sha256', $tag, true)), '+/', '-_'), '=');

        return substr($hash, 0, self::TOPIC_LENGTH);
    }
}
