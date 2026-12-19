<?php

declare(strict_types=1);

namespace App\Services\Grants;

use App\Models\Finance;
use App\Models\GrantItem;

/** Eine Zeile der Projektabrechnung: Plan und tatsächliche Ausgaben eines Postens. */
final class GrantSettlementRow
{
    /**
     * @param list<Finance> $finances
     */
    public function __construct(
        public readonly GrantItem $item,
        public readonly string $planned,
        public readonly string $actual,
        public readonly int $invoiceCount,
        public readonly array $finances,
    ) {
    }
}
