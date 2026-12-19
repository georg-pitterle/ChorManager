<?php

declare(strict_types=1);

namespace App\Services\Grants;

use App\Models\GrantItem;

/**
 * Ergebnis der Posten-Auflösung einer Buchung.
 *
 * `state`: `own` (Posten an der Buchung), `group` (genau ein Posten über die
 * Gruppen), `none` (keine Gruppe mit Posten), `ambiguous` (mehrere verschiedene
 * Posten über die Gruppen). `item` ist nur bei `own` und `group` gesetzt.
 */
final class ResolvedGrantItem
{
    public const STATE_OWN = 'own';
    public const STATE_GROUP = 'group';
    public const STATE_NONE = 'none';
    public const STATE_AMBIGUOUS = 'ambiguous';

    /**
     * @param list<int> $projectIds IDs der Förderprojekte, die die Gruppen der Buchung tragen (aufsteigend, eindeutig)
     */
    public function __construct(
        public readonly string $state,
        public readonly ?GrantItem $item,
        public readonly array $projectIds,
    ) {
    }
}
