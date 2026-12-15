<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PushQueueEntry;
use App\Models\PushSubscription;
use Carbon\Carbon;

/**
 * Meldet Geräte für Push an und ab.
 *
 * Das Abo folgt der angemeldeten Person: Kommt derselbe Endpoint von einer
 * anderen Person, wandert der Eintrag zu ihr - der Browser kann ohnehin nur
 * ein Abo je Installation haben, und die Nachrichten sollen an die Person
 * gehen, die gerade davor sitzt.
 */
class PushSubscriptionService
{
    /** Ein öffentlicher P-256-Schlüssel, unkomprimiert: 0x04 plus 64 Byte. */
    private const PUBLIC_KEY_BYTES = 65;

    private const AUTH_TOKEN_BYTES = 16;

    private const USER_AGENT_MAX_LENGTH = 255;

    /**
     * Die Push-Dienste der Browserhersteller, an die der Server senden darf
     * (Host oder dessen Endung): Google (Chrome, Edge auf Android, Samsung,
     * Opera, Brave), Apple (Safari, iOS), Mozilla (Firefox), Microsoft (Edge).
     *
     * Den Endpoint liefert der Browser, also letztlich die angemeldete Person.
     * Ohne diese Liste schickte der Versand POST-Anfragen an jede Adresse, die
     * jemand einträgt - auch ins interne Netz (SSRF).
     */
    private const ALLOWED_HOST_SUFFIXES = [
        'fcm.googleapis.com',
        'android.googleapis.com',
        'push.apple.com',
        'push.services.mozilla.com',
        'notify.windows.com',
    ];

    /** SubjectPublicKeyInfo-Kopf für einen unkomprimierten P-256-Punkt (65 Byte). */
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /**
     * @throws \InvalidArgumentException bei ungültigem Endpoint oder Schlüssel
     */
    public function register(
        int $userId,
        string $endpoint,
        string $publicKey,
        string $authToken,
        ?string $userAgent
    ): PushSubscription {
        $endpoint = trim($endpoint);
        if (!str_starts_with($endpoint, 'https://') || filter_var($endpoint, FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException('Push-Endpoint muss eine https-Adresse sein.');
        }

        if (!self::isAllowedHost((string) parse_url($endpoint, PHP_URL_HOST))) {
            throw new \InvalidArgumentException('Push-Endpoint gehört zu keinem bekannten Push-Dienst.');
        }

        if (self::decodedLength($publicKey) !== self::PUBLIC_KEY_BYTES || !self::isPointOnCurve($publicKey)) {
            throw new \InvalidArgumentException('Ungültiger öffentlicher Schlüssel des Geräts.');
        }

        if (self::decodedLength($authToken) !== self::AUTH_TOKEN_BYTES) {
            throw new \InvalidArgumentException('Ungültiges Auth-Geheimnis des Geräts.');
        }

        $agent = $userAgent !== null ? mb_substr(trim($userAgent), 0, self::USER_AGENT_MAX_LENGTH) : null;

        $hash = PushSubscription::hashEndpoint($endpoint);

        // Wechselt das Gerät die Person (geteiltes Gerät, neue Anmeldung), gehen die
        // noch offenen Nachrichten der vorigen nicht mit - sonst erschienen deren
        // Titel und Text auf dem Gerät der nächsten. Zugestelltes bleibt stehen.
        $previous = PushSubscription::query()->where('endpoint_hash', $hash)->first();
        if ($previous !== null && (int) $previous->user_id !== $userId) {
            PushQueueEntry::query()
                ->where('push_subscription_id', $previous->id)
                ->whereIn('status', [
                    PushQueueEntry::STATUS_PENDING,
                    PushQueueEntry::STATUS_FAILED,
                    PushQueueEntry::STATUS_SENDING,
                ])
                ->delete();
        }

        return PushSubscription::updateOrCreate(
            ['endpoint_hash' => $hash],
            [
                'user_id' => $userId,
                'endpoint' => $endpoint,
                'public_key' => $publicKey,
                'auth_token' => $authToken,
                'user_agent' => $agent !== '' ? $agent : null,
                'created_at' => Carbon::now(),
            ]
        );
    }

    /**
     * Löscht das Gerät, aber nur, wenn es dieser Person gehört.
     */
    public function remove(int $userId, string $endpoint): bool
    {
        return PushSubscription::query()
            ->where('endpoint_hash', PushSubscription::hashEndpoint(trim($endpoint)))
            ->where('user_id', $userId)
            ->delete() > 0;
    }

    public function countFor(int $userId): int
    {
        return PushSubscription::query()->where('user_id', $userId)->count();
    }

    public static function isAllowedHost(string $host): bool
    {
        $host = strtolower(rtrim($host, '.'));
        foreach (self::ALLOWED_HOST_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Länge in Byte nach Base64url-Dekodierung; -1, wenn es kein Base64url ist.
     */
    private static function decodedLength(string $value): int
    {
        if (preg_match('/^[A-Za-z0-9_-]+={0,2}$/', $value) !== 1) {
            return -1;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? -1 : strlen($decoded);
    }

    /**
     * Liegt der Geräteschlüssel wirklich auf P-256? 65 beliebige Bytes haben
     * das richtige Format, lassen aber die Verschlüsselung beim Versand
     * scheitern. OpenSSL prüft den Punkt beim Einlesen.
     */
    private static function isPointOnCurve(string $publicKey): bool
    {
        $point = (string) base64_decode(strtr($publicKey, '-_', '+/'), true);
        $der = (string) hex2bin(self::P256_SPKI_PREFIX) . $point;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";

        return openssl_pkey_get_public($pem) !== false;
    }
}
