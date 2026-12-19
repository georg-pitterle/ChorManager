<?php

declare(strict_types=1);

namespace App\Services\Grants;

use App\Models\Finance;
use App\Models\GrantItem;

/**
 * Eine Postenzeile der Förderübersicht. Beträge sind Dezimal-Strings mit zwei Nachkommastellen.
 */
final class GrantOverviewRow
{
    /**
     * @param list<Finance> $finances
     */
    public function __construct(
        public readonly GrantItem $item,
        public readonly string $gross,
        public readonly int $sharePercent,
        public readonly string $credited,
        public readonly array $finances,
    ) {
    }
}
