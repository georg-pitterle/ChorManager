<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AppSettingController;
use App\Controllers\AttendanceController;
use App\Controllers\AuthController;
use App\Controllers\EvaluationController;
use App\Controllers\EventController;
use App\Controllers\EventTypeController;
use App\Controllers\FinanceAccountController;
use App\Controllers\FinanceController;
use App\Controllers\MailQueueController;
use App\Controllers\NewsletterController;
use App\Controllers\NewsletterTemplateController;
use App\Controllers\PasswordResetController;
use App\Controllers\ProfileController;
use App\Controllers\ProjectController;
use App\Controllers\RegistrationController;
use App\Controllers\SongLibraryController;
use App\Controllers\SponsorController;
use App\Controllers\SponsoringDashboardController;
use App\Controllers\TaskController;
use App\Controllers\VoiceGroupController;
use App\Models\AudienceFilter;
use App\Models\Event;
use App\Models\MailQueue;
use App\Models\Newsletter;
use App\Models\Project;
use App\Models\Role;
use App\Models\Song;
use App\Models\Sponsor;
use App\Models\SubVoice;
use App\Models\Task;
use App\Models\User;
use App\Models\VoiceGroup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\UploadedFile;

/**
 * Jede Seite lässt sich mit echten Daten rendern und bietet ihre wichtigste Aktion an.
 *
 * Rund hundert Tests suchten bisher Bruchstücke im Quelltext der Vorlagen. Eine Seite, die
 * beim Rendern abbricht oder leer bleibt, fiel ihnen nicht auf.
 */
final class PagesRenderFeatureTest extends TestCase
{
    use RendersRealPages;

    /** @var array<string, int> */
    private array $ids = [];

    /** @return iterable<string, array{class-string, string, array<string, string>, string, string}> */
    public static function pages(): iterable
    {
        $post = static fn (string $action): string => '//form[@method="post"][@action="' . $action . '"]';

        yield 'Termine' => [EventController::class, 'index', [], 'Termine', $post('/events')];
        yield 'Termin' => [EventController::class, 'detail', ['id' => 'event'], 'Seitenprobe',
            $post('/events/{event}/notes')];
        yield 'Termin bearbeiten' => [EventController::class, 'edit', ['id' => 'event'], '',
            $post('/events/{event}/update')];
        yield 'Terminarten' => [EventTypeController::class, 'index', [], '', $post('/event-types')];
        yield 'Anwesenheit' => [AttendanceController::class, 'show', ['event_id' => 'event'], '',
            $post('/attendance/{event}')];
        yield 'Anmeldungen' => [RegistrationController::class, 'index', [], '', '//a[@href="/registrations/{event}"]'];
        yield 'Anmeldung' => [RegistrationController::class, 'detail', ['event_id' => 'event'], '',
            '//*[contains(@action, "/registrations/{event}")]'];
        yield 'Auswertung' => [EvaluationController::class, 'index', [], '', '//form[@action="/evaluations"]'];
        yield 'Auswertung Anmeldungen' => [EvaluationController::class, 'registrations', [], '',
            '//*[@data-table-id="evaluations.registrations"]//tbody/tr[contains(., "Seitenprobe")]'];
        yield 'Projekte' => [ProjectController::class, 'index', [], '', $post('/projects/{project}/update')];
        yield 'Projekte für Mitglieder' => [ProjectController::class, 'listForMembers', [], '',
            '//a[@href="/projects/{project}/members"]'];
        yield 'Aufgaben' => [TaskController::class, 'index', ['project_id' => 'project'], '',
            $post('/projects/{project}/tasks')];
        yield 'Aufgabe' => [TaskController::class, 'detail', ['id' => 'task'], '', $post('/tasks/{task}/update')];
        yield 'Repertoire' => [SongLibraryController::class, 'index', [], '', '//a[@href="/song-library/{song}"]'];
        yield 'Neues Lied' => [SongLibraryController::class, 'create', [], '', $post('/song-library/songs')];
        yield 'Lied' => [SongLibraryController::class, 'show', ['id' => 'song'], 'Seitenlied',
            $post('/song-library/songs/{song}/update')];
        yield 'Finanzen' => [FinanceController::class, 'index', [], '', '//*[@id="finances-balance-title"]'];
        yield 'Journal' => [FinanceController::class, 'journal', [], '', '//*[@id="journal-title"]'];
        yield 'Finanzbericht' => [FinanceController::class, 'report', [], '',
            '//*[@id="finance-report-overview-title"]'];
        yield 'Konten' => [FinanceAccountController::class, 'index', [], '', $post('/finances/accounts/save')];
        yield 'Sponsoring' => [SponsoringDashboardController::class, 'index', [], '',
            '//*[@id="sponsoring-followups-title"]'];
        yield 'Sponsoren' => [SponsorController::class, 'index', [], '', '//a[@href="/sponsoring/sponsors/{sponsor}"]'];
        yield 'Sponsor' => [SponsorController::class, 'detail', ['id' => 'sponsor'], 'Seitensponsor',
            $post('/sponsoring/sponsors/{sponsor}')];
        yield 'Newsletter' => [NewsletterController::class, 'index', [], '',
            '//table[@id="newslettersTable"]//tbody/tr[contains(., "Seitenbrief")]'];
        yield 'Neuer Newsletter' => [NewsletterController::class, 'create', [], '', '//form[@action="/newsletters"]'];
        yield 'Newsletter bearbeiten' => [NewsletterController::class, 'edit', ['id' => 'newsletter'], '',
            '//input[@name="title"][@value="Seitenbrief"]'];
        yield 'Newsletter-Vorschau' => [NewsletterController::class, 'preview', ['id' => 'newsletter'], '',
            '//iframe[contains(@src, "/newsletters/{newsletter}/preview-frame")]'];
        yield 'Newsletter-Vorlagen' => [NewsletterTemplateController::class, 'index', [], '',
            '//form[@action="/newsletters/templates"]'];
        yield 'Stimmgruppen' => [VoiceGroupController::class, 'index', [], '', $post('/voice-groups/{group}/sub')];
        yield 'Profil' => [ProfileController::class, 'index', [], '', $post('/profile/password')];
        yield 'Mail-Queue' => [MailQueueController::class, 'index', [], '', '//table[@id="mailQueueTable"]//tbody/tr'];
        yield 'Einstellungen' => [AppSettingController::class, 'index', [], '', $post('/settings')];
    }

    /** @param array<string, string> $args */
    #[DataProvider('pages')]
    public function testThePageRendersWithItsMainAction(
        string $controller,
        string $action,
        array $args,
        string $heading,
        string $mainAction
    ): void {
        $this->createRecords();
        $args = array_map(fn (string $name): string => (string) $this->ids[$name], $args);
        $request = $this->makeRequest('GET', '/');
        foreach ($args as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        $page = $this->page($this->controllerFor($controller, $this->session())->{$action}(
            $request,
            $this->makeResponse(),
            $args
        ));

        $this->assertStringContainsString($heading, $this->textOf($page, '//h1'));
        $this->assertNotSame('', $this->textOf($page, '//h1'));
        foreach ($this->ids as $name => $id) {
            $mainAction = str_replace('{' . $name . '}', (string) $id, $mainAction);
        }
        $this->assertGreaterThan(0, $this->matchCount($page, $mainAction), $mainAction);
        // Eine stehen gebliebene Twig-Klammer oder ein leerer Datumswert wäre hier sichtbar.
        $this->assertSame(0, $this->matchCount($page, '//main//*[contains(text(), "{{")]'));
    }

    /** @return iterable<string, array{class-string, string, string, list<string>}> */
    public static function guestPages(): iterable
    {
        yield 'Anmeldung' => [AuthController::class, 'showLogin', '/login', ['email', 'password']];
        yield 'Einrichtung' => [AuthController::class, 'showSetup', '/setup',
            ['first_name', 'last_name', 'email', 'password']];
        yield 'Passwort vergessen' => [PasswordResetController::class, 'showForgotForm', '/forgot-password', ['email']];
    }

    /** @param list<string> $fields */
    #[DataProvider('guestPages')]
    public function testTheGuestPageOffersItsForm(string $controller, string $action, string $target, array $fields): void
    {
        if ($action === 'showSetup') {
            // Die Einrichtung öffnet sich nur, solange niemand angelegt ist.
            User::query()->delete();
        } else {
            $this->person('Vorhanden');
        }

        $page = $this->page($this->controllerFor($controller, [])->{$action}(
            $this->makeRequest('GET', $target),
            $this->makeResponse()
        ));

        foreach ($fields as $field) {
            $input = '//form[@method="post"][@action="' . $target . '"]//input[@name="' . $field . '"]';
            $this->assertSame(1, $this->matchCount($page, $input), $field);
        }
    }

    /** Adresse und Token reisen aus der Mail durch das Formular; fehlt eines, scheitert das Speichern. */
    public function testTheResetFormCarriesTokenAndAddress(): void
    {
        $page = $this->page($this->controllerFor(PasswordResetController::class, [])->showResetForm(
            $this->makeRequest('GET', '/reset-password', [], ['token' => 'abc123', 'email' => 'Wer@example.test']),
            $this->makeResponse()
        ));

        $input = '//form[@method="post"][@action="/reset-password"]//input[@name="%s"]';
        $this->assertSame('abc123', $this->textOf($page, sprintf($input, 'token') . '/@value'));
        $this->assertSame('wer@example.test', $this->textOf($page, sprintf($input, 'email') . '/@value'));
        $this->assertSame(1, $this->matchCount($page, sprintf($input, 'password')));
        $this->assertSame(1, $this->matchCount($page, sprintf($input, 'password_confirm')));
    }

    public function testTheImportPreviewListsTheStatementForSelection(): void
    {
        $this->createRecords();
        $path = (string) tempnam(sys_get_temp_dir(), 'statement');
        copy(dirname(__DIR__) . '/Fixtures/bank_statement_sample.csv', $path);

        try {
            $page = $this->page($this->controllerFor(FinanceController::class, $this->session())->importPreview(
                $this->makeRequest('POST', '/finances/import/preview')->withUploadedFiles([
                    'statement' => new UploadedFile($path, 'auszug.csv', null, (int) filesize($path), UPLOAD_ERR_OK),
                ]),
                $this->makeResponse()
            ));
        } finally {
            unlink($path);
        }

        $form = '//form[@method="post"][@action="/finances/import/confirm"]';
        $this->assertGreaterThan(0, $this->matchCount($page, $form . '//input[@name="selected[]"]'));
        $this->assertSame(1, $this->matchCount($page, '//form[@action="/finances/import/cancel"]'));
    }

    /** `<input type="date">` nimmt nur JJJJ-MM-TT; in jedem anderen Format bliebe das Feld leer. */
    public function testProjectDatesAreReadableInTheListAndValidInTheForm(): void
    {
        $this->createRecords();
        $open = Project::create(['name' => 'Ohne Ende ' . bin2hex(random_bytes(3))]);

        $page = $this->page($this->controllerFor(ProjectController::class, $this->session())->index(
            $this->makeRequest('GET', '/projects'),
            $this->makeResponse()
        ));

        $form = '//form[@action="/projects/' . $this->ids['project'] . '/update"]';
        $this->assertSame('2031-02-03', $this->textOf($page, $form . '//input[@name="start_date"]/@value'));
        $this->assertSame('2031-11-12', $this->textOf($page, $form . '//input[@name="end_date"]/@value'));
        $row = '//tr[td[@data-label="Projektname"][normalize-space()="%s"]]/td[@data-label="%s"]';
        $this->assertSame('03.02.2031', $this->textOf($page, sprintf($row, 'Seitenprojekt', 'Startdatum')));
        $this->assertSame('12.11.2031', $this->textOf($page, sprintf($row, 'Seitenprojekt', 'Enddatum')));
        $this->assertSame('-', $this->textOf($page, sprintf($row, $open->name, 'Enddatum')));
    }

    public function testTheTaskListCountsComments(): void
    {
        $this->createRecords();
        $quiet = Task::create(['name' => 'Ohne Kommentar'] + $this->taskData());
        foreach (['Erster', 'Zweiter'] as $text) {
            Task::findOrFail($this->ids['task'])->comments()->create([
                'user_id' => $this->ids['actor'],
                'entity_type' => Task::ENTITY_TYPE,
                'comment' => $text,
            ]);
        }

        $page = $this->page($this->controllerFor(TaskController::class, $this->session())->index(
            $this->makeRequest('GET', '/'),
            $this->makeResponse(),
            ['project_id' => (string) $this->ids['project']]
        ));

        $badge = '//tr[.//a[@href="/tasks/%d"]]//*[contains(@title, "Kommentare")]';
        $this->assertSame('2', $this->textOf($page, sprintf($badge, $this->ids['task'])));
        $this->assertSame(0, $this->matchCount($page, sprintf($badge, $quiet->id)));
    }

    /** @return array<string, mixed> */
    private function session(): array
    {
        return ['user_id' => $this->ids['actor'], 'role_level' => 100, 'voice_group_ids' => [$this->ids['group']]]
            + array_fill_keys(Role::PERMISSIONS, true);
    }

    /** @return array<string, mixed> */
    private function taskData(): array
    {
        return [
            'project_id' => $this->ids['project'],
            'description' => '<p>Text</p>',
            'status' => Task::STATUS_OPEN,
            'priority' => Task::PRIORITY_MEDIUM,
            'created_by' => $this->ids['actor'],
        ];
    }

    private function createRecords(): void
    {
        $settings = $this->container->get('settings');
        $settings['modules'] = array_fill_keys(array_keys($settings['modules']), true);
        $this->container->set('settings', $settings);

        $actor = $this->person('Seitenleitung');
        $group = VoiceGroup::create(['name' => 'Alt ' . bin2hex(random_bytes(3))]);
        SubVoice::create(['name' => 'Alt 1', 'voice_group_id' => $group->id]);
        $actor->voiceGroups()->attach($group->id);
        $project = Project::create([
            'name' => 'Seitenprojekt', 'start_date' => '2031-02-03', 'end_date' => '2031-11-12',
        ]);
        $actor->projects()->attach($project->id);
        $event = Event::create([
            'title' => 'Seitenprobe',
            'starts_at' => date('Y-m-d 19:00:00', strtotime('+3 days')),
            'ends_at' => date('Y-m-d 21:00:00', strtotime('+3 days')),
            'registration_enabled' => true,
            'attendance_required' => true,
        ]);
        AudienceFilter::create(['event_id' => $event->id]);
        $this->ids = ['actor' => (int) $actor->id, 'group' => (int) $group->id, 'project' => (int) $project->id];
        MailQueue::create([
            'mail_type' => MailQueue::MAIL_TYPE_INVITATION,
            'recipient_email' => 'seite@example.test',
            'subject' => 'Einladung',
            'body_html' => '<p>Text</p>',
            'status' => MailQueue::STATUS_QUEUED,
        ]);
        $this->ids += [
            'event' => (int) $event->id,
            'task' => (int) Task::create(['name' => 'Seitenaufgabe'] + $this->taskData())->id,
            'song' => (int) Song::create(['title' => 'Seitenlied'])->id,
            'sponsor' => (int) Sponsor::create(['name' => 'Seitensponsor', 'type' => 'organization'])->id,
            'newsletter' => (int) Newsletter::create([
                'title' => 'Seitenbrief',
                'content_html' => '<p>Inhalt</p>',
                'status' => Newsletter::STATUS_DRAFT,
                'created_by' => $actor->id,
            ])->id,
        ];
    }
}
