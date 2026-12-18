<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ProgramController;
use App\Models\Program;
use App\Models\ProgramItem;
use App\Queries\ProgramQuery;
use App\Services\Pdf\TcLibPdfCanvas;
use App\Services\Programs\ProgramPdfService;
use App\Services\Programs\ProgramService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Tests\Unit\Bootstrap;

/**
 * Die Seiten der Konzertprogramme über den Controller und die echten Vorlagen.
 */
final class ProgramControllerFeatureTest extends TestCase
{
    use ProgramFixtures;
    use TestHttpHelpers;
    use TwigViewStubs;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        $_SESSION = $this->programSession($this->makeProgramManager());
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $_SESSION = [];
        parent::tearDown();
    }

    public function testTheCreateFormPreselectsTheOnlyAudienceProject(): void
    {
        $project = $this->makeProgramProject('Frühjahr');
        $this->makeProgramProject('Herbst');
        $event = $this->makeProgramEvent([$project]);

        $html = $this->body($this->controller()->createForm(
            $this->makeRequest('GET', '/programs/create')->withQueryParams(['event_id' => (string) $event->id]),
            $this->makeResponse()
        ));

        $this->assertMatchesRegularExpression('/<option value="' . $project->id . '"\s+selected>/', $html);
        $this->assertStringContainsString((string) $event->title, $html);
    }

    public function testTheCreateFormForAnEventWithProgramLeadsToTheProgram(): void
    {
        $event = $this->makeProgramEvent();
        $program = $this->makeProgram($event, null);

        $response = $this->controller()->createForm(
            $this->makeRequest('GET', '/programs/create')->withQueryParams(['event_id' => (string) $event->id]),
            $this->makeResponse()
        );

        $this->assertRedirect($response, '/programs/' . $program->id);
    }

    public function testCreatingRedirectsToTheNewProgram(): void
    {
        $project = $this->makeProgramProject();
        $event = $this->makeProgramEvent([$project]);

        $response = $this->controller()->create(
            $this->makeRequest('POST', '/programs', [
                'event_id' => (string) $event->id,
                'project_id' => (string) $project->id,
                'start' => ProgramService::START_EMPTY,
            ]),
            $this->makeResponse()
        );

        $program = Program::where('event_id', $event->id)->firstOrFail();
        $this->assertRedirect($response, '/programs/' . $program->id);
    }

    public function testARejectedCreateReturnsToTheFormWithTheMessage(): void
    {
        $event = $this->makeProgramEvent();

        $response = $this->controller()->create(
            $this->makeRequest('POST', '/programs', ['event_id' => (string) $event->id, 'start' => 'empty']),
            $this->makeResponse()
        );

        $this->assertRedirect($response, '/programs/create?event_id=' . $event->id);
        $this->assertSame('Bitte ein Projekt wählen.', $_SESSION['error'] ?? null);
        $this->assertFalse(Program::where('event_id', $event->id)->exists());
    }

    public function testThePlanningViewShowsTimesLabelsAndHints(): void
    {
        $project = $this->makeProgramProject();
        $abend = $this->makeProgramSong('Abendlied', 210, $project, 'J. Rheinberger');
        $open = $this->makeProgramSong('Offen', null, $project);
        $this->makeProgramSong('Fehlt A', 60, $project);
        $this->makeProgramSong('Fehlt B', 60, $project);
        $gone = $this->makeProgramSong('Weg', 60, $project);
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SONG, 'song_id' => $abend->id, 'title' => 'x']);
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'Begrüßung', 'duration_seconds' => 120]);
        $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => $open->id,
            'title' => 'x',
            'performers' => 'Chor XY',
        ]);
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SONG, 'song_id' => $gone->id, 'title' => 'Weg alt']);
        $gone->delete();

        $html = $this->body($this->show($program));

        $this->assertStringContainsString('Rede/Moderation', $html);
        $this->assertStringContainsString('Dauer fehlt', $html);
        $this->assertStringContainsString('19:30', $html);
        $this->assertStringContainsString('19:34', $html);
        $this->assertStringContainsString('19:36', $html);
        $this->assertStringContainsString('· Chor XY', $html);
        $this->assertStringContainsString('Lied gelöscht', $html);
        $this->assertStringContainsString('Weg alt', $html);
        $this->assertStringContainsString('2 Projektlieder fehlen im Programm', $html);
        $text = preg_replace('/\s+/', ' ', strip_tags($html));
        $this->assertMatchesRegularExpression('/Gesamt: 6 min · 2 Punkte ohne Dauer/u', (string) $text);
    }

    public function testTimesAfterAGapAreEstimatedAndTheGapIsNamed(): void
    {
        $project = $this->makeProgramProject();
        $open = $this->makeProgramSong('Offen', null, $project);
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'Begrüßung', 'duration_seconds' => 210]);
        $gap = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SONG, 'song_id' => $open->id, 'title' => 'x']);
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_BREAK, 'title' => 'Pause', 'duration_seconds' => 900]);

        $html = $this->body($this->show($program));

        // Die Pause beginnt geschätzt um 19:34, weil vor ihr ein Lied ohne Länge steht.
        $this->assertMatchesRegularExpression('/program-item-start[^"]*is-estimated[^>]*>\s*≈\s*19:34/u', $html);
        $this->assertStringContainsString('3:30 min', $html);
        $this->assertStringContainsString('15 min', $html);
        $this->assertStringNotContainsString('>15:00<', $html);
        $this->assertStringContainsString('Dauer fehlt', $html);
        $this->assertStringContainsString('href="#program-item-' . $gap->id . '"', $html);
        $this->assertStringContainsString('id="program-item-' . $gap->id . '"', $html);
        $this->assertStringContainsString('data-start="19:30"', $html);
        $this->assertStringContainsString('data-duration="900"', $html);
    }

    public function testTheSongEditorOffersTheRepertoireDurationOnlyWithTheRight(): void
    {
        $project = $this->makeProgramProject();
        $song = $this->makeProgramSong('Abendlied', 210, $project);
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $item = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SONG, 'song_id' => $song->id, 'title' => 'x']);

        $without = $this->body($this->show($program));
        $this->assertMatchesRegularExpression('/id="item-' . $item->id . '-duration"[^>]*value=""/', $without);
        $this->assertStringContainsString('data-song-duration="0"', $without);
        $this->assertStringContainsString('Die Länge kommt aus dem Repertoire', $without);

        $_SESSION['can_manage_song_library'] = true;
        $with = $this->body($this->show($program));
        $this->assertMatchesRegularExpression('/id="item-' . $item->id . '-duration"[^>]*value="3:30"/', $with);
        $this->assertStringContainsString('data-song-duration="1"', $with);
        $this->assertMatchesRegularExpression('/<option value="' . $song->id . '"[^>]*data-duration="210"/', $with);
        $this->assertMatchesRegularExpression(
            '/name="duration_song_id" value="' . $song->id . '"/',
            $with,
            'Das Formular sagt, zu welchem Lied der Wert gehört.'
        );
        $this->assertStringContainsString('name="duration_original" value="3:30"', $with);
        $this->assertStringContainsString('aria-describedby="item-' . $item->id . '-song-help"', $without);
    }

    public function testSavingASongItemWritesTheDurationOnlyWithTheRepertoireRight(): void
    {
        $project = $this->makeProgramProject();
        $song = $this->makeProgramSong('Abendlied', 210, $project);
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $item = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SONG, 'song_id' => $song->id, 'title' => 'x']);
        $save = fn(): mixed => $this->controller()->updateItem(
            $this->makeRequest('POST', '/programs/' . $program->id . '/items/' . $item->id, [
                'type' => ProgramItem::TYPE_SONG,
                'song_id' => (string) $song->id,
                'duration' => '4:10',
                'duration_original' => '3:30',
                'duration_song_id' => (string) $song->id,
            ]),
            $this->makeResponse(),
            ['id' => (string) $program->id, 'itemId' => (string) $item->id]
        );

        $save();
        $this->assertSame(210, (int) $song->fresh()->duration_seconds);

        $_SESSION['can_manage_song_library'] = true;
        $save();
        $this->assertSame(250, (int) $song->fresh()->duration_seconds);
    }

    public function testAProgramWithoutProjectAsksForANewOne(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), null);

        $html = $this->body($this->show($program));

        $this->assertStringContainsString('Projekt gelöscht – bitte neu wählen', $html);
    }

    public function testAForeignItemAnswersNotFoundAndStaysUnchanged(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $other = $this->makeProgram($this->makeProgramEvent(), null);
        $foreign = $this->makeProgramItem($other, ['type' => ProgramItem::TYPE_BREAK, 'title' => 'Pause']);
        $args = ['id' => (string) $program->id, 'itemId' => (string) $foreign->id];

        $update = $this->controller()->updateItem(
            $this->makeRequest('POST', '/programs/' . $program->id . '/items/' . $foreign->id, [
                'type' => ProgramItem::TYPE_BREAK,
                'title' => 'Geändert',
            ]),
            $this->makeResponse(),
            $args
        );
        $delete = $this->controller()->deleteItem(
            $this->makeRequest('POST', '/programs/' . $program->id . '/items/' . $foreign->id . '/delete'),
            $this->makeResponse(),
            $args
        );

        $this->assertSame(404, $update->getStatusCode());
        $this->assertSame(404, $delete->getStatusCode());
        $this->assertSame('Pause', ProgramItem::find($foreign->id)?->title);
    }

    public function testAMissingProgramAnswersNotFound(): void
    {
        $response = $this->controller()->show(
            $this->makeRequest('GET', '/programs/999999'),
            $this->makeResponse(),
            ['id' => '999999']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testAddingAnItemRedirectsBackToThePlanningView(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());

        $response = $this->controller()->addItem(
            $this->makeRequest('POST', '/programs/' . $program->id . '/items', [
                'type' => ProgramItem::TYPE_BREAK,
                'title' => 'Pause',
                'duration' => '20',
                'show_in_booklet' => '1',
            ]),
            $this->makeResponse(),
            ['id' => (string) $program->id]
        );

        $this->assertRedirect($response, '/programs/' . $program->id);
        $this->assertSame(1200, $program->items()->value('duration_seconds'));
    }

    public function testAnInvalidItemShowsTheMessage(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());

        $this->controller()->addItem(
            $this->makeRequest('POST', '/programs/' . $program->id . '/items', ['type' => ProgramItem::TYPE_BREAK]),
            $this->makeResponse(),
            ['id' => (string) $program->id]
        );

        $this->assertSame('Bitte einen Titel angeben.', $_SESSION['error'] ?? null);
        $this->assertSame(0, $program->items()->count());
    }

    public function testReorderAnswersNoContentOrUnprocessable(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $a = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'A']);
        $b = $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_BREAK, 'title' => 'B']);
        $foreign = $this->makeProgramItem($this->makeProgram($this->makeProgramEvent(), null), [
            'type' => ProgramItem::TYPE_BREAK,
            'title' => 'C',
        ]);

        $rejected = $this->reorder($program, [(int) $b->id, (int) $foreign->id]);
        $accepted = $this->reorder($program, [(int) $b->id, (int) $a->id]);

        $this->assertSame(422, $rejected->getStatusCode());
        $this->assertSame(
            'Die Reihenfolge passt nicht mehr zum Programm. Bitte die Seite neu laden.',
            $_SESSION['error'] ?? null
        );
        $this->assertSame(204, $accepted->getStatusCode());
        $this->assertSame([(int) $b->id, (int) $a->id], $program->items()->pluck('id')->map('intval')->all());
    }

    public function testTheEditorOfAFlaggedSongItemKeepsItsSongSelected(): void
    {
        $project = $this->makeProgramProject();
        $kept = $this->makeProgramSong('Bleibt', 60, $project);
        $removed = $this->makeProgramSong('Entfernt', 60, $project);
        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);
        $this->makeProgramItem($program, [
            'type' => ProgramItem::TYPE_SONG,
            'song_id' => $removed->id,
            'title' => (string) $removed->title,
        ]);
        \App\Models\ProjectSongAssignment::where('song_id', $removed->id)->delete();

        $html = $this->body($this->show($program));

        $this->assertMatchesRegularExpression(
            '~<option value="' . $removed->id . '"[^>]*\sselected>\s*' . preg_quote((string) $removed->title, '~')
                . ' \(nicht mehr im Projekt\)\s*</option>~',
            $html
        );
        $this->assertStringContainsString('<option value="' . $kept->id . '"', $html);
    }

    public function testAppendingSongsAndChangingTheProjectRedirectBack(): void
    {
        $project = $this->makeProgramProject();
        $song = $this->makeProgramSong('Abendlied', 210, $project);
        $program = $this->makeProgram($this->makeProgramEvent(), null);

        $changed = $this->controller()->changeProject(
            $this->makeRequest('POST', '/programs/' . $program->id . '/project', ['project_id' => (string) $project->id]),
            $this->makeResponse(),
            ['id' => (string) $program->id]
        );
        $appended = $this->controller()->appendSongs(
            $this->makeRequest('POST', '/programs/' . $program->id . '/songs', ['song_ids' => [(string) $song->id]]),
            $this->makeResponse(),
            ['id' => (string) $program->id]
        );

        $this->assertRedirect($changed, '/programs/' . $program->id);
        $this->assertRedirect($appended, '/programs/' . $program->id);
        $this->assertSame([(int) $song->id], $program->items()->pluck('song_id')->map('intval')->all());
    }

    public function testDeletingTheProgramReturnsToTheOverview(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());

        $response = $this->controller()->delete(
            $this->makeRequest('POST', '/programs/' . $program->id . '/delete'),
            $this->makeResponse(),
            ['id' => (string) $program->id]
        );

        $this->assertRedirect($response, '/programs');
        $this->assertNull(Program::find($program->id));
    }

    public function testTheOverviewListsUpcomingAndOnRequestPastPrograms(): void
    {
        $upcoming = $this->makeProgram($this->makeProgramEvent([], false, 'Zukunftskonzert'), $this->makeProgramProject());
        $pastEvent = $this->makeProgramEvent([], false, 'Altkonzert');
        $pastEvent->update(['starts_at' => '2020-05-01 19:00:00', 'ends_at' => '2020-05-01 21:00:00']);
        $this->makeProgram($pastEvent, null);

        $default = $this->body($this->controller()->index($this->makeRequest('GET', '/programs'), $this->makeResponse()));
        $past = $this->body($this->controller()->index(
            $this->makeRequest('GET', '/programs')->withQueryParams(['past' => '1']),
            $this->makeResponse()
        ));

        $this->assertStringContainsString((string) $upcoming->event?->title, $default);
        $this->assertStringNotContainsString((string) $pastEvent->title, $default);
        $this->assertStringContainsString((string) $pastEvent->title, $past);
    }

    public function testBothPdfExportsAnswerWithAPdfDownload(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'Begrüßung']);

        foreach (['planningPdf' => 'planung', 'bookletPdf' => 'programmheft'] as $action => $kind) {
            $response = $this->controller()->{$action}(
                $this->makeRequest('GET', '/programs/' . $program->id . '/x.pdf'),
                $this->makeResponse(),
                ['id' => (string) $program->id]
            );

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('application/pdf', $response->getHeaderLine('Content-Type'));
            $this->assertStringStartsWith('%PDF', (string) $response->getBody());
            $disposition = $response->getHeaderLine('Content-Disposition');
            $this->assertStringStartsWith('attachment; filename="programm-2027-03-14-', $disposition);
            $this->assertStringContainsString('-' . $kind . '.pdf"', $disposition);
        }

        $missing = $this->controller()->bookletPdf(
            $this->makeRequest('GET', '/programs/999999/booklet.pdf'),
            $this->makeResponse(),
            ['id' => '999999']
        );
        $this->assertSame(404, $missing->getStatusCode());
    }

    public function testThePlanningViewOffersExportsAndTheBookletText(): void
    {
        $program = $this->makeProgram($this->makeProgramEvent(), $this->makeProgramProject());
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_SPEECH, 'title' => 'Begrüßung']);
        $this->makeProgramItem($program, ['type' => ProgramItem::TYPE_CHANGEOVER, 'title' => 'Podest raus']);

        $html = $this->body($this->show($program));

        $this->assertStringContainsString('/programs/' . $program->id . '/planning.pdf', $html);
        $this->assertStringContainsString('/programs/' . $program->id . '/booklet.pdf', $html);
        $this->assertSame(1, preg_match('~<textarea[^>]*id="program-booklet-text"[^>]*>(.*?)</textarea>~s', $html, $match));
        $this->assertStringContainsString('Begrüßung', $match[1]);
        $this->assertStringNotContainsString('Podest raus', $match[1]);
    }

    /**
     * @param list<int> $ids
     */
    private function reorder(Program $program, array $ids): ResponseInterface
    {
        return $this->controller()->reorder(
            $this->makeRequest('POST', '/programs/' . $program->id . '/reorder', [
                'item_ids' => array_map('strval', $ids),
            ]),
            $this->makeResponse(),
            ['id' => (string) $program->id]
        );
    }

    private function show(Program $program): ResponseInterface
    {
        return $this->controller()->show(
            $this->makeRequest('GET', '/programs/' . $program->id),
            $this->makeResponse(),
            ['id' => (string) $program->id]
        );
    }

    private function body(ResponseInterface $response): string
    {
        $this->assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    private function controller(): ProgramController
    {
        return new ProgramController(
            $this->createAppTwig('/programs'),
            new ProgramService(new NullLogger()),
            new ProgramQuery(),
            new ProgramPdfService(new TcLibPdfCanvas())
        );
    }
}
