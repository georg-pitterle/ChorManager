<?php

declare(strict_types=1);

namespace App\Util;

/**
 * Die Wege, auf denen eine Benachrichtigung ankommt.
 *
 * Jeder Anlass aus `NotificationType` geht über alle Kanäle; abbestellen
 * lässt sich jeder Kanal für sich. Push gibt es nur, wenn die Installation
 * VAPID-Schlüssel hat (`PushConfig`).
 */
final class NotificationChannel
{
    public const MAIL = 'mail';
    public const IN_APP = 'in_app';
    public const PUSH = 'push';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::MAIL, self::IN_APP, self::PUSH];
    }
}
