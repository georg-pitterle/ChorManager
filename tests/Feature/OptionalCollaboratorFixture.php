<?php

declare(strict_types=1);

namespace Tests\Feature;

use Psr\Log\NullLogger;

/**
 * Eine Klasse mit genau dem, was der Baustein prüfbar machen soll: ein
 * Mitarbeiter, der fehlen darf.
 *
 * Steht seit Review-Lauf 120 in einer eigenen Datei, weil phpcs seitdem auch
 * `tests/` prüft und PSR-12 je Datei eine Klasse verlangt. Sie gehört zu
 * BuildsControllersTest und wird sonst nirgends gebraucht.
 */
final class OptionalCollaboratorFixture
{
    public function __construct(public readonly ?NullLogger $collaborator = null)
    {
    }
}
