<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Die Glocke braucht Seed-Daten: eigene Einträge, ihre Tabelle im Bericht und
 * in der Liste der vor dem Seeden geleerten Tabellen, und Einstellungen auch für
 * den Kanal der Glocke.
 *
 * Wie DevSeedBackupCoverageFeatureTest eine Prüfung am Quelltext - ein echter
 * Seed-Lauf ist für die Suite zu schwer und wird vor dem Abschluss von Hand
 * ausgeführt.
 */
final class DevSeedNotificationCoverageFeatureTest extends TestCase
{
    public function testTheSeedCoversTheBell(): void
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/src/Services/DevSeedService.php');

        $this->assertIsString($content);
        $this->assertStringContainsString("'user_notifications' => 0,", $content);
        $this->assertStringContainsString('function seedUserNotifications', $content);
        $this->assertStringContainsString('$this->seedUserNotifications(', $content);
        $this->assertStringContainsString('NotificationChannel::IN_APP', $content);
        // Dass der Reset die Tabelle leert, prüft DevSeedResetCoverageFeatureTest für alle Tabellen.
    }

    /**
     * Push braucht angemeldete Geräte, eine Warteschlange in allen Endzuständen
     * und abweichende Push-Einstellungen - sonst sieht man in der Entwicklung
     * weder das Profil mit Geräten noch einen Fehlversuch.
     */
    public function testTheSeedCoversPush(): void
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/src/Services/DevSeedService.php');

        $this->assertIsString($content);
        $this->assertStringContainsString("'push_subscriptions' => 0,", $content);
        $this->assertStringContainsString("'push_queue' => 0,", $content);
        $this->assertStringContainsString('function seedPushDevices', $content);
        $this->assertStringContainsString('$this->seedPushDevices(', $content);
        $this->assertStringContainsString('NotificationChannel::PUSH', $content);
        $this->assertStringContainsString('PushQueueEntry::STATUS_DEAD', $content);
        $this->assertStringContainsString('NotificationType::EVENT_REGISTRATION_DUE', $content);
    }
}
