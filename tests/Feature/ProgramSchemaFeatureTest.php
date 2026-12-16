<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Program;
use App\Models\ProgramItem;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Programme und Programmpunkte: was beim Löschen von Termin, Lied und Projekt
 * mit ihnen geschieht, und die Voreinstellungen je Punkttyp.
 */
final class ProgramSchemaFeatureTest extends TestCase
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

    public function testDeletingTheEventDeletesProgramAndItems(): void
    {
        $event = $this->makeProgramEvent();
        $program = $this->makeProgram($event, $this->makeProgramProject());
        $item = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_BREAK, 'title' => 'Pause']);

        $event->delete();

        $this->assertNull(Program::find($program->id));
        $this->assertNull(ProgramItem::find($item->id));
    }

    public function testDeletingTheSongKeepsTheItemWithItsStoredTitle(): void
    {
        $project = $this->makeProgramProject();
        $song = $this->makeProgramSong('Abendlied', 210, $project);
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $item = $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => $song->id,
            'title' => $song->title,
        ]);
        $originalTitle = (string) $song->title;

        $song->delete();

        $fresh = ProgramItem::find($item->id);
        $this->assertNotNull($fresh);
        $this->assertNull($fresh->song_id);
        $this->assertSame($originalTitle, $fresh->displayTitle());
        $this->assertNull($fresh->effectiveDurationSeconds());
    }

    public function testAnExistingSongShowsItsCurrentTitleAndData(): void
    {
        $project = $this->makeProgramProject();
        $song = $this->makeProgramSong('Abendlied', 210, $project, 'J. Rheinberger', 'A. Huber');
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $item = $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => $song->id,
            'title' => 'Alter Titel',
        ]);

        $this->assertSame((string) $song->title, $item->displayTitle());
        $this->assertSame('J. Rheinberger', $item->displayComposer());
        $this->assertSame('A. Huber', $item->displayArranger());
        $this->assertSame(210, $item->effectiveDurationSeconds());
    }

    public function testAnExternalSongCarriesItsOwnData(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), null);
        $item = $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_EXTERNAL_SONG,
            'title' => 'Signum',
            'composer' => 'E. Esenvalds',
            'arranger' => null,
            'performers' => 'Gastchor Vokalwerk',
            'duration_seconds' => 240,
        ]);

        $this->assertSame('Signum', $item->displayTitle());
        $this->assertSame('E. Esenvalds', $item->displayComposer());
        $this->assertNull($item->displayArranger());
        $this->assertSame(240, $item->effectiveDurationSeconds());
    }

    public function testDeletingTheProjectKeepsTheProgramWithoutProject(): void
    {
        $project = $this->makeProgramProject();
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);

        $project->delete();

        $fresh = Program::find($program->id);
        $this->assertNotNull($fresh);
        $this->assertNull($fresh->project_id);
    }

    public function testAnEventHoldsAtMostOneProgram(): void
    {
        $event = $this->makeProgramEvent();
        $this->makeProgram($event, null);

        $this->expectException(QueryException::class);
        $this->makeProgram($event, null);
    }

    public function testTheBookletDefaultFollowsTheType(): void
    {
        $this->assertTrue(ProgramItem::defaultShowInBooklet(ProgramItem::TYPE_SONG));
        $this->assertTrue(ProgramItem::defaultShowInBooklet(ProgramItem::TYPE_EXTERNAL_SONG));
        $this->assertTrue(ProgramItem::defaultShowInBooklet(ProgramItem::TYPE_SPEECH));
        $this->assertTrue(ProgramItem::defaultShowInBooklet(ProgramItem::TYPE_BREAK));
        $this->assertFalse(ProgramItem::defaultShowInBooklet(ProgramItem::TYPE_CHANGEOVER));
        $this->assertFalse(ProgramItem::defaultShowInBooklet(ProgramItem::TYPE_OTHER));
    }

    public function testItemsComeInPositionOrder(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), null);
        $second = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_BREAK, 'title' => 'Pause', 'position' => 2]);
        $first = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'Begrüßung', 'position' => 1]);

        $this->assertSame([(int) $first->id, (int) $second->id], $program->items()->pluck('id')->map('intval')->all());
    }

    public function testTheDatabaseRejectsAnUnknownType(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), null);

        $this->expectException(QueryException::class);
        Capsule::table('program_items')->insert([
            'program_id' => $program->id,
            'position' => 1,
            'type' => 'encore',
            'title' => 'Zugabe',
            'show_in_booklet' => 1,
        ]);
    }
}
