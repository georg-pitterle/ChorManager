<?php

declare(strict_types=1);

namespace App\Services\Grants;

/** Die Zuordnung eines Postens zu einer Gruppe ist nicht erlaubt; die Meldung ist für die Maske bestimmt. */
final class GrantItemAssignmentException extends \RuntimeException
{
}
