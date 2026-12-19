<?php

declare(strict_types=1);

namespace App\Services\Pdf;

/** Ein Beleg-PDF lässt sich nicht übernehmen: verschlüsselt, beschädigt oder unbekannter Aufbau. */
final class UnreadablePdfException extends \RuntimeException
{
}
