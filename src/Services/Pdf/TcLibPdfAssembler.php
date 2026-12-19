<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\Services\Grants\Portal\NormalizedImage;
use Com\Tecnick\Pdf\Import\PageTemplateInterface;
use Com\Tecnick\Pdf\Tcpdf;

/**
 * PdfAssembler auf tc-lib-pdf: eigene Seiten A4 hoch, fremde PDFs über den Importer.
 *
 * Quellen gehen als Daten hinein, nicht als Pfad: Der Importer prüft Pfade gegen eine
 * Freigabeliste, die Temp-Dateien nicht kennt. Er hält die übernommenen Objekte bis zur
 * Ausgabe im Speicher; bei höchstens 10 MB je Datei ist das unkritisch.
 */
final class TcLibPdfAssembler extends TcLibPdfCanvas implements PdfAssembler
{
    private const IMAGE_MARGIN = 28.0;

    public function __construct()
    {
        parent::__construct('P');
    }

    public function appendPdf(string $path): int
    {
        $templates = self::templates($this->pdf, $path);
        foreach ($templates as $template) {
            $width = $template->getWidth();
            $height = $template->getHeight();
            $this->pdf->addPage(['width' => $width, 'height' => $height]);
            $this->pdf->useImportedPage($template, 0, 0, $width, $height);
            $this->pages++;
        }

        return \count($templates);
    }

    public function countPdfPages(string $path): int
    {
        // Eigene Instanz: zählen soll das Dokument nicht mit der Quelle belasten. Gezählt wird
        // über das Übernehmen aller Seiten, nicht über den Seitenbaum allein: Eine Seite ohne
        // /MediaBox steht im Baum, scheitert aber erst beim Übernehmen – dann erst beim
        // Zusammenfügen, und der ganze Download bräche ab statt den Beleg zu überspringen.
        $probe = new Tcpdf(unit: 'pt', isunicode: true, subsetfont: false, compress: true);

        return \count(self::templates($probe, $path));
    }

    public function appendImagePage(NormalizedImage $image): void
    {
        $this->addPage();

        $boxWidth = self::A4_SHORT - 2 * self::IMAGE_MARGIN;
        $boxHeight = self::A4_LONG - 2 * self::IMAGE_MARGIN;
        $scale = min($boxWidth / max(1, $image->widthPx), $boxHeight / max(1, $image->heightPx));
        $width = $image->widthPx * $scale;
        $height = $image->heightPx * $scale;

        $this->image(
            self::read($image->path),
            (self::A4_SHORT - $width) / 2,
            (self::A4_LONG - $height) / 2,
            $width,
            $height
        );
    }

    public function writeTo(string $path): int
    {
        $bytes = file_put_contents($path, $this->output());
        if ($bytes === false) {
            throw new \RuntimeException('Could not write the assembled PDF.');
        }

        return $bytes;
    }

    /**
     * Erst alle Seiten importieren, dann anlegen: scheitert eine Seite mittendrin, bleibt
     * das Dokument unverändert.
     *
     * @return list<PageTemplateInterface>
     */
    private static function templates(Tcpdf $pdf, string $path): array
    {
        return self::guarded(static function () use ($pdf, $path): array {
            $source = $pdf->setImportSourceData(self::read($path));
            $templates = [];
            for ($page = 1, $count = $pdf->getSourcePageCount($source); $page <= $count; $page++) {
                $templates[] = $pdf->importPage($source, $page);
            }
            if ($templates === []) {
                throw new UnreadablePdfException('The PDF has no pages.');
            }

            return $templates;
        });
    }

    /**
     * Der Importer ist jung; was er bei einer fremden Datei wirft, soll den Beleg
     * überspringen und nicht den ganzen Download abbrechen.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private static function guarded(callable $work): mixed
    {
        try {
            return $work();
        } catch (UnreadablePdfException $exception) {
            throw $exception;
        } catch (\Exception | \Error $exception) {
            throw new UnreadablePdfException($exception->getMessage(), 0, $exception);
        }
    }

    private static function read(string $path): string
    {
        $data = @file_get_contents($path);
        if ($data === false) {
            throw new UnreadablePdfException('Could not read the file.');
        }

        return $data;
    }
}
