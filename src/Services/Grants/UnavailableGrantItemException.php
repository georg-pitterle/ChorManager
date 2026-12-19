<?php

declare(strict_types=1);

namespace App\Services\Grants;

/**
 * Der Posten für eine Buchung ist unbekannt oder ausgeblendet; die Meldung ist für
 * die Maske bestimmt. Eigene Klasse, damit der Aufrufer genau diesen Fall abfängt
 * und nicht jede andere InvalidArgumentException mit ihrer Meldung zeigt.
 */
final class UnavailableGrantItemException extends \InvalidArgumentException
{
}
