<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ProgramItem;
use App\Services\Programs\ProgramBookletFormatter;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Was ins Programmheft geht: nur Punkte mit Häkchen, Lieder mit Komponist und
 * Arrangeur, Ausführende, nie Dauer, Uhrzeit oder Notiz.
 */
final class ProgramBookletFormatterFeatureTest extends TestCase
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

    public function testCreditsNameComposerAndArranger(): void
    {
        $this->assertSame('J. Rheinberger', ProgramBookletFormatter::credits('J. Rheinberger', null));
        $this->assertSame('arr. A. Huber', ProgramBookletFormatter::credits(null, 'A. Huber'));
        $this->assertSame('L. Cohen, arr. A. Huber', ProgramBookletFormatter::credits('L. Cohen', 'A. Huber'));
        $this->assertNull(ProgramBookletFormatter::credits(' ', null));
    }

    public function testASpeechWithoutTitleShowsItsType(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_SPEECH,
            'title' => null,
            'performers' => 'Obfrau',
        ]);

        $this->assertStringContainsString('Rede/Moderation', ProgramBookletFormatter::text($program->fresh()));
    }

    public function testTheBookletHoldsOnlyCheckedItemsInOrder(): void
    {
        $project = $this->makeProgramProject();
        $song = $this->makeProgramSong('Hallelujah', 270, $project, 'L. Cohen', 'A. Huber');
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_SPEECH,
            'title' => 'Begrüßung',
            'duration_seconds' => 120,
            'notes' => 'Obfrau spricht',
        ]);
        $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => $song->id,
            'title' => 'alt',
            'performers' => 'beide Chöre',
            'notes' => 'Einsatz vom Klavier',
        ]);
        $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_CHANGEOVER,
            'title' => 'Umbau',
            'notes' => 'Podest raus',
            'show_in_booklet' => false,
        ]);
        $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_EXTERNAL_SONG,
            'title' => 'Signum',
            'composer' => 'E. Esenvalds',
            'arranger' => 'K. Gast',
            'performers' => 'Gastchor Vokalwerk',
        ]);
        $program->load('items.song');

        $this->assertSame(
            [
                ['title' => 'Begrüßung', 'credits' => null, 'performers' => null],
                ['title' => (string) $song->title, 'credits' => 'L. Cohen, arr. A. Huber', 'performers' => 'beide Chöre'],
                ['title' => 'Signum', 'credits' => 'E. Esenvalds, arr. K. Gast', 'performers' => 'Gastchor Vokalwerk'],
            ],
            ProgramBookletFormatter::entries($program)
        );

        $text = ProgramBookletFormatter::text($program);
        $this->assertSame(
            "Begrüßung\n\n" . $song->title . " – L. Cohen, arr. A. Huber\n  beide Chöre\n\n"
                . "Signum – E. Esenvalds, arr. K. Gast\n  Gastchor Vokalwerk\n",
            $text
        );
        foreach (['Umbau', 'Podest', 'Obfrau', 'Klavier', '4:30', '2:00'] as $internal) {
            $this->assertStringNotContainsString($internal, $text);
        }
    }
}
