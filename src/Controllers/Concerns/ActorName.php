<?php

declare(strict_types=1);

namespace App\Controllers\Concerns;

use App\Models\User;

/**
 * Der angezeigte Name der handelnden Person - für die Zeile in der Glocke und
 * für den Verlaufseintrag.
 *
 * Warum hier: Dieselben acht Zeilen standen wortgleich in EventController und
 * TaskController (Antwort C aus Review-Lauf 98). Beide schreiben denselben
 * Glocken-Text "<Name>: <Inhalt>", und beide müssen dafür mit einer fehlenden
 * oder gelöschten Person umgehen können - dass das an zwei Stellen gleich
 * gelöst ist, war Zufall und kein Zustand.
 *
 * Erwartet von der benutzenden Klasse: `$this->nameFormatter`
 * (App\Services\NameFormatterService).
 */
trait ActorName
{
    /**
     * Null, wenn niemand handelt (Hintergrundlauf) oder die Person nicht mehr
     * da ist: Die Glocke nennt dann nur den Inhalt.
     */
    private function actorName(int $actorId): ?string
    {
        if ($actorId <= 0) {
            return null;
        }

        $actor = User::find($actorId);

        return $actor === null ? null : $this->nameFormatter->formatPerson($actor);
    }
}
