<?php

declare(strict_types=1);

namespace App\Services\Grants\Portal;

/**
 * Der Plan des Pakets: welche Dateien entstehen, was in welcher Datei steht, und welche
 * Hinweise es gibt. Die PDF-Teile stehen vor den Office-Belegen; der erste PDF-Teil trägt
 * die Aufstellung.
 */
final class PortalPackagePlan
{
    /**
     * @param list<PortalPlannedFile> $files
     * @param list<PortalHint> $hints
     */
    public function __construct(
        public readonly array $files,
        public readonly array $hints,
    ) {
    }

    public function fileCount(): int
    {
        return \count($this->files);
    }

    public function exceedsFileLimit(): bool
    {
        return $this->fileCount() > PortalLimits::MAX_FILES;
    }

    public function estimatedBytes(): int
    {
        return array_sum(array_map(static fn (PortalPlannedFile $file): int => $file->estimatedBytes, $this->files));
    }

    /** @return list<PortalPlannedFile> */
    public function pdfFiles(): array
    {
        return array_values(array_filter(
            $this->files,
            static fn (PortalPlannedFile $file): bool => $file->kind === PortalPlannedFile::KIND_PDF
        ));
    }
}
