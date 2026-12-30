<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CalendarSubscriptionToken;
use Illuminate\Database\Eloquent\Builder;

/**
 * Verwaltet die persönlichen Kalender-Abos.
 *
 * Der Token ist ein Bearer-Token: Wer ihn hat, sieht ohne Anmeldung die
 * Terminliste des Mitglieds. Gespeichert wird deshalb nur sein SHA-256-Hash
 * (Migration 20260825120300); der Klartext verlässt diese Klasse genau einmal,
 * beim Erzeugen. Seit 20260901122000 gilt das ausnahmslos - die Altbestände sind
 * in ihren Hash überführt, die Klartext-Spalte ist weg. Eine einmal angezeigte
 * Adresse lässt sich deshalb nicht wieder hervorholen, nur neu erzeugen.
 *
 * Die Bauart des Tokens, das Hashen und das Erneuern stehen seit Review-Lauf 120
 * in PersonalAccessTokenService - dieselbe Regel trug der Noten-Ordner bis dahin
 * ein zweites Mal.
 *
 * @extends PersonalAccessTokenService<CalendarSubscriptionToken>
 */
class CalendarSubscriptionService extends PersonalAccessTokenService
{
    public function findByToken(string $token): ?CalendarSubscriptionToken
    {
        return $this->rowForToken($token);
    }

    /** @return Builder<CalendarSubscriptionToken> */
    protected function query(): Builder
    {
        return CalendarSubscriptionToken::query();
    }
}
