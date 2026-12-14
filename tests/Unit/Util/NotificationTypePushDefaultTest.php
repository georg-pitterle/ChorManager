<?php

declare(strict_types=1);

namespace Tests\Unit\Util;

use App\Util\NotificationChannel;
use App\Util\NotificationType;
use PHPUnit\Framework\TestCase;

/**
 * Push ist standardmäßig nur dort an, wo eine Meldung aufs Handy den Aufwand
 * rechtfertigt: Umfragen, Termine, Sponsoring. Aufgaben und Projekte kommen
 * per Push nur, wer es selbst einschaltet - sonst wird Push zur zweiten
 * Mailflut, die man ignoriert.
 */
final class NotificationTypePushDefaultTest extends TestCase
{
    public function testPushDefaultsOnForPollsEventsAndSponsoring(): void
    {
        self::assertTrue(NotificationType::defaultEnabled(NotificationType::POLL_CLOSING_SOON, NotificationChannel::PUSH));
        self::assertTrue(NotificationType::defaultEnabled(NotificationType::EVENT_CANCELLED, NotificationChannel::PUSH));
        self::assertTrue(
            NotificationType::defaultEnabled(NotificationType::SPONSORING_FOLLOW_UP_DUE, NotificationChannel::PUSH)
        );
    }

    public function testPushDefaultsOffForTasksAndProjects(): void
    {
        self::assertFalse(NotificationType::defaultEnabled(NotificationType::TASK_ASSIGNED, NotificationChannel::PUSH));
        self::assertFalse(NotificationType::defaultEnabled(NotificationType::PROJECT_MEMBER_ADDED, NotificationChannel::PUSH));
    }

    public function testMailAndInAppKeepTypeDefault(): void
    {
        self::assertTrue(NotificationType::defaultEnabled(NotificationType::TASK_ASSIGNED, NotificationChannel::MAIL));
        self::assertTrue(NotificationType::defaultEnabled(NotificationType::TASK_ASSIGNED, NotificationChannel::IN_APP));
    }
}
