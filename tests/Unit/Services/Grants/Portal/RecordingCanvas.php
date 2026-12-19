<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Grants\Portal;

use App\Services\Pdf\PdfCanvas;

/** Merkt sich die Texte je Seite; Maße wie A4 hoch mit 40 pt Rand. */
final class RecordingCanvas implements PdfCanvas
{
    /** @var list<list<string>> */
    public array $pages = [];

    public function addPage(): void
    {
        $this->pages[] = [];
    }

    public function contentTop(): float
    {
        return 40.0;
    }

    public function contentBottom(): float
    {
        return 777.89;
    }

    public function contentLeft(): float
    {
        return 40.0;
    }

    public function contentWidth(): float
    {
        return 515.28;
    }

    public function stringWidth(string $text, float $fontSize): float
    {
        return mb_strlen($text) * $fontSize * 0.5;
    }

    public function text(float $x, float $y, string $text, float $fontSize, string $style = ''): void
    {
        \assert($this->pages !== [], 'text() vor addPage()');
        \assert($y >= $this->contentTop() - 0.01 && $y <= $this->contentBottom() + 24.0, 'Text außerhalb der Seite: ' . $text);
        $this->pages[\count($this->pages) - 1][] = $text;
    }

    public function line(float $x1, float $y1, float $x2, float $y2): void
    {
    }

    public function image(string $imageData, float $x, float $y, float $width, float $height): void
    {
    }

    public function pageCount(): int
    {
        return \count($this->pages);
    }

    public function output(): string
    {
        return '';
    }

    public function allText(): string
    {
        return implode("\n", array_merge(...$this->pages));
    }
}
