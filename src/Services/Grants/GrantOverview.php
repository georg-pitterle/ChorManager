<?php

declare(strict_types=1);

namespace App\Services\Grants;

use App\Models\Finance;

/**
 * Ergebnis der Förderübersicht für laufende Kosten.
 *
 * `total` ist die Summe der angerechneten Beträge der Postenzeilen. Die beiden
 * Hinweislisten (ohne Posten, nicht eindeutig) stehen in keiner Zeile und nicht in `total`.
 */
final class GrantOverview
{
    /**
     * @param list<GrantOverviewRow> $rows
     * @param list<Finance> $withoutItem
     * @param list<Finance> $ambiguous
     */
    public function __construct(
        public readonly array $rows,
        public readonly string $total,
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
