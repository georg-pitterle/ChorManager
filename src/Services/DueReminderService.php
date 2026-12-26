<?php

declare(strict_types=1);

namespace App\Services;

/** Ein Dienst, der fällige Erinnerungen einreiht; siehe OpportunisticReminderMiddleware. */
interface DueReminderService
{
    /** @return int Anzahl der eingereihten Erinnerungen */
    public function processDue(string $baseUrl): int;
}
