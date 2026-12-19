<?php

declare(strict_types=1);

namespace App\Services\Grants\Portal;

/** Ein fürs Förderportal aufbereitetes Bild: Temp-JPEG, das der Aufrufer wieder löscht. */
final class NormalizedImage
{
    public function __construct(
        public readonly string $path,
        public readonly int $widthPx,
        public readonly int $heightPx,
        public readonly int $bytes,
    ) {
    }
}
