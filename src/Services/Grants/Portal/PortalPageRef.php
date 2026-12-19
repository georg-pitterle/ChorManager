<?php

declare(strict_types=1);

namespace App\Services\Grants\Portal;

/** Wo die Seiten einer Buchung im Paket liegen: Teil (Datei) und Seiten darin. */
final class PortalPageRef
{
    public function __construct(
        public readonly int $fileNumber,
        public readonly int $firstPage,
        public readonly int $lastPage,
        public readonly int $fileCount,
    ) {
    }

    /** „S. 3–4“, bei mehreren Teilen „Teil 2, S. 3–4“. */
    public function label(): string
    {
        $pages = $this->firstPage === $this->lastPage
            ? 'S. ' . $this->firstPage
            : 'S. ' . $this->firstPage . '–' . $this->lastPage;

        return $this->fileCount > 1 ? 'Teil ' . $this->fileNumber . ', ' . $pages : $pages;
    }
}
