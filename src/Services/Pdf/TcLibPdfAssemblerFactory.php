<?php

declare(strict_types=1);

namespace App\Services\Pdf;

final class TcLibPdfAssemblerFactory implements PdfAssemblerFactory
{
    public function create(): PdfAssembler
    {
        return new TcLibPdfAssembler();
    }
}
