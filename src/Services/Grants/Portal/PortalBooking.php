<?php

declare(strict_types=1);

namespace App\Services\Grants\Portal;

use App\Models\Attachment;
use App\Models\Finance;
use App\Models\GrantItem;

/** Eine Buchung im Sammel-PDF: ihre PDF- und Bildanhänge bleiben zusammen in einer Datei. */
final class PortalBooking
{
    /** @param list<Attachment> $parts PDF- und Bildanhänge in Hochlade-Reihenfolge */
    public function __construct(
        public readonly GrantItem $item,
        public readonly Finance $finance,
        public readonly array $parts,
        public readonly int $estimatedBytes,
    ) {
    }
}
