<?php

declare(strict_types=1);

namespace Tests\Feature\Pdf;

use App\Models\ProgramItem;
use App\Services\Pdf\PdfCanvas;
use App\Services\Pdf\TcLibPdfCanvas;
use App\Services\Programs\ProgramPdfService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Feature\ProgramFixtures;
use Tests\Unit\Bootstrap;

/**
 * Planungs-PDF und Programmheft-PDF: was auf dem Papier steht, gegen eine
 * Zeichenfläche, die nur mitschreibt.
 */
final class ProgramPdfServiceTest extends TestCase
{
    use ProgramFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testThePlanningSheetCarriesNotesDurationsAndTotal(): void
    {
        $canvas = $this->fakeCanvas();
        $output = (new ProgramPdfService($canvas))->planning($this->sampleProgram());

        $text = implode("\n", $canvas->texts);
        $this->assertSame('%PDF-fake', $output);
        $this->assertStringContainsString('Einsatz vom Klavier', $text);
        $this->assertStringContainsString('nicht angegeben', $text);
        $this->assertStringContainsString('19:32', $text);
        $this->assertStringContainsString('Umbau', $text);
        $this->assertStringContainsString('Gesamt: 7 min · 2 Punkte ohne Dauer', $text);
    }

    /** Hinter dem Umbau ohne Dauer ist die Zeit nur geschätzt - auch auf Papier sichtbar. */
    public function testTimesAfterAGapAreMarkedAsEstimated(): void
    {
        $canvas = $this->fakeCanvas();
        (new ProgramPdfService($canvas))->planning($this->sampleProgram());

        $this->assertContains('19:37', $canvas->texts, 'Der Umbau selbst beginnt sicher.');
        $this->assertContains('~19:37', $canvas->texts);
        $this->assertStringContainsString('~ = geschätzt', implode("\n", $canvas->texts));
    }

    public function testTheBookletLeavesOutEverythingInternal(): void
    {
        $canvas = $this->fakeCanvas();
        (new ProgramPdfService($canvas))->booklet($this->sampleProgram());

        $text = implode("\n", $canvas->texts);
        $this->assertStringContainsString('Begrüßung', $text);
        $this->assertStringContainsString('L. Cohen, arr. A. Huber', $text);
        $this->assertStringContainsString('beide Chöre', $text);
        foreach (['Einsatz vom Klavier', 'Umbau', 'nicht angegeben', '19:32', '2:00', 'Gesamt'] as $internal) {
            $this->assertStringNotContainsString($internal, $text);
        }
    }

    public function testALongProgramBreaksOntoSeveralPages(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        for ($i = 1; $i <= 60; $i++) {
            $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'Punkt ' . $i]);
        }

        $planning = $this->fakeCanvas();
        (new ProgramPdfService($planning))->planning($program);
        $booklet = $this->fakeCanvas();
        (new ProgramPdfService($booklet))->booklet($program);

        $this->assertGreaterThan(1, $planning->pageCount());
        $this->assertGreaterThan(1, $booklet->pageCount());
        $this->assertContains('Punkt 60', $planning->texts);
        $this->assertContains('Punkt 60', $booklet->texts);
    }

    /**
     * Ein übliches Konzert - 18 Lieder, jedes dritte mit Gastchor, jedes vierte mit Notiz,
     * dazu drei Ansagen und eine Pause - passt in beiden Fassungen auf ein Blatt
     * Hochformat. Gemessen mit den echten Schriftbreiten.
     */
    #[DataProvider('kinds')]
    public function testAUsualConcertFitsOnOnePage(string $kind): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        for ($i = 1; $i <= 18; $i++) {
            $this->makeProgramItem($program, [
                'type' => ProgramItem::TYPE_EXTERNAL_SONG,
                'title' => 'Northern Lights ' . $i,
                'composer' => 'Ola Gjeilo',
                'arranger' => 'K. Gruber',
                'performers' => $i % 3 === 0 ? 'Gastchor Vokalwerk' : null,
                'notes' => $i % 4 === 0 ? 'Einsatz vom Klavier, Ton vorher anspielen.' : null,
                'duration_seconds' => 240,
            ]);
        }
        foreach (['Begrüßung', 'Moderation', 'Dank'] as $title) {
            $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => $title]);
        }
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_BREAK, 'title' => 'Pause']);

        $canvas = new TcLibPdfCanvas('P');
        $service = new ProgramPdfService($canvas);
        $kind === ProgramPdfService::KIND_BOOKLET ? $service->booklet($program) : $service->planning($program);

        $this->assertSame(1, $canvas->pageCount());
    }

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return [
            'Planung' => [ProgramPdfService::KIND_PLANNING],
            'Programmheft' => [ProgramPdfService::KIND_BOOKLET],
        ];
    }

    public function testFilenamesNameEventDateAndKind(): void
    {
        $event = $this->makeProgramEvent([], false, 'Frühjahrskonzert');
        $program = $this->makeProgram($event, null);
        $service = new ProgramPdfService(new TcLibPdfCanvas('P'));

        $suffix = substr((string) $event->title, -6);
        $this->assertSame(
            'programm-2027-03-14-fruehjahrskonzert-' . $suffix . '-planung.pdf', // naming:ascii
            $service->filename($program, ProgramPdfService::KIND_PLANNING)
        );
        $this->assertSame(
            'programm-2027-03-14-fruehjahrskonzert-' . $suffix . '-programmheft.pdf', // naming:ascii
            $service->filename($program, ProgramPdfService::KIND_BOOKLET)
        );
    }

    private function sampleProgram(): \App\Models\Program
    {
        $project = $this->makeProgramProject();
        $song = $this->makeProgramSong('Hallelujah', 270, $project, 'L. Cohen', 'A. Huber');
        $open = $this->makeProgramSong('Offen', null, $project);
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'Begrüßung', 'duration_seconds' => 120]);
        $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => $song->id,
            'title' => 'x',
            'performers' => 'beide Chöre',
            'notes' => 'Einsatz vom Klavier',
        ]);
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_CHANGEOVER, 'title' => 'Umbau']);
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SONG, 'song_id' => $open->id, 'title' => 'x']);

        return $program;
    }

    private function fakeCanvas(): PdfCanvas
    {
        return new class implements PdfCanvas {
            public int $pages = 0;
            /** @var list<string> */
            public array $texts = [];

            public function addPage(): void
            {
                $this->pages++;
            }

            public function contentTop(): float
            {
                return 0.0;
            }

            public function contentBottom(): float
            {
                return 700.0;
            }

            public function contentLeft(): float
            {
                return 0.0;
            }

            public function contentWidth(): float
            {
                return 500.0;
            }

            public function stringWidth(string $text, float $fontSize): float
            {
                return mb_strlen($text) * ($fontSize / 2.0);
            }

            public function text(float $x, float $y, string $text, float $fontSize, string $style = ''): void
            {
                $this->texts[] = $text;
            }

            public function line(float $x1, float $y1, float $x2, float $y2): void
            {
            }

            public function image(string $imageData, float $x, float $y, float $width, float $height): void
            {
            }

            public function pageCount(): int
            {
                return $this->pages;
            }

            public function output(): string
            {
                return '%PDF-fake';
            }
        };
    }
}
