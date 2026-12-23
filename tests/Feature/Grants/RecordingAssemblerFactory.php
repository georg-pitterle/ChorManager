<?php

declare(strict_types=1);

namespace Tests\Feature\Grants;

use App\Services\Grants\Portal\NormalizedImage;
use App\Services\Pdf\PdfAssembler;
use App\Services\Pdf\PdfAssemblerFactory;
use App\Services\Pdf\TcLibPdfAssembler;

/**
 * Echte Assembler, die mitschreiben: welche Texte gezeichnet wurden und auf welcher Seite
 * jeder Beleg beginnt. Auf Wunsch melden die ersten `$oversizeWrites` Schreibvorgänge eine
 * Größe über dem Portallimit, oder `writeTo` scheitert.
 */
final class RecordingAssemblerFactory implements PdfAssemblerFactory
{
    /** @var list<PdfAssembler> */
    public array $created = [];
    public int $writes = 0;
    /** @var list<int> Teile, die beim jeweiligen Schreibvorgang schon im Arbeitsverzeichnis lagen. */
    public array $partsBeforeWrite = [];

    public function __construct(
        public int $oversizeWrites = 0,
        public bool $failOnWrite = false,
    ) {
    }

    public function create(): PdfAssembler
    {
        $factory = $this;
        $assembler = new class ($factory) implements PdfAssembler {
            /** @var list<string> */
            public array $texts = [];
            /** @var list<array{path: string, firstPage: int, pages: int}> */
            public array $appended = [];
            private TcLibPdfAssembler $inner;

            public function __construct(private readonly RecordingAssemblerFactory $factory)
            {
                $this->inner = new TcLibPdfAssembler();
            }

            public function appendPdf(string $path): int
            {
                $first = $this->inner->pageCount() + 1;
                $pages = $this->inner->appendPdf($path);
                $this->appended[] = ['path' => $path, 'firstPage' => $first, 'pages' => $pages];

                return $pages;
            }

            public function countPdfPages(string $path): int
            {
                return $this->inner->countPdfPages($path);
            }

            public function appendImagePage(NormalizedImage $image): void
            {
                $first = $this->inner->pageCount() + 1;
                $this->inner->appendImagePage($image);
                $this->appended[] = ['path' => $image->path, 'firstPage' => $first, 'pages' => 1];
            }

            public function writeTo(string $path): int
            {
                if ($this->factory->failOnWrite) {
                    throw new \RuntimeException('Schreiben absichtlich gescheitert.');
                }
                $this->factory->partsBeforeWrite[] = \count(glob(\dirname($path) . '/part-*.pdf') ?: []);
                $bytes = $this->inner->writeTo($path);
                $this->factory->writes++;

                return $this->factory->writes <= $this->factory->oversizeWrites ? 11 * 1024 * 1024 : $bytes;
            }

            public function addPage(): void
            {
                $this->inner->addPage();
            }

            public function contentTop(): float
            {
                return $this->inner->contentTop();
            }

            public function contentBottom(): float
            {
                return $this->inner->contentBottom();
            }

            public function contentLeft(): float
            {
                return $this->inner->contentLeft();
            }

            public function contentWidth(): float
            {
                return $this->inner->contentWidth();
            }

            public function stringWidth(string $text, float $fontSize): float
            {
                return $this->inner->stringWidth($text, $fontSize);
            }

            public function text(float $x, float $y, string $text, float $fontSize, string $style = ''): void
            {
                $this->texts[] = $text;
                $this->inner->text($x, $y, $text, $fontSize, $style);
            }

            public function line(float $x1, float $y1, float $x2, float $y2): void
            {
                $this->inner->line($x1, $y1, $x2, $y2);
            }

            public function image(string $imageData, float $x, float $y, float $width, float $height): void
            {
                $this->inner->image($imageData, $x, $y, $width, $height);
            }

            public function pageCount(): int
            {
                return $this->inner->pageCount();
            }

            public function output(): string
            {
                return $this->inner->output();
            }
        };
        $this->created[] = $assembler;

        return $assembler;
    }

    /** Alle Assembler, die tatsächlich geschrieben haben, in der Reihenfolge des letzten Baus. */
    public function lastTexts(): string
    {
        $texts = [];
        foreach ($this->created as $assembler) {
            $texts = [...$texts, ...$assembler->texts];
        }

        return implode("\n", $texts);
    }
}
