<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Program;
use App\Models\ProgramItem;
use App\Models\ProjectSongAssignment;
use App\Services\Programs\ProgramService;
use App\Services\Programs\ProgramValidationException;
use Illuminate\Database\Capsule\Manager as Capsule;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Konzertprogramme anlegen, kopieren, Punkte pflegen, umsortieren und mit der
 * Liedliste des Projekts abgleichen.
 */
final class ProgramServiceFeatureTest extends TestCase
{
    use ProgramFixtures;
    use TestHttpHelpers;

    private ProgramService $service;
    private TestHandler $logs;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        [$logger, $handler] = $this->logger();
        $this->logs = $handler;
        $this->service = new ProgramService($logger);
        $this->userId = (int) $this->makeProgramManager()->id;
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheProjectIsSuggestedOnlyWhenTheAudienceNamesExactlyOne(): void
    {
        $first = $this->makeProgramProject();
        $second = $this->makeProgramProject();

        $this->assertNull($this->service->suggestedProjectId($this->makeProgramEvent()));
        $this->assertSame((int) $first->id, $this->service->suggestedProjectId($this->makeProgramEvent([$first])));
        $this->assertNull($this->service->suggestedProjectId($this->makeProgramEvent([$first, $second])));
    }

    public function testAllSongsStartTakesTheProjectSongsAlphabetically(): void
    {
        $project = $this->makeProgramProject();
        $zebra = $this->makeProgramSong('Zebra', 120, $project);
        $abend = $this->makeProgramSong('Abendlied', 210, $project);
        $this->makeProgramSong('Fremd', 60);

        $program = $this->service->create(
            $this->makeProgramEvent([$project]),
            (int) $project->id,
            ProgramService::START_ALL_SONGS,
            null,
            $this->userId
        );

        $items = $program->items()->get();
        $this->assertSame([(int) $abend->id, (int) $zebra->id], $items->pluck('song_id')->map('intval')->all());
        $this->assertSame([1, 2], $items->pluck('position')->map('intval')->all());
        $this->assertSame((string) $abend->title, $items[0]->title);
        $this->assertTrue($this->hasEvent($this->logs, 'program.created'));
    }

    public function testAnEmptyStartCreatesNoItems(): void
    {
        $project = $this->makeProgramProject();
        $this->makeProgramSong('Abendlied', 210, $project);

        $program = $this->service->create(
            $this->makeProgramEvent([$project]),
            (int) $project->id,
            ProgramService::START_EMPTY,
            null,
            $this->userId
        );

        $this->assertSame(0, $program->items()->count());
        $this->assertSame($this->userId, $program->created_by_user_id);
    }

    public function testASecondProgramForTheSameEventIsRejected(): void
    {
        $project = $this->makeProgramProject();
        $event = $this->makeProgramEvent([$project]);
        $this->service->create($event, (int) $project->id, ProgramService::START_EMPTY, null, $this->userId);

        $this->expectException(ProgramValidationException::class);
        $this->service->create($event, (int) $project->id, ProgramService::START_EMPTY, null, $this->userId);
    }

    public function testAnUnknownStartOrProjectIsRejected(): void
    {
        $project = $this->makeProgramProject();

        foreach (
            [
                [(int) $project->id, 'magic', null],
                [(int) $project->id + 100000, ProgramService::START_EMPTY, null],
                [(int) $project->id, ProgramService::START_COPY, null],
                [(int) $project->id, ProgramService::START_COPY, 999999],
            ] as [$projectId, $start, $source]
        ) {
            try {
                $this->service->create($this->makeProgramEvent(), $projectId, $start, $source, $this->userId);
                $this->fail('Erwartet: Abweisung für ' . $start);
            } catch (ProgramValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, Program::query()->whereIn('project_id', [(int) $project->id])->count());
    }

    public function testCopyTakesEveryItemAndLeavesTheSourceAlone(): void
    {
        $sourceProject = $this->makeProgramProject('Herbst');
        $targetProject = $this->makeProgramProject('Frühjahr');
        $song = $this->makeProgramSong('Abendlied', 210, $sourceProject);
        $source = $this->makeProgram($this->makeProgramEvent([$sourceProject]), $sourceProject);
        $this->makeProgramItem($source, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => $song->id,
            'title' => $song->title,
            'performers' => 'beide Chöre',
            'notes' => 'Einsatz vom Klavier',
        ]);
        $this->makeProgramItem($source, [
            'type' => ProgramItem::TYPE_EXTERNAL_SONG,
            'title' => 'Signum',
            'composer' => 'E. Esenvalds',
            'performers' => 'Gastchor Vokalwerk',
            'duration_seconds' => 240,
        ]);
        $this->makeProgramItem($source, [
            'type' => ProgramItem::TYPE_CHANGEOVER,
            'title' => 'Umbau',
            'show_in_booklet' => false,
            'notes' => 'Podest raus',
        ]);

        $copy = $this->service->create(
            $this->makeProgramEvent([$targetProject]),
            (int) $targetProject->id,
            ProgramService::START_COPY,
            (int) $source->id,
            $this->userId
        );

        $fields = ['position', 'type', 'song_id', 'title', 'composer', 'arranger', 'performers',
            'duration_seconds', 'notes', 'show_in_booklet'];
        $this->assertSame(
            $source->items()->get($fields)->toArray(),
            $copy->items()->get($fields)->toArray()
        );
        $this->assertSame(3, $source->items()->count());
        $songItemId = (int) $copy->items()->where('type', ProgramItem::TYPE_SONG)->value('id');
        $this->assertSame([$songItemId => 'nicht mehr im Projekt'], $this->service->flaggedItemIds($copy));
        $this->assertTrue($this->hasEvent($this->logs, 'program.copied'));
    }

    public function testEditingAFlaggedSongItemKeepsItsSong(): void
    {
        $project = $this->makeProgramProject();
        $removed = $this->makeProgramSong('Entfernt', 60, $project);
        $deleted = $this->makeProgramSong('Gelöscht', 60, $project);
        $foreign = $this->makeProgramSong('Fremd', 60, $this->makeProgramProject());
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $removedItem = $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => $removed->id,
            'title' => (string) $removed->title,
        ]);
        $deletedItem = $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => $deleted->id,
            'title' => (string) $deleted->title,
        ]);
        ProjectSongAssignment::where('song_id', $removed->id)->delete();
        $deleted->delete();
        $deletedItem->refresh();

        $this->service->updateItem($removedItem, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => (string) $removed->id,
            'notes' => 'Nur die Notiz geändert',
        ]);
        $this->service->updateItem($deletedItem, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => '',
            'performers' => 'beide Chöre',
        ]);

        $this->assertSame((int) $removed->id, (int) $removedItem->fresh()?->song_id);
        $this->assertSame('Nur die Notiz geändert', $removedItem->fresh()?->notes);
        $this->assertNull($deletedItem->fresh()?->song_id);
        $this->assertSame((string) $deleted->title, $deletedItem->fresh()?->title);
        $this->assertSame('beide Chöre', $deletedItem->fresh()?->performers);

        $this->expectException(ProgramValidationException::class);
        $this->service->updateItem($removedItem, ['type' => ProgramItem::TYPE_SONG, 'song_id' => (string) $foreign->id]);
    }

    public function testANoteKeepsItsFullLength(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $note = str_repeat('Podest raus, Mikros vor. ', 40);

        $item = $this->service->addItem($program, ['type' => ProgramItem::TYPE_CHANGEOVER, 'title' => 'Umbau', 'notes' => $note]);

        $this->assertSame(trim($note), $item->fresh()?->notes);
    }

    public function testASongItemNeedsASongOfTheProgramProject(): void
    {
        $project = $this->makeProgramProject();
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $foreign = $this->makeProgramSong('Fremd', 60, $this->makeProgramProject());

        $this->expectException(ProgramValidationException::class);
        $this->service->addItem($program, ['type' => ProgramItem::TYPE_SONG, 'song_id' => (string) $foreign->id]);
    }

    public function testASongItemStoresTheSongTitleAndNoOwnDuration(): void
    {
        $project = $this->makeProgramProject();
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $song = $this->makeProgramSong('Abendlied', 210, $project);

        $item = $this->service->addItem($program, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => (string) $song->id,
            'duration' => '9:99',
            'performers' => ' beide Chöre ',
        ]);

        $this->assertSame((string) $song->title, $item->title);
        $this->assertNull($item->duration_seconds);
        $this->assertSame('beide Chöre', $item->performers);
        $this->assertSame(1, $item->position);
    }

    /**
     * Eingabe eines Liedpunkts samt Dauerfeld. Das Formular schickt mit, zu welchem
     * Lied der Wert im Feld gehört und was beim Öffnen drinstand.
     *
     * @return array<string, string>
     */
    private function songInput(int $songId, string $duration, string $original, ?int $fieldSongId = null): array
    {
        return [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => (string) $songId,
            'duration' => $duration,
            'duration_original' => $original,
            'duration_song_id' => (string) ($fieldSongId ?? $songId),
        ];
    }

    public function testTheSongDurationGoesBackToTheRepertoireWhenAllowed(): void
    {
        $project = $this->makeProgramProject();
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $song = $this->makeProgramSong('Abendlied', null, $project);

        $item = $this->service->addItem($program, $this->songInput((int) $song->id, '3:30', ''), true);
        $this->assertSame(210, (int) $song->fresh()->duration_seconds);
        $this->assertNull($item->fresh()->duration_seconds, 'Die Länge gehört dem Lied, nicht dem Punkt.');

        $this->service->updateItem($item->fresh(), $this->songInput((int) $song->id, '4', '3:30'), true);
        $this->assertSame(240, (int) $song->fresh()->duration_seconds);

        $this->service->updateItem($item->fresh(), $this->songInput((int) $song->id, '', '4:00'), true);
        $this->assertNull($song->fresh()->duration_seconds, 'Geleert im Planer heißt geleert im Repertoire.');
        $this->assertTrue($this->logs->hasInfoThatContains('Liedlänge aus dem Programmplaner'));
    }

    public function testAnUnchangedFieldLeavesTheRepertoireAlone(): void
    {
        $project = $this->makeProgramProject();
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $song = $this->makeProgramSong('Abendlied', 210, $project);
        $item = $this->service->addItem($program, $this->songInput((int) $song->id, '', ''), true);
        $this->assertSame(210, (int) $song->fresh()->duration_seconds, 'Leer beim Hinzufügen ändert nichts.');

        // Inzwischen ändert jemand die Länge im Repertoire; der Planer war noch mit 3:30 offen.
        $song->update(['duration_seconds' => 240]);
        $this->service->updateItem($item->fresh(), $this->songInput((int) $song->id, '3:30', '3:30') + [
            'notes' => 'nur die Notiz geändert',
        ], true);

        $this->assertSame(240, (int) $song->fresh()->duration_seconds, 'Kein stilles Zurücksetzen.');
    }

    public function testTheFieldOfAnotherSongIsNeverWrittenOntoTheChosenSong(): void
    {
        $project = $this->makeProgramProject();
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $first = $this->makeProgramSong('Abendlied', 210, $project);
        $second = $this->makeProgramSong('Shenandoah', 150, $project);
        $item = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SONG, 'song_id' => $first->id, 'title' => 'x']);

        // Ohne Skript gewechselt: Das Feld zeigt noch die Länge des ersten Lieds.
        $this->service->updateItem($item, $this->songInput((int) $second->id, '5:00', '3:30', (int) $first->id), true);

        $this->assertSame((int) $second->id, (int) $item->fresh()->song_id);
        $this->assertSame(150, (int) $second->fresh()->duration_seconds);
        $this->assertSame(210, (int) $first->fresh()->duration_seconds);
    }

    public function testSwitchingAFreeItemToASongDoesNotTouchTheSong(): void
    {
        $project = $this->makeProgramProject();
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $song = $this->makeProgramSong('Abendlied', 210, $project);
        $item = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_BREAK, 'title' => 'Pause', 'duration_seconds' => 1200]);

        // Das Feld trägt noch die 20 Minuten der Pause und gehört zu keinem Lied.
        $this->service->updateItem($item, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => (string) $song->id,
            'duration' => '20:00',
            'duration_original' => '20:00',
            'duration_song_id' => '',
        ], true);

        $this->assertSame(210, (int) $song->fresh()->duration_seconds);
    }

    public function testWithoutTheRepertoireRightTheSongDurationStaysUntouched(): void
    {
        $project = $this->makeProgramProject();
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $song = $this->makeProgramSong('Abendlied', 210, $project);

        $this->service->addItem($program, $this->songInput((int) $song->id, '9:00', '3:30'));

        $this->assertSame(210, (int) $song->fresh()->duration_seconds);
    }

    public function testAnInvalidSongDurationIsRejectedAndChangesNothing(): void
    {
        $project = $this->makeProgramProject();
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $song = $this->makeProgramSong('Abendlied', 210, $project);

        try {
            $this->service->addItem($program, $this->songInput((int) $song->id, '9:99', '3:30'), true);
            $this->fail('Eine ungültige Dauer muss abgewiesen werden.');
        } catch (ProgramValidationException) {
        }

        $this->assertSame(210, (int) $song->fresh()->duration_seconds);
        $this->assertSame(0, $program->items()->count());
    }

    /** Das Programmheft braucht für ein fremdes Lied und für "Sonstiges" einen Titel. */
    public function testExternalSongAndOtherStillNeedATitle(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());

        foreach ([ProgramItem::TYPE_EXTERNAL_SONG, ProgramItem::TYPE_OTHER] as $type) {
            try {
                $this->service->addItem($program, ['type' => $type, 'title' => '  ']);
                $this->fail('Erwartet: Abweisung ohne Titel für ' . $type);
            } catch (ProgramValidationException $exception) {
                $this->assertSame('Bitte einen Titel angeben.', $exception->getMessage());
                $this->assertSame('title', $exception->field());
            }
        }
        $this->assertSame(0, $program->items()->count());
    }

    /**
     * Pause, Umbau und Rede gehen ohne Titel durch: Der Planer speichert sie beim
     * Einfügen sofort, und eine Rede ist oft nur "wer spricht, worüber".
     */
    public function testABreakChangeoverOrSpeechNeedsNoTitle(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $expected = [
            ProgramItem::TYPE_BREAK => 'Pause',
            ProgramItem::TYPE_CHANGEOVER => 'Umbau',
            ProgramItem::TYPE_SPEECH => 'Rede/Moderation',
        ];

        foreach ($expected as $type => $label) {
            $item = $this->service->addItem($program, ['type' => $type, 'title' => ' ']);
            $this->assertNull($item->title);
            $this->assertSame($label, $item->displayTitle());
        }
    }

    public function testAnItemCanBeInsertedAtAPosition(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $a = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'A']);
        $b = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'B']);
        $c = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'C']);

        $first = $this->service->addItem($program, ['type' => ProgramItem::TYPE_BREAK], false, 1);
        $third = $this->service->addItem($program, ['type' => ProgramItem::TYPE_BREAK], false, 3);
        $last = $this->service->addItem($program, ['type' => ProgramItem::TYPE_BREAK], false, 99);
        $clamped = $this->service->addItem($program, ['type' => ProgramItem::TYPE_BREAK], false, -4);

        $items = $program->items()->get();
        $this->assertSame(
            [(int) $clamped->id, (int) $first->id, (int) $a->id, (int) $third->id, (int) $b->id, (int) $c->id, (int) $last->id],
            $items->pluck('id')->map('intval')->all()
        );
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $items->pluck('position')->map('intval')->all());
    }

    public function testInsertingIntoAnEmptyProgramStartsAtOne(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());

        $item = $this->service->addItem($program, ['type' => ProgramItem::TYPE_BREAK], false, 1);

        $this->assertSame(1, (int) $item->position);
    }

    public function testABadDurationNamesTheDurationField(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());

        try {
            $this->service->addItem($program, ['type' => ProgramItem::TYPE_BREAK, 'duration' => 'abc']);
            $this->fail('Erwartet: Abweisung der Dauer');
        } catch (ProgramValidationException $exception) {
            $this->assertSame('duration', $exception->field());
        }
    }

    public function testAnUnknownTypeIsRejected(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());

        $this->expectException(ProgramValidationException::class);
        $this->service->addItem($program, ['type' => 'encore', 'title' => 'Zugabe']);
    }

    public function testAnInvalidDurationIsRejected(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());

        $this->expectException(ProgramValidationException::class);
        $this->expectExceptionMessage('Dauer bitte als Minuten:Sekunden angeben, z. B. 3:30.');
        $this->service->addItem($program, ['type' => ProgramItem::TYPE_BREAK, 'title' => 'Pause', 'duration' => '3:75']);
    }

    public function testComposerAndArrangerStayOnlyOnExternalSongs(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());

        $external = $this->service->addItem($program, [
            'type' => ProgramItem::TYPE_EXTERNAL_SONG,
            'title' => 'Signum',
            'composer' => 'E. Esenvalds',
            'arranger' => 'X. Y',
            'duration' => '4',
        ]);
        $speech = $this->service->addItem($program, [
            'type' => ProgramItem::TYPE_SPEECH,
            'title' => 'Begrüßung',
            'composer' => 'Niemand',
        ]);

        $this->assertSame('E. Esenvalds', $external->composer);
        $this->assertSame('X. Y', $external->arranger);
        $this->assertSame(240, $external->duration_seconds);
        $this->assertNull($speech->composer);
        $this->assertSame([1, 2], [$external->position, $speech->position]);
    }

    public function testTheBookletCheckboxDefaultsByTypeWhenNotSent(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());

        $speech = $this->service->addItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'Begrüßung']);
        $changeover = $this->service->addItem($program, ['type' => ProgramItem::TYPE_CHANGEOVER, 'title' => 'Umbau']);
        $hiddenSpeech = $this->service->addItem($program, [
            'type' => ProgramItem::TYPE_SPEECH,
            'title' => 'Interna',
            'show_in_booklet' => '0',
        ]);

        $this->assertTrue($speech->show_in_booklet);
        $this->assertFalse($changeover->show_in_booklet);
        $this->assertFalse($hiddenSpeech->show_in_booklet);
    }

    public function testChangingTheTypeKeepsTheBookletCheckbox(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $item = $this->service->addItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'Ansage']);

        $updated = $this->service->updateItem($item, [
            'type' => ProgramItem::TYPE_CHANGEOVER,
            'title' => 'Ansage',
            'show_in_booklet' => '1',
        ]);

        $this->assertSame(ProgramItem::TYPE_CHANGEOVER, $updated->type);
        $this->assertTrue($updated->show_in_booklet);
    }

    public function testReorderRejectsForeignMissingAndDuplicateIds(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $a = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'A']);
        $b = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_BREAK, 'title' => 'B']);
        $other = $this->makeProgram($this->makeProgramEvent(), null);
        $foreign = $this->makeProgramItem($other, ['type' => ProgramItem::TYPE_BREAK, 'title' => 'C']);

        foreach (
            [
                [(int) $b->id, (int) $foreign->id],
                [(int) $b->id],
                [(int) $b->id, (int) $b->id],
                [(int) $b->id, (int) $a->id, (int) $foreign->id],
            ] as $ids
        ) {
            try {
                $this->service->reorder($program, $ids);
                $this->fail('Erwartet: Abweisung für ' . implode(',', $ids));
            } catch (ProgramValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([(int) $a->id, (int) $b->id], $program->items()->pluck('id')->map('intval')->all());
    }

    public function testReorderSetsGaplessPositions(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $a = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'A']);
        $b = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_BREAK, 'title' => 'B']);
        $c = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_OTHER, 'title' => 'C']);

        $this->service->reorder($program, [(int) $c->id, (int) $a->id, (int) $b->id]);

        $items = $program->items()->get();
        $this->assertSame([(int) $c->id, (int) $a->id, (int) $b->id], $items->pluck('id')->map('intval')->all());
        $this->assertSame([1, 2, 3], $items->pluck('position')->map('intval')->all());
    }

    /**
     * Umsortieren schreibt alle Positionen in einer einzigen Anweisung.
     *
     * Vorher lief je Punkt ein eigenes UPDATE - bei einem Programm mit zwanzig Punkten
     * also zwanzig Abfragen für ein Verschieben per Drag-and-drop (Antwort 3 aus
     * Review-Lauf 113). Die Werte im CASE sind durchweg selbst gebildete Ganzzahlen;
     * die Auswahl der Zeilen bleibt gebunden.
     */
    public function testReorderWritesEveryPositionInOneStatement(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $ids = [];
        foreach (['A', 'B', 'C', 'D', 'E'] as $title) {
            $ids[] = (int) $this->makeProgramItem($program, [
                'type' => ProgramItem::TYPE_SPEECH,
                'title' => $title,
            ])->id;
        }
        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $this->service->reorder($program, array_reverse($ids));

        $updates = array_filter(
            $connection->getQueryLog(),
            static fn (array $entry): bool => str_starts_with(strtolower(trim($entry['query'])), 'update')
        );
        $connection->disableQueryLog();

        $this->assertCount(1, $updates);
        $this->assertSame(
            array_reverse($ids),
            $program->items()->get()->pluck('id')->map('intval')->all()
        );
        $this->assertSame([1, 2, 3, 4, 5], $program->items()->get()->pluck('position')->map('intval')->all());
    }

    public function testDeletingAnItemRenumbersTheRest(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $a = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'A']);
        $b = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_BREAK, 'title' => 'B']);
        $c = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_OTHER, 'title' => 'C']);

        $this->service->deleteItem($b);

        $items = $program->items()->get();
        $this->assertSame([(int) $a->id, (int) $c->id], $items->pluck('id')->map('intval')->all());
        $this->assertSame([1, 2], $items->pluck('position')->map('intval')->all());
    }

    public function testMissingSongsIgnoreExternalSongsAndCountRepeatsOnce(): void
    {
        $project = $this->makeProgramProject();
        $planned = $this->makeProgramSong('Abendlied', 210, $project);
        $missingB = $this->makeProgramSong('Bunt', 60, $project);
        $missingA = $this->makeProgramSong('Alpha', 60, $project);
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        foreach ([1, 2] as $_) {
            $this->makeProgramItem($program, [
                'type' => ProgramItem::TYPE_SONG,
                'song_id' => $planned->id,
                'title' => $planned->title,
            ]);
        }
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_EXTERNAL_SONG, 'title' => 'Bunt']);

        $this->assertSame(
            [(int) $missingA->id, (int) $missingB->id],
            $this->service->missingProjectSongs($program)->pluck('id')->map('intval')->all()
        );
        $this->assertSame([], $this->service->flaggedItemIds($program));
    }

    public function testFlagsRemovedAndDeletedSongs(): void
    {
        $project = $this->makeProgramProject();
        $removed = $this->makeProgramSong('Entfernt', 60, $project);
        $deleted = $this->makeProgramSong('Gelöscht', 60, $project);
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $removedItem = $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => $removed->id,
            'title' => $removed->title,
        ]);
        $deletedItem = $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => $deleted->id,
            'title' => $deleted->title,
        ]);

        ProjectSongAssignment::where('song_id', $removed->id)->delete();
        $deleted->delete();

        $this->assertSame(
            [(int) $removedItem->id => 'nicht mehr im Projekt', (int) $deletedItem->id => 'Lied gelöscht'],
            $this->service->flaggedItemIds($program)
        );
    }

    public function testAppendSongsAddsOnlyMissingProjectSongs(): void
    {
        $project = $this->makeProgramProject();
        $planned = $this->makeProgramSong('Abendlied', 210, $project);
        $missing = $this->makeProgramSong('Bunt', 60, $project);
        $foreign = $this->makeProgramSong('Fremd', 60);
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SONG, 'song_id' => $planned->id, 'title' => 'x']);

        $this->service->appendSongs($program, [(int) $missing->id, (int) $planned->id, (int) $foreign->id]);

        $this->assertSame(
            [(int) $planned->id, (int) $missing->id],
            $program->items()->pluck('song_id')->map('intval')->all()
        );
    }

    public function testAProgramWithoutProjectWaitsForANewOne(): void
    {
        $project = $this->makeProgramProject();
        $song = $this->makeProgramSong('Abendlied', 210, $project);
        $program = $this->makeProgram($this->makeProgramEvent(), null);

        $this->assertCount(0, $this->service->missingProjectSongs($program));
        try {
            $this->service->addItem($program, ['type' => ProgramItem::TYPE_SONG, 'song_id' => (string) $song->id]);
            $this->fail('Erwartet: Liedpunkt ohne Projekt abgewiesen');
        } catch (ProgramValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->service->changeProject($program, (int) $project->id);

        $this->assertSame((int) $project->id, $program->fresh()?->project_id);
        $this->assertCount(1, $this->service->missingProjectSongs($program->fresh()));
        $this->assertTrue($this->hasEvent($this->logs, 'program.project_changed'));
    }

    public function testDeletingTheProgramRemovesItsItemsAndLogs(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $item = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_BREAK, 'title' => 'Pause']);

        $this->service->delete($program);

        $this->assertNull(Program::find($program->id));
        $this->assertNull(ProgramItem::find($item->id));
        $this->assertTrue($this->hasEvent($this->logs, 'program.deleted'));
    }
}
