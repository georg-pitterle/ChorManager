<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Pdf;

use App\Services\Grants\Portal\NormalizedImage;
use App\Services\Pdf\TcLibPdfAssembler;
use App\Services\Pdf\UnreadablePdfException;
use PHPUnit\Framework\TestCase;

/**
 * Der Assembler fügt fremde PDFs seitenweise und unverändert in ein neues PDF ein.
 * Fixtures und wie sie entstanden sind: tests/Fixtures/pdf/README.md.
 */
final class TcLibPdfAssemblerTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../../Fixtures/pdf/';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
    }

    public function testAppendsAllPagesOfAPlainPdf(): void
    {
        $assembler = new TcLibPdfAssembler();

        self::assertSame(2, $assembler->appendPdf(self::FIXTURES . 'plain.pdf'));
        self::assertSame(2, $assembler->pageCount());

        $written = $this->write($assembler);
        self::assertSame(2, (new TcLibPdfAssembler())->countPdfPages($written));
    }

    public function testKeepsRotationOfImportedPages(): void
    {
        $assembler = new TcLibPdfAssembler();
        $assembler->appendPdf(self::FIXTURES . 'rotated.pdf');

        // Hochformat 595 x 842 mit /Rotate 90 erscheint im Betrachter quer.
        [$width, $height] = self::mediaBoxes($this->write($assembler))[0];
        self::assertGreaterThan($height, $width);
    }

    public function testReadsPdfWithObjectStreams(): void
    {
        $assembler = new TcLibPdfAssembler();

        self::assertSame(2, $assembler->appendPdf(self::FIXTURES . 'objstream.pdf'));
    }

    public function testEncryptedAndBrokenPdfThrowUnreadableAndLeaveTheAssemblerUsable(): void
    {
        $assembler = new TcLibPdfAssembler();

        foreach (['encrypted.pdf', 'broken.pdf'] as $file) {
            try {
                $assembler->appendPdf(self::FIXTURES . $file);
                self::fail($file . ' hätte abgelehnt werden müssen.');
            } catch (UnreadablePdfException) {
                self::assertSame(0, $assembler->pageCount(), $file . ' darf keine Seite hinterlassen.');
            }
        }

        self::assertSame(2, $assembler->appendPdf(self::FIXTURES . 'plain.pdf'));
        self::assertSame(2, (new TcLibPdfAssembler())->countPdfPages($this->write($assembler)));
    }

    public function testCountingAnUnreadablePdfThrowsUnreadable(): void
    {
        $this->expectException(UnreadablePdfException::class);

        (new TcLibPdfAssembler())->countPdfPages(self::FIXTURES . 'encrypted.pdf');
    }

    /**
     * Der Seitenbaum lässt sich lesen, die Seite selbst nicht übernehmen. Wer nur zählt,
     * hält die Datei für gut, und erst das Zusammenfügen scheitert.
     */
    public function testCountingRejectsAPdfWhosePagesCannotBeImported(): void
    {
        $this->expectException(UnreadablePdfException::class);

        (new TcLibPdfAssembler())->countPdfPages(self::FIXTURES . 'no-mediabox.pdf');
    }

    public function testSummaryPagesArePortraitA4(): void
    {
        $assembler = new TcLibPdfAssembler();
        $assembler->addPage();
        $assembler->text($assembler->contentLeft(), $assembler->contentTop(), 'Aufstellung', 12);

        [$width, $height] = self::mediaBoxes($this->write($assembler))[0];
        self::assertEqualsWithDelta(595.28, $width, 0.5);
        self::assertEqualsWithDelta(841.89, $height, 0.5);
    }

    public function testImagePageIsPortraitA4(): void
    {
        $image = imagecreatetruecolor(300, 200);
        $path = $this->temp();
        imagejpeg($image, $path, 80);

        $assembler = new TcLibPdfAssembler();
        $assembler->appendImagePage(new NormalizedImage($path, 300, 200, (int) filesize($path)));

        self::assertSame(1, $assembler->pageCount());
        [$width, $height] = self::mediaBoxes($this->write($assembler))[0];
        self::assertEqualsWithDelta(595.28, $width, 0.5);
        self::assertEqualsWithDelta(841.89, $height, 0.5);
    }

    public function testFiftyPdfsStayWithinTimeAndMemory(): void
    {
        // Jede Quelle unterscheidet sich, sonst greift der Zwischenspeicher des Importers.
        $source = (string) file_get_contents(self::FIXTURES . 'plain.pdf');
        $assembler = new TcLibPdfAssembler();
        $started = microtime(true);
        $memoryBefore = memory_get_usage();

        for ($index = 0; $index < 50; $index++) {
            $path = $this->temp();
            file_put_contents($path, $source . '%' . $index . "\n");
            $assembler->appendPdf($path);
        }
        $this->write($assembler);

        self::assertSame(100, $assembler->pageCount());
        self::assertLessThan(20.0, microtime(true) - $started);
        self::assertLessThan(256 * 1024 * 1024, memory_get_usage() - $memoryBefore);
    }

    private function write(TcLibPdfAssembler $assembler): string
    {
        $path = $this->temp();
        $bytes = $assembler->writeTo($path);
        clearstatcache();
        self::assertSame((int) filesize($path), $bytes);

        return $path;
    }

    private function temp(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'assembler-test');
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * Seitengrößen aus den MediaBox-Einträgen der Ausgabe. Der Assembler legt jede Seite in
     * der sichtbaren Größe an, ohne eigenes /Rotate; die Seitenobjekte stehen unkomprimiert.
     *
     * @return list<array{0: float, 1: float}>
     */
    private static function mediaBoxes(string $path): array
    {
        preg_match_all(
            '#/Type /Page\b.*?/MediaBox\s*\[\s*([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s*\]#s',
            (string) file_get_contents($path),
            $matches,
            PREG_SET_ORDER
        );
        self::assertNotEmpty($matches, 'Keine Seite mit MediaBox gefunden.');

        return array_map(
            static fn (array $match): array => [(float) $match[3] - (float) $match[1], (float) $match[4] - (float) $match[2]],
            $matches
        );
    }
}
