<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\EvaluationController;
use App\Models\Attendance;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Project;
use App\Models\User;
use App\Models\VoiceGroup;
use App\Navigation\NavigationBuilder;
use App\Navigation\NavigationContext;
use App\Util\PasswordHasher;
use Carbon\Carbon;
use Dotenv\Dotenv;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * Real behavioral coverage for EvaluationController::registrations()
 * (Task 11): occupancy per voice group, response rate, and the past-event
 * attendance comparison, on top of a real test database.
 *
 * The eligibility population used for the response-rate denominator must be
 * IDENTICAL to the one already used by RegistrationController (active
 * users, restricted to project members for project-bound events) — a
 * divergent second definition here would reproduce the exact class of bug
 * fixed for RegistrationController::index() (a negative/over-100% counter
 * caused by numerator and denominator using different filters).
 */
class RegistrationEvaluationFeatureTest extends TestCase
{
    use AudienceFixtures;
    use TestHttpHelpers;
    use TwigViewStubs;
    use BuildsControllers;

    private static ?Capsule $capsule = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (self::$capsule !== null) {
            return;
        }

        $envPath = dirname(__DIR__, 2) . '/.env';
        if (file_exists($envPath)) {
            Dotenv::createImmutable(dirname(__DIR__, 2))->safeLoad();
        }

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'mysql',
            'host' => $_ENV['DB_HOST'] ?? $_SERVER['DB_HOST'] ?? 'db',
            'database' => $_ENV['DB_DATABASE'] ?? $_SERVER['DB_DATABASE'] ?? 'db',
            'username' => $_ENV['DB_USERNAME'] ?? $_SERVER['DB_USERNAME'] ?? 'db',
            'password' => $_ENV['DB_PASSWORD'] ?? $_SERVER['DB_PASSWORD'] ?? 'db',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        self::$capsule = $capsule;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];

        self::$capsule?->connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = self::$capsule?->connection();
        if ($connection !== null && $connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $_SESSION = [];

        parent::tearDown();
    }

    public function testRegistrationEvaluationStructureExists(): void
    {
        $this->assertFileExists(dirname(__DIR__) . '/../templates/evaluations/registrations.twig');

        $routes = file_get_contents(dirname(__DIR__) . '/../src/Routes.php');
        $this->assertIsString($routes);
        $this->assertStringContainsString("'/evaluations/registrations'", $routes);

        $nav = file_get_contents(dirname(__DIR__) . '/../src/Navigation/NavigationBuilder.php');
        $this->assertIsString($nav);

        // Slice out the '/evaluations/registrations' entry itself so the gate assertion below
        // can only pass on its own visibility closure, not the '/registrations' entry, which
        // reuses the identical "$c->module('registration')" token and even shares the label
        // 'Anmeldungen'.
        $entry = $this->extractNavEntry($nav, '/evaluations/registrations');
        $this->assertStringContainsString("\$c->module('registration')", $entry);
    }

    /**
     * Slices the given NavigationBuilder source down to the single nav entry whose 'url' =>
     * matches exactly, from the nearest preceding 'label' => up to (but excluding) the next
     * entry's 'label' =>. Anchoring on 'url' rather than 'label' is deliberate: several nav
     * labels (Termine, Anmeldungen, Newsletter) are reused across two distinct entries, but
     * every entry's url is unique, so this cannot mis-slice into the wrong entry.
     */
    private function extractNavEntry(string $content, string $url): string
    {
        $urlNeedle = "'url' => '{$url}'";
        $urlPos = strpos($content, $urlNeedle);
        $this->assertNotFalse($urlPos, "Nav entry with url '{$url}' not found in NavigationBuilder.");

        $labelPos = strrpos(substr($content, 0, $urlPos), "'label' =>");
        $this->assertNotFalse($labelPos, "No preceding label found for nav entry '{$url}'.");

        $nextLabelPos = strpos($content, "'label' =>", $urlPos);
        $this->assertNotFalse($nextLabelPos, "No following nav entry found after '{$url}'.");

        return substr($content, $labelPos, $nextLabelPos - $labelPos);
    }

    public function testRegistrationEvaluationRouteIsFeatureGated(): void
    {
        $routes = file_get_contents(dirname(__DIR__) . '/../src/Routes.php');
        $this->assertIsString($routes);

        $gatePos = strpos($routes, "if (\$settings['modules']['registration'] ?? false) {");
        $this->assertNotFalse($gatePos);

        $routePos = strpos($routes, "'/evaluations/registrations'");
        $this->assertNotFalse($routePos);
        $this->assertGreaterThan($gatePos, $routePos);
    }

    public function testMatrixGroupsByVoiceGroupAndExcludesIneligibleRegistrationsFromNumeratorAndDenominator(): void
    {
        $fixture = $this->createUpcomingEventFixture();

        // Compute the exact voice-group column order the controller itself
        // will compute, inside the same transaction, so the assertions
        // below are independent of whatever voice groups already exist in
        // the (seeded) test database.
        $voiceGroupNames = VoiceGroup::orderBy('id')->pluck('name')->all();
        $voiceGroupNames[] = 'Ohne Stimmgruppe';
        $sopranIndex = array_search($fixture['sopran']->name, $voiceGroupNames, true);
        $altIndex = array_search($fixture['alt']->name, $voiceGroupNames, true);

        // Die Auswertung filtert nach Zielgruppe; diese Tests prüfen die Zahlen,
        // nicht die Sichtbarkeit, und laufen daher mit dem vollen Recht.
        $_SESSION['can_manage_attendance_all'] = true;

        $controller = $this->evaluationController(['view' => $this->createTwig()]);
        $request = $this->makeRequest('GET', '/evaluations/registrations');
        $response = $controller->registrations($request, $this->makeResponse());
        $body = (string) $response->getBody();

        $cells = $this->extractRowCells($body, $fixture['event']->title, count($voiceGroupNames));

        // Sopran: one "yes" (yesUser1) and one "maybe" (maybeUser).
        $this->assertSame(1, (int) trim($cells[$sopranIndex]), 'Sopran yes-count mismatch');
        $this->assertStringContainsString('(1)', $cells[$sopranIndex], 'Sopran maybe-count must render as (1)');

        // Alt: one "yes" (yesUser2).
        $this->assertSame(1, (int) trim($cells[$altIndex]), 'Alt yes-count mismatch');

        $totalYesCell = (int) trim($cells[count($voiceGroupNames)]);
        $responseRateCell = trim($cells[count($voiceGroupNames) + 1]);

        // Pre-fix risk: if the numerator (answered/yes registrations) is
        // read from *all* registrations on the event while the denominator
        // (eligible users) is filtered to active project members, the
        // inactive user's and the removed-from-project user's "yes"
        // registrations would inflate total_yes to 4 and push the response
        // rate above 100%.
        $this->assertSame(2, $totalYesCell, 'total_yes must only count the two eligible "yes" registrations');
        $this->assertSame('75 %', $responseRateCell, 'response rate must be 3 answered / 4 eligible = 75%');

        $this->assertStringNotContainsString($fixture['inactive']->last_name, $body);
        $this->assertStringNotContainsString($fixture['nonMember']->last_name, $body);
    }

    public function testEveryRenderedRowCellsSumToTotalYesAndResponseRateNeverExceeds100(): void
    {
        $fixture = $this->createUpcomingEventFixture();

        $voiceGroupNames = VoiceGroup::orderBy('id')->pluck('name')->all();
        $voiceGroupNames[] = 'Ohne Stimmgruppe';

        // Die Auswertung filtert nach Zielgruppe; diese Tests prüfen die Zahlen,
        // nicht die Sichtbarkeit, und laufen daher mit dem vollen Recht.
        $_SESSION['can_manage_attendance_all'] = true;

        $controller = $this->evaluationController(['view' => $this->createTwig()]);
        $request = $this->makeRequest('GET', '/evaluations/registrations');
        $response = $controller->registrations($request, $this->makeResponse());
        $body = (string) $response->getBody();

        $cells = $this->extractRowCells($body, $fixture['event']->title, count($voiceGroupNames));

        $sumOfCellYes = 0;
        for ($i = 0; $i < count($voiceGroupNames); $i++) {
            $sumOfCellYes += (int) trim($cells[$i]);
        }
        $totalYesCell = (int) trim($cells[count($voiceGroupNames)]);
        $responseRatePercent = (int) trim($cells[count($voiceGroupNames) + 1]);

        $this->assertSame($sumOfCellYes, $totalYesCell, 'sum of per-voice-group yes cells must equal total_yes');
        $this->assertLessThanOrEqual(100, $responseRatePercent, 'response rate must never exceed 100%');
        $this->assertGreaterThanOrEqual(0, $responseRatePercent, 'response rate must never be negative');
    }

    public function testIncludePastQueryParamTogglesPastEventsVisibility(): void
    {
        // "Alle Mitglieder" trifft nur vorhandene Personen - ohne Anmeldung sieht man nichts.
        $_SESSION['user_id'] = (int) $this->createUser('task11-session-0', 'Sitzung')->id;
        $pastEvent = Event::create([
            'title' => 'Vergangener Anmeldetermin Task11',
            'starts_at' => Carbon::now()->subDays(5),
            'ends_at' => Carbon::now()->subDays(5)->addHours(2),
            'registration_enabled' => true,
            'attendance_required' => false,
        ]);
        $this->openToEveryone($pastEvent);

        $controller = $this->evaluationController(['view' => $this->createTwig()]);

        $defaultResponse = $controller->registrations(
            $this->makeRequest('GET', '/evaluations/registrations'),
            $this->makeResponse()
        );
        $defaultBody = (string) $defaultResponse->getBody();
        $this->assertStringNotContainsString($pastEvent->title, $defaultBody);

        $includePastResponse = $controller->registrations(
            $this->makeRequest('GET', '/evaluations/registrations', [], ['include_past' => '1']),
            $this->makeResponse()
        );
        $includePastBody = (string) $includePastResponse->getBody();
        $this->assertStringContainsString($pastEvent->title, $includePastBody);
    }

    /**
     * Die Auswertung darf keine Termine offenlegen, die der Nutzer auf der
     * Terminseite gar nicht sehen darf - sonst verrät sie Titel, Datum und
     * Zusagen etwa einer Vorstandsklausur an jedes eingeloggte Mitglied.
     */
    public function testRegistrationEvaluationHidesEventsOutsideTheOwnAudience(): void
    {
        $suffix = uniqid();
        $outsider = $this->createUser('reg-eval-outsider-' . $suffix, 'Auswertung-Aussen');
        $closedProject = Project::create(['name' => 'Geschlossenes Projekt Task11 ' . $suffix]);

        $restricted = Event::create([
            'title' => 'Vorstandsklausur Task11 ' . $suffix,
            'starts_at' => Carbon::now()->addDays(4),
            'ends_at' => Carbon::now()->addDays(4)->addHours(2),
            'registration_enabled' => true,
            'attendance_required' => false,
        ]);
        $this->giveAudience('event_id', (int) $restricted->id, ['project' => [(int) $closedProject->id]]);

        // Ohne Zielgruppen-Quelle gilt ein Termin für alle - der muss sichtbar bleiben.
        $open = Event::create([
            'title' => 'Offene Probe Task11 ' . $suffix,
            'starts_at' => Carbon::now()->addDays(5),
            'ends_at' => Carbon::now()->addDays(5)->addHours(2),
            'registration_enabled' => true,
            'attendance_required' => false,
        ]);
        $this->openToEveryone($open);

        $controller = $this->evaluationController(['view' => $this->createTwig()]);

        $_SESSION['user_id'] = (int) $outsider->id;
        $_SESSION['can_manage_attendance_all'] = false;
        $body = (string) $controller->registrations(
            $this->makeRequest('GET', '/evaluations/registrations'),
            $this->makeResponse()
        )->getBody();

        $this->assertStringNotContainsString($restricted->title, $body);
        $this->assertStringContainsString($open->title, $body);

        // Wer alle Anwesenheiten verwalten darf, sieht weiterhin jeden Termin.
        $_SESSION['can_manage_attendance_all'] = true;
        $managerBody = (string) $controller->registrations(
            $this->makeRequest('GET', '/evaluations/registrations'),
            $this->makeResponse()
        )->getBody();

        $this->assertStringContainsString($restricted->title, $managerBody);
    }

    /**
     * Auch die Historie über ?include_past=1 darf keine fremden Termine zeigen.
     */
    public function testRegistrationEvaluationHidesPastEventsOutsideTheOwnAudience(): void
    {
        $suffix = uniqid();
        $outsider = $this->createUser('reg-eval-outsider-past-' . $suffix, 'Auswertung-Aussen-Alt');
        $closedProject = Project::create(['name' => 'Geschlossenes Altprojekt Task11 ' . $suffix]);

        $restricted = Event::create([
            'title' => 'Alte Vorstandsklausur Task11 ' . $suffix,
            'starts_at' => Carbon::now()->subDays(9),
            'ends_at' => Carbon::now()->subDays(9)->addHours(2),
            'registration_enabled' => true,
            'attendance_required' => false,
        ]);
        $this->giveAudience('event_id', (int) $restricted->id, ['project' => [(int) $closedProject->id]]);

        $_SESSION['user_id'] = (int) $outsider->id;
        $_SESSION['can_manage_attendance_all'] = false;

        $controller = $this->evaluationController(['view' => $this->createTwig()]);
        $body = (string) $controller->registrations(
            $this->makeRequest('GET', '/evaluations/registrations', [], ['include_past' => '1']),
            $this->makeResponse()
        )->getBody();

        $this->assertStringNotContainsString($restricted->title, $body);
    }

    public function testAttendanceComparisonOnlyAppearsForPastAttendanceRequiredEvents(): void
    {
        // "Alle Mitglieder" trifft nur vorhandene Personen - ohne Anmeldung sieht man nichts.
        $_SESSION['user_id'] = (int) $this->createUser('task11-session-1', 'Sitzung')->id;
        $suffix = uniqid();
        $attendee1 = $this->createUser('reg-eval-att1-' . $suffix, 'Auswertung-Anwesend-Eins');
        $attendee2 = $this->createUser('reg-eval-att2-' . $suffix, 'Auswertung-Anwesend-Zwei');
        $attendee3 = $this->createUser('reg-eval-att3-' . $suffix, 'Auswertung-Entschuldigt');

        $pastRequired = Event::create([
            'title' => 'Vergangene Probe mit Anwesenheitspflicht Task11',
            'starts_at' => Carbon::now()->subDays(3),
            'ends_at' => Carbon::now()->subDays(3)->addHours(2),
            'registration_enabled' => true,
            'attendance_required' => true,
        ]);
        $this->openToEveryone($pastRequired);
        Attendance::create(['event_id' => $pastRequired->id, 'user_id' => $attendee1->id, 'status' => 'present']);
        Attendance::create(['event_id' => $pastRequired->id, 'user_id' => $attendee2->id, 'status' => 'present']);
        Attendance::create(['event_id' => $pastRequired->id, 'user_id' => $attendee3->id, 'status' => 'excused']);

        $pastNotRequired = Event::create([
            'title' => 'Vergangenes Fest ohne Anwesenheitspflicht Task11',
            'starts_at' => Carbon::now()->subDays(4),
            'ends_at' => Carbon::now()->subDays(4)->addHours(2),
            'registration_enabled' => true,
            'attendance_required' => false,
        ]);
        $this->openToEveryone($pastNotRequired);

        $futureRequired = Event::create([
            'title' => 'Kommende Probe mit Anwesenheitspflicht Task11',
            'starts_at' => Carbon::now()->addDays(6),
            'ends_at' => Carbon::now()->addDays(6)->addHours(2),
            'registration_enabled' => true,
            'attendance_required' => true,
        ]);
        $this->openToEveryone($futureRequired);

        $controller = $this->evaluationController(['view' => $this->createTwig()]);
        $response = $controller->registrations(
            $this->makeRequest('GET', '/evaluations/registrations', [], ['include_past' => '1']),
            $this->makeResponse()
        );
        $body = (string) $response->getBody();

        $voiceGroupNames = VoiceGroup::orderBy('id')->pluck('name')->all();
        $voiceGroupNames[] = 'Ohne Stimmgruppe';
        $attendanceIndex = count($voiceGroupNames) + 2;

        $requiredCells = $this->extractRowCells($body, $pastRequired->title, count($voiceGroupNames));
        $this->assertSame(2, (int) trim($requiredCells[$attendanceIndex]), 'past+required event must show present count');

        $notRequiredCells = $this->extractRowCells($body, $pastNotRequired->title, count($voiceGroupNames));
        $this->assertStringContainsString('&mdash;', $notRequiredCells[$attendanceIndex], 'past but not-required event must show dash');

        $futureCells = $this->extractRowCells($body, $futureRequired->title, count($voiceGroupNames));
        $this->assertStringContainsString('&mdash;', $futureCells[$attendanceIndex], 'future event must never show attendance comparison');
    }

    /**
     * Wie die Quote: Ein Termin vergleicht Zusagen und Anwesenheit erst, wenn
     * er vorbei ist - ein heute laufender ganztägiger Termin zeigt noch nichts.
     */
    public function testAttendanceComparisonWaitsUntilTheEventHasEnded(): void
    {
        $_SESSION['user_id'] = (int) $this->createUser('running-session-' . uniqid(), 'Sitzung')->id;
        $attendee = $this->createUser('running-att-' . uniqid(), 'Auswertung-Laufend');

        $running = Event::create([
            'title' => 'Laufender ganztägiger Termin ' . uniqid(),
            'starts_at' => Carbon::today(),
            'ends_at' => Carbon::today()->setTime(23, 59, 59),
            'is_all_day' => true,
            'registration_enabled' => true,
            'attendance_required' => true,
        ]);
        $this->openToEveryone($running);
        Attendance::create(['event_id' => $running->id, 'user_id' => $attendee->id, 'status' => 'present']);

        $body = (string) $this->evaluationController(['view' => $this->createTwig()])->registrations(
            $this->makeRequest('GET', '/evaluations/registrations', [], ['include_past' => '1']),
            $this->makeResponse()
        )->getBody();

        $voiceGroupCount = VoiceGroup::count() + 1;
        $cells = $this->extractRowCells($body, $running->title, $voiceGroupCount);
        $this->assertStringContainsString('&mdash;', $cells[$voiceGroupCount + 2]);
    }

    /**
     * @return array{
     *     project: Project,
     *     event: Event,
     *     sopran: VoiceGroup,
     *     alt: VoiceGroup,
     *     yes1: User,
     *     yes2: User,
     *     maybeUser: User,
     *     openUser: User,
     *     inactive: User,
     *     nonMember: User
     * }
     */
    private function createUpcomingEventFixture(): array
    {
        $suffix = uniqid();

        $project = Project::create([
            'name' => 'Auswertungs-Testprojekt Task11 ' . $suffix,
            'description' => 'Fixture project for registration evaluation tests',
        ]);

        $sopran = VoiceGroup::create(['name' => 'Sopran Test11 ' . $suffix]);
        $alt = VoiceGroup::create(['name' => 'Alt Test11 ' . $suffix]);

        $yes1 = $this->createUser('reg-eval-yes1-' . $suffix, 'Auswertung-Zusage-Eins');
        $yes2 = $this->createUser('reg-eval-yes2-' . $suffix, 'Auswertung-Zusage-Zwei');
        $maybeUser = $this->createUser('reg-eval-maybe-' . $suffix, 'Auswertung-Vielleicht');
        $openUser = $this->createUser('reg-eval-open-' . $suffix, 'Auswertung-Offen');
        $inactive = $this->createUser('reg-eval-inactive-' . $suffix, 'Auswertung-Inaktiv', false);
        $nonMember = $this->createUser('reg-eval-nonmember-' . $suffix, 'Auswertung-Entfernt');

        foreach ([$yes1, $yes2, $maybeUser, $openUser, $inactive] as $member) {
            self::$capsule?->table('project_users')->insert([
                'project_id' => $project->id,
                'user_id' => $member->id,
            ]);
        }
        // $nonMember is deliberately NOT a project member: simulates a user
        // who registered while still a member and was later removed.

        self::$capsule?->table('user_voice_groups')->insert([
            ['user_id' => $yes1->id, 'voice_group_id' => $sopran->id],
            ['user_id' => $maybeUser->id, 'voice_group_id' => $sopran->id],
            ['user_id' => $yes2->id, 'voice_group_id' => $alt->id],
        ]);

        $event = Event::create([
            'title' => 'Projektprobe Auswertung Task11 ' . $suffix,
            'starts_at' => Carbon::now()->addDays(10),
            'ends_at' => Carbon::now()->addDays(10)->addHours(2),
            'registration_enabled' => true,
            'attendance_required' => false,
        ]);

        $this->giveAudience('event_id', (int) $event->id, ['project' => [(int) $project->id]]);

        EventRegistration::create([
            'event_id' => $event->id,
            'user_id' => $yes1->id,
            'status' => EventRegistration::STATUS_YES,
            'updated_by' => $yes1->id,
        ]);
        EventRegistration::create([
            'event_id' => $event->id,
            'user_id' => $yes2->id,
            'status' => EventRegistration::STATUS_YES,
            'updated_by' => $yes2->id,
        ]);
        EventRegistration::create([
            'event_id' => $event->id,
            'user_id' => $maybeUser->id,
            'status' => EventRegistration::STATUS_MAYBE,
            'updated_by' => $maybeUser->id,
        ]);
        // Ineligible registrations that must NOT be counted anywhere:
        EventRegistration::create([
            'event_id' => $event->id,
            'user_id' => $inactive->id,
            'status' => EventRegistration::STATUS_YES,
            'updated_by' => $inactive->id,
        ]);
        EventRegistration::create([
            'event_id' => $event->id,
            'user_id' => $nonMember->id,
            'status' => EventRegistration::STATUS_YES,
            'updated_by' => $nonMember->id,
        ]);

        return [
            'project' => $project,
            'event' => $event,
            'sopran' => $sopran,
            'alt' => $alt,
            'yes1' => $yes1,
            'yes2' => $yes2,
            'maybeUser' => $maybeUser,
            'openUser' => $openUser,
            'inactive' => $inactive,
            'nonMember' => $nonMember,
        ];
    }

    private function createUser(string $emailSuffix, string $lastName, bool $isActive = true): User
    {
        return User::create([
            'first_name' => 'Reg',
            'last_name' => $lastName,
            'email' => $emailSuffix . '@example.test',
            'password' => PasswordHasher::hash('test123'),
            'is_active' => $isActive,
        ]);
    }

    /**
     * Extracts the inner HTML of every `<td class="text-center">` cell in
     * the matrix row for the given event title, in column order (voice
     * groups, then total_yes, then response_rate, then attendance
     * comparison).
     *
     * @return string[]
     */
    private function extractRowCells(string $body, string $eventTitle, int $voiceGroupColumnCount): array
    {
        $pattern = '#<tr>\s*<td[^>]*>\s*<a href="/registrations/\d+"[^>]*>\s*'
            . preg_quote($eventTitle, '/') . '\s*</a>.*?</tr>#s';

        $this->assertMatchesRegularExpression($pattern, $body, 'row for event not found: ' . $eventTitle);
        preg_match($pattern, $body, $rowMatch);

        preg_match_all('#<td class="text-center[^"]*"[^>]*>(.*?)</td>#s', $rowMatch[0], $cellMatches);

        $this->assertCount(
            $voiceGroupColumnCount + 3,
            $cellMatches[1],
            'expected voice-group columns + total_yes + response_rate + attendance_comparison'
        );

        return $cellMatches[1];
    }

    private function createTwig(): Twig
    {
        $twig = new Twig(new FilesystemLoader(dirname(__DIR__, 2) . '/templates'));
        $environment = $twig->getEnvironment();
        $environment->addFilter(new \Twig\TwigFilter(
            'person_name',
            static fn (mixed $person): string => (new \App\Services\NameFormatterService())->formatPerson($person)
        ));
        $environment->addGlobal('session', $_SESSION);
        $environment->addGlobal('current_path', '/evaluations/registrations');
        $environment->addGlobal('app_settings', []);
        // Sobald ein Test user_id setzt, rendert das Layout das Benutzermenü mit.
        $this->registerMailBadgeStub($environment);
        $environment->addFunction(new TwigFunction(
            'asset_path',
            static function (string $path): string {
                return $path;
            }
        ));
        $environment->addFunction(new TwigFunction(
            'navigation',
            static function (string $activeNav = ''): array {
                $settings = ['modules' => ['registration' => true]];
                $context = NavigationContext::fromSession(
                    $_SESSION,
                    $settings,
                    '/evaluations/registrations',
                    $activeNav
                );

                return (new NavigationBuilder())->build($context);
            }
        ));

        return $twig;
    }
}
