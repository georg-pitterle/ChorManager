<?php

declare(strict_types=1);

namespace App\Util;

/**
 * Datum oder Uhrzeit eines Termins sind unbrauchbar. Die Nachricht ist der
 * deutsche Text, den das Formular anzeigt.
 */
final class InvalidEventTimeException extends \InvalidArgumentException
{
}
