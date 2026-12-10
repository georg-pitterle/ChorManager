<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Models\AppSetting;

/**
 * Die Erinnerung an fällige Aufgaben und Sponsoring-Wiedervorlagen.
 *
 * Der ganze Ablauf - Wartezeit, Betriebsart, träge aufgelöster Dienst,
 * Fehlerbehandlung - steht in `OpportunisticReminderMiddleware`. Welche Anlässe
 * tatsächlich versendet werden, entscheidet weiterhin
 * `NotificationService::isAvailable()` je Anlass anhand seines Moduls.
 */
class NotificationReminderMiddleware extends OpportunisticReminderMiddleware
{
    protected function markerKey(): string
    {
        return AppSetting::KEY_NOTIFICATION_REMINDER_LAST_CHECK_AT;
    }

    protected function eventPrefix(): string
    {
        return 'notification_reminder.opportunistic';
    }
}
