<?php

declare(strict_types=1);

namespace App\Services\Programs;

use RuntimeException;
use Throwable;

/**
 * Eine Eingabe zum Konzertprogramm wurde abgewiesen. Die Meldung ist deutsch
 * und geht so, wie sie ist, als Rückmeldung an die Person.
 *
 * Das Feld nennt den Namen des Formularfelds (title, duration, song_id, type),
 * damit der Planer den Fehler genau dort anzeigt, wo getippt wurde, statt die
 * Eingabe zu verwerfen.
 */
final class ProgramValidationException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly ?string $field = null,
        int $code = 0,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function field(): ?string
    {
        return $this->field;
    }
}
