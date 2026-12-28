<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Models\AppSetting;
use App\Models\Program;
use App\Services\Pdf\PdfCanvas;
use App\Services\Pdf\TextWrapper;
use App\Util\DurationFormat;

/**
 * Die beiden PDF-Fassungen eines Programms.
 *
 * Die Planung ist das Arbeitsblatt für Chorleitung und Bühne: jeder Punkt mit
 * Beginn, Art, Ausführenden, Notiz und Dauer, am Ende die Gesamtdauer. Das
 * Programmheft ist die Vorlage für den Grafiker: nur die Punkte mit Häkchen,
 * Titel, Komponist und Arrangeur, Ausführende - nichts Internes.
 *
 * Beide stehen im Hochformat (die Fläche dafür gibt Dependencies.php herein) und so
 * dicht, dass ein übliches Konzert auf ein Blatt passt.
 *
 * Beide werden erst in Blöcke mit fester Höhe zerlegt und dann auf Seiten
 * verteilt, damit die Fußzeile "Seite x von y" die Gesamtzahl kennt.
 */
final class ProgramPdfService
{
    public const KIND_PLANNING = 'planning';
    public const KIND_BOOKLET = 'booklet';

    private const TITLE_HEIGHT = 54.0;
    private const HEADER_HEIGHT = 18.0;
    private const ROW_FONT = 10.0;
    private const ROW_LINE = 12.0;
    private const ROW_DETAIL_FONT = 8.5;
    private const ROW_DETAIL_LINE = 10.0;
    private const ROW_GAP = 5.0;
    private const SUMMARY_HEIGHT = 24.0;
    private const BOOKLET_TITLE_FONT = 11.0;
    private const BOOKLET_TITLE_LINE = 13.0;
    private const BOOKLET_DETAIL_FONT = 9.0;
    private const BOOKLET_DETAIL_LINE = 11.0;
    private const BOOKLET_ENTRY_GAP = 5.0;
    /** stringWidth() misst die normale Schrift; fett läuft sie rund ein Zehntel breiter. */
    private const BOLD_WIDTH_FACTOR = 1.12;

    private const COL_NUMBER = 22.0;
    private const COL_START = 38.0;
    private const COL_TYPE = 84.0;
    private const COL_DURATION = 74.0;

    public function __construct(private readonly PdfCanvas $canvas)
    {
    }

    public function planning(Program $program): string
    {
        $program->loadMissing(['event', 'project', 'items.song']);
        $timeline = ProgramTimeline::forProgram($program);
        $startTimes = $timeline->startTimes();
        $estimated = $timeline->estimatedStarts();
        $textWidth = $this->planningTextWidth();

        $blocks = [];
        foreach ($program->items->values() as $index => $item) {
            $titleLines = $this->wrap($item->displayTitle(), $textWidth / self::BOLD_WIDTH_FACTOR, self::ROW_FONT);
            // Urheber und Ausführende teilen sich eine Zeile, damit das Programm auf ein Blatt passt.
            $people = array_filter([
                $item->isSong()
                    ? ProgramBookletFormatter::credits($item->displayComposer(), $item->displayArranger())
                    : null,
                $this->filled($item->performers) ? 'Ausführende: ' . trim((string) $item->performers) : null,
            ], static fn (?string $part): bool => $part !== null);
            $paragraphs = $people === [] ? [] : [implode(' · ', $people)];
            if ($this->filled($item->notes)) {
                $paragraphs = [...$paragraphs, ...(preg_split('/\R/', trim((string) $item->notes)) ?: [])];
            }
            $detailLines = [];
            foreach ($paragraphs as $paragraph) {
                $detailLines = [...$detailLines, ...$this->wrap($paragraph, $textWidth, self::ROW_DETAIL_FONT)];
            }

            $blocks[] = [
                'height' => count($titleLines) * self::ROW_LINE
                    + count($detailLines) * self::ROW_DETAIL_LINE
                    + self::ROW_GAP,
                'number' => (string) ($index + 1),
                // "~" statt "≈": Die Grundschrift des PDFs kennt nur Latin-1.
                'start' => ($estimated[$index] ?? false ? '~' : '') . ($startTimes[$index] ?? ''),
                'type' => $item->typeLabel(),
                'title' => $titleLines,
                'details' => $detailLines,
                'duration' => DurationFormat::format($item->effectiveDurationSeconds()),
            ];
        }

        $summary = 'Gesamt: ' . DurationFormat::total($timeline->totalSeconds());
        $without = $timeline->itemsWithoutDuration();
        if ($without > 0) {
            $summary .= ' · ' . $without . ($without === 1 ? ' Punkt' : ' Punkte') . ' ohne Dauer';
        }
        if (in_array(true, $estimated, true)) {
            $summary .= ' · ~ = geschätzt, weil davor eine Dauer fehlt';
        }
        $blocks[] = ['height' => self::SUMMARY_HEIGHT, 'summary' => $summary];

        $this->drawPages($program, 'Programm – Planung', $blocks, true);

        return $this->canvas->output();
    }

    public function booklet(Program $program): string
    {
        $program->loadMissing(['event', 'project', 'items.song']);
        $width = $this->canvas->contentWidth();

        $blocks = [];
        foreach (ProgramBookletFormatter::entries($program) as $entry) {
            $titleWidth = $width / self::BOLD_WIDTH_FACTOR;
            $titleLines = $this->wrap($entry['title'], $titleWidth, self::BOOKLET_TITLE_FONT);
            // Urheber und Ausführende teilen sich eine Zeile, sonst reicht das Blatt nicht.
            $details = array_filter(
                [$entry['credits'], $entry['performers']],
                static fn (?string $detail): bool => $detail !== null
            );
            $detailLines = $details === []
                ? []
                : $this->wrap(implode(' · ', $details), $width, self::BOOKLET_DETAIL_FONT);
            $blocks[] = [
                'height' => count($titleLines) * self::BOOKLET_TITLE_LINE
                    + count($detailLines) * self::BOOKLET_DETAIL_LINE
                    + self::BOOKLET_ENTRY_GAP,
                'title' => $titleLines,
                'details' => $detailLines,
            ];
        }

        $this->drawPages($program, 'Programmheft', $blocks, false);

        return $this->canvas->output();
    }

    /** programm-2027-03-14-fruehjahrskonzert-planung.pdf: ASCII, damit jedes Ablagesystem ihn nimmt. */
    public function filename(Program $program, string $kind): string
    {
        $event = $program->event;
        $date = $event?->starts_at?->format('Y-m-d') ?? 'ohne-datum';
        $slug = self::slug((string) ($event->title ?? ''));
        $suffix = $kind === self::KIND_BOOKLET ? 'programmheft' : 'planung';

        return 'programm-' . $date . ($slug === '' ? '' : '-' . $slug) . '-' . $suffix . '.pdf';
    }

    private static function slug(string $text): string
    {
        $text = strtr(mb_strtolower($text), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']); // naming:ascii
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii === false ? '' : $ascii));

        return trim($slug, '-');
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private function drawPages(Program $program, string $kindLabel, array $blocks, bool $planning): void
    {
        $firstTop = $this->canvas->contentTop() + self::TITLE_HEIGHT + ($planning ? self::HEADER_HEIGHT : 0.0);
        $otherTop = $this->canvas->contentTop() + ($planning ? self::HEADER_HEIGHT : 0.0);
        $bottom = $this->canvas->contentBottom();

        $pages = [[]];
        $y = $firstTop;
        foreach ($blocks as $block) {
            $height = (float) $block['height'];
            $pageIsEmpty = $pages[array_key_last($pages)] === [];
            if ($y + $height > $bottom && !$pageIsEmpty) {
                $pages[] = [];
                $y = $otherTop;
            }
            $pages[array_key_last($pages)][] = $block;
            $y += $height;
        }

        $total = count($pages);
        foreach ($pages as $number => $pageBlocks) {
            $this->canvas->addPage();
            $y = $this->canvas->contentTop();
            if ($number === 0) {
                $y = $this->drawTitle($program, $kindLabel, $y);
            }
            if ($planning) {
                $y = $this->drawPlanningHeader($y);
            }
            foreach ($pageBlocks as $block) {
                $y = $planning ? $this->drawPlanningBlock($block, $y) : $this->drawBookletBlock($block, $y);
            }
            $this->drawFooter($number + 1, $total);
        }
    }

    private function drawTitle(Program $program, string $kindLabel, float $y): float
    {
        $left = $this->canvas->contentLeft();
        $event = $program->event;

        $this->canvas->text($left, $y, $this->appName(), 9.0);
        $this->canvas->text($left, $y + 13.0, (string) ($event->title ?? 'Programm'), 15.0, 'B');
        $meta = array_filter([
            $kindLabel,
            $event?->when_label,
            $program->project?->name,
        ], static fn (?string $part): bool => $part !== null && $part !== '');
        $this->canvas->text($left, $y + 33.0, implode(' · ', $meta), 9.0);
        $this->canvas->text(
            $left + $this->canvas->contentWidth() - 90.0,
            $y,
            'Stand ' . date('d.m.Y'),
            8.0
        );

        return $y + self::TITLE_HEIGHT;
    }

    private function drawPlanningHeader(float $y): float
    {
        $left = $this->canvas->contentLeft();
        $this->canvas->text($left, $y, 'Nr.', 8.0, 'B');
        $this->canvas->text($left + self::COL_NUMBER, $y, 'Beginn', 8.0, 'B');
        $this->canvas->text($left + self::COL_NUMBER + self::COL_START, $y, 'Art', 8.0, 'B');
        $this->canvas->text($this->planningTextLeft(), $y, 'Programmpunkt', 8.0, 'B');
        $this->canvas->text($this->durationLeft(), $y, 'Dauer', 8.0, 'B');
        $lineY = $y + self::HEADER_HEIGHT - 6.0;
        $this->canvas->line($left, $lineY, $left + $this->canvas->contentWidth(), $lineY);

        return $y + self::HEADER_HEIGHT;
    }

    /** @param array<string, mixed> $block */
    private function drawPlanningBlock(array $block, float $y): float
    {
        $left = $this->canvas->contentLeft();
        if (isset($block['summary'])) {
            $this->canvas->line($left, $y, $left + $this->canvas->contentWidth(), $y);
            $this->canvas->text($left, $y + 6.0, (string) $block['summary'], self::ROW_FONT, 'B');

            return $y + (float) $block['height'];
        }

        $this->canvas->text($left, $y, (string) $block['number'], self::ROW_FONT);
        if ($block['start'] !== '') {
            $this->canvas->text($left + self::COL_NUMBER, $y, (string) $block['start'], self::ROW_FONT);
        }
        $this->canvas->text($left + self::COL_NUMBER + self::COL_START, $y, (string) $block['type'], 9.0);
        $this->canvas->text($this->durationLeft(), $y, (string) $block['duration'], 9.0);

        $lineY = $y;
        foreach ($block['title'] as $text) {
            $this->canvas->text($this->planningTextLeft(), $lineY, $text, self::ROW_FONT, 'B');
            $lineY += self::ROW_LINE;
        }
        foreach ($block['details'] as $text) {
            $this->canvas->text($this->planningTextLeft(), $lineY, $text, self::ROW_DETAIL_FONT);
            $lineY += self::ROW_DETAIL_LINE;
        }

        return $y + (float) $block['height'];
    }

    /** @param array<string, mixed> $block */
    private function drawBookletBlock(array $block, float $y): float
    {
        $left = $this->canvas->contentLeft();
        $lineY = $y;
        foreach ($block['title'] as $text) {
            $this->canvas->text($left, $lineY, $text, self::BOOKLET_TITLE_FONT, 'B');
            $lineY += self::BOOKLET_TITLE_LINE;
        }
        foreach ($block['details'] as $text) {
            $this->canvas->text($left, $lineY, $text, self::BOOKLET_DETAIL_FONT);
            $lineY += self::BOOKLET_DETAIL_LINE;
        }

        return $y + (float) $block['height'];
    }

    private function drawFooter(int $pageNumber, int $totalPages): void
    {
        $this->canvas->text(
            $this->canvas->contentLeft() + $this->canvas->contentWidth() - 80.0,
            $this->canvas->contentBottom() + 6.0,
            "Seite {$pageNumber} von {$totalPages}",
            8.0
        );
    }

    private function planningTextLeft(): float
    {
        return $this->canvas->contentLeft() + self::COL_NUMBER + self::COL_START + self::COL_TYPE;
    }

    private function durationLeft(): float
    {
        return $this->canvas->contentLeft() + $this->canvas->contentWidth() - self::COL_DURATION;
    }

    private function planningTextWidth(): float
    {
        return $this->canvas->contentWidth() - self::COL_NUMBER - self::COL_START - self::COL_TYPE
            - self::COL_DURATION - 8.0;
    }

    /** @return string[] */
    private function wrap(string $text, float $width, float $fontSize): array
    {
        return TextWrapper::wrap(
            $text,
            $width,
            $fontSize,
            fn (string $part, float $size): float => $this->canvas->stringWidth($part, $size)
        );
    }

    private function filled(mixed $value): bool
    {
        return $value !== null && trim((string) $value) !== '';
    }

    private function appName(): string
    {
        try {
            $name = AppSetting::query()->find(AppSetting::KEY_APP_NAME)?->setting_value;
        } catch (\Throwable) {
            $name = null;
        }

        return $name !== null && $name !== '' ? (string) $name : 'Chor-Manager';
    }
}
