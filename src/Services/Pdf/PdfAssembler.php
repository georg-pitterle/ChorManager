<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\Services\Grants\Portal\NormalizedImage;

/**
 * Ein PDF aus eigenen Seiten (über die PdfCanvas-Methoden, A4 hoch) und unverändert
 * übernommenen Belegen: fremde PDFs Seite für Seite, Bilder als ganze Seite.
 */
interface PdfAssembler extends PdfCanvas
{
    /**
     * Hängt alle Seiten in Originalgröße und -drehung an und gibt ihre Zahl zurück. Lässt
     * sich die Datei nicht lesen, bleibt das Dokument unverändert.
     *
     * @throws UnreadablePdfException verschlüsselt, beschädigt oder nicht lesbar
     */
    public function appendPdf(string $path): int;

    /** @throws UnreadablePdfException */
    public function countPdfPages(string $path): int;

    /** Eine A4-Hochformat-Seite mit dem Bild, eingepasst mit Rand. */
    public function appendImagePage(NormalizedImage $image): void;

    /** Schreibt das Dokument und gibt die Größe in Bytes zurück. */
    public function writeTo(string $path): int;
}
