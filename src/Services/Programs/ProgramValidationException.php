<?php

declare(strict_types=1);

namespace App\Services\Programs;

use RuntimeException;

/**
 * Eine Eingabe zum Konzertprogramm wurde abgewiesen. Die Meldung ist deutsch
 * und geht so, wie sie ist, als Rückmeldung an die Person.
 */
final class ProgramValidationException extends RuntimeException
{
}
