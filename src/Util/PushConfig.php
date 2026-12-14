<?php

declare(strict_types=1);

namespace App\Util;

/**
 * Die VAPID-Schlüssel, mit denen sich die Installation bei den Push-Diensten
 * der Browserhersteller ausweist.
 *
 * Fehlt einer der drei Werte, gibt es auf dieser Installation kein Push: keine
 * Leiste, keine Spalte im Profil, nichts in der Warteschlange. Ein Paar erzeugt
 * `bin/generate_vapid_keys.php`.
 */
final class PushConfig
{
    public function __construct(
        public readonly string $publicKey,
        public readonly string $privateKey,
        public readonly string $subject
    ) {
    }

    public static function fromEnvironment(): self
    {
        return new self(
            EnvHelper::read('VAPID_PUBLIC_KEY'),
            EnvHelper::read('VAPID_PRIVATE_KEY'),
            EnvHelper::read('VAPID_SUBJECT')
        );
    }

    public function isConfigured(): bool
    {
        return trim($this->publicKey) !== '' && trim($this->privateKey) !== '' && trim($this->subject) !== '';
    }
}
