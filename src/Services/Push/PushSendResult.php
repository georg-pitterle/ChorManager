<?php

declare(strict_types=1);

namespace App\Services\Push;

/**
 * Ergebnis einer Zustellung. `subscriptionGone` heißt: Der Push-Dienst kennt
 * das Gerät nicht mehr (HTTP 404/410) - es wird gelöscht, statt es weiter zu
 * versuchen.
 */
final class PushSendResult
{
    public function __construct(
        public readonly bool $success,
        public readonly bool $subscriptionGone,
        public readonly ?string $error = null
    ) {
    }
}
