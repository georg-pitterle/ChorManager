<?php

declare(strict_types=1);

namespace App\Services\Grants;

/** Ein Posten, der in einer Buchung, Gruppe oder einem Kostenplan steckt, kann nicht gelöscht werden. */
final class GrantItemInUseException extends \RuntimeException
{
}
