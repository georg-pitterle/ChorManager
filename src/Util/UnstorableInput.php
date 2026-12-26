<?php

declare(strict_types=1);

namespace App\Util;

use Illuminate\Database\QueryException;

/**
 * Hat die Datenbank einen Wert abgewiesen, weil er nicht in die Spalte passt?
 *
 * Zu langer Text, eine Zahl außerhalb des Bereichs, kaputte Zeichen: Das hat die
 * anfragende Person geschickt, es ist kein Fehler des Betriebs. Die Formulare begrenzen
 * die üblichen Felder schon im Browser; hier landet, was daran vorbeikommt.
 */
final class UnstorableInput
{
    public const MESSAGE = 'Eine Angabe ist zu lang oder ungültig und konnte nicht gespeichert werden.';

    /** Fehlernummern von MySQL: Zahl außerhalb des Bereichs, falscher Wert, Text zu lang. */
    private const DRIVER_CODES = [1264, 1366, 1406];

    public static function matches(QueryException $exception): bool
    {
        return in_array((int) ($exception->errorInfo[1] ?? 0), self::DRIVER_CODES, true);
    }
}
