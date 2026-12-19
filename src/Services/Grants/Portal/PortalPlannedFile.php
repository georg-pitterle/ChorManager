<?php

declare(strict_types=1);

namespace App\Services\Grants\Portal;

use App\Models\Attachment;
use App\Models\Finance;

/**
 * Eine Datei des Pakets: ein Teil des Sammel-PDF (`pdf`) oder ein Office-Beleg, der
 * unverändert als eigene Datei mitgeht (`office`).
 */
final class PortalPlannedFile
{
    public const KIND_PDF = 'pdf';
    public const KIND_OFFICE = 'office';

    /** @param list<PortalBooking> $bookings nur bei `pdf` */
    public function __construct(
        public readonly string $kind,
        public readonly array $bookings,
        public readonly ?Finance $finance,
        public readonly ?Attachment $attachment,
        public readonly int $estimatedBytes,
        public readonly bool $oversize,
    ) {
    }

    /** @param list<PortalBooking> $bookings */
    public static function pdf(array $bookings, int $estimatedBytes, bool $oversize): self
    {
        return new self(self::KIND_PDF, $bookings, null, null, $estimatedBytes, $oversize);
    }

    public static function office(Finance $finance, Attachment $attachment): self
    {
        return new self(self::KIND_OFFICE, [], $finance, $attachment, (int) $attachment->file_size, false);
    }
}
