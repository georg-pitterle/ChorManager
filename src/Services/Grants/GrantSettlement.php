<?php

declare(strict_types=1);

namespace App\Services\Grants;

use App\Models\Finance;

/**
 * Abrechnung eines Förderprojekts. Die Hinweislisten (ohne Posten, nicht eindeutig) stehen in
 * keiner Zeile und nicht in `actualTotal`; die Eigenschaften heißen wie in {@see GrantOverview},
 * damit dieselbe Hinweisvorlage beide darstellt.
 */
final class GrantSettlement
{
    /**
     * @param list<GrantSettlementRow> $rows
     * @param list<Finance> $withoutItem
     * @param list<Finance> $ambiguous
     */
    public function __construct(
        public readonly array $rows,
        public readonly string $plannedTotal,
        public readonly string $actualTotal,
        public readonly array $withoutItem,
        public readonly string $withoutItemTotal,
        public readonly array $ambiguous,
        public readonly string $ambiguousTotal,
    ) {
    }

    /**
     * IDs aller Buchungen, die in einer Postenzeile stehen (nicht die aus den Hinweisen).
     *
     * @return list<int>
     */
    public function financeIds(): array
    {
        $ids = [];
        foreach ($this->rows as $row) {
            foreach ($row->finances as $finance) {
                $ids[] = (int) $finance->id;
            }
        }

        return $ids;
    }
}
