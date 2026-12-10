<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Models\AppSetting;

/**
 * Die Erinnerung an offene Terminanmeldungen.
 *
 * Der ganze Ablauf - Wartezeit, Betriebsart, träge aufgelöster Dienst,
 * Fehlerbehandlung - steht in `OpportunisticReminderMiddleware`.
 */
class RegistrationReminderMiddleware extends OpportunisticReminderMiddleware
{
    protected function markerKey(): string
    {
        return AppSetting::KEY_REGISTRATION_REMINDER_LAST_CHECK_AT;
    }

    protected function eventPrefix(): string
    {
        return 'registration_reminder.opportunistic';
    }
}
