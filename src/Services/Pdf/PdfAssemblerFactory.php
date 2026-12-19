<?php

declare(strict_types=1);

namespace App\Services\Pdf;

/** Ein frisches Dokument je Datei des Pakets: ein Assembler lässt sich nicht zurücksetzen. */
interface PdfAssemblerFactory
{
    public function create(): PdfAssembler;
}
