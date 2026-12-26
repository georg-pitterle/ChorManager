<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Sponsor;
use App\Models\SponsoringContact;
use App\Models\Task;
use App\Models\User;
use App\Services\Files\FileAccessService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/**
 * Niemand kommt an einen fremden Datensatz, indem er dessen Nummer in die Adresse schreibt.
 *
 * RouteAccessFeatureTest prüft, welches Recht eine Route verlangt. Rund achtzig Routen
 * verlangen keines, weil erst der Controller am Datensatz entscheidet: eigene Aufgabe,
 * freigegebener Ordner, Termin der eigenen Zielgruppe. Vergisst er das, ist die Route offen,
 * und kein Test merkt es.
 *
 * Hier läuft jede Route, die bis zum Controller kommt, durch die echte Anwendung - gegen
 * Datensätze, die einer anderen Person gehören. Zwei Fremde versuchen es: ein Mitglied ohne
 * jedes Recht und eines mit den vier Rechten, die nur für Eigenes gelten.
 *
 * Eine neue Route ist ohne weiteres Zutun dabei. Braucht sie einen Datensatz, der hier fehlt,
 * schlägt der Test an, weil auch die berechtigte Person nichts erreicht.
 */
final class ForeignRecordAccessFeatureTest extends TestCase
{
    use RouteRecordFixtures;
    use TestHttpHelpers;

    /** Diese Rechte wirken nur auf die eigene Stimmgruppe, das eigene Projekt, die eigene Zusage. */
    private const NARROW_RIGHTS = [
        'can_manage_own_voice_group',
        'can_assign_own_voice_group_to_project',
        'can_keep_voice_group_lists',
        'can_create_own_sponsorships',
    ];

    /** Die Adresse nennt eine Hilfeseite, keinen Datensatz. */
    private const NOT_A_RECORD = ['/help/{slug}', '/help/images/{file}'];

    /**
     * Pfad => Datensätze, deren Inhalt dort auch Fremde sehen sollen.
     *
     * @var array<string, list<string>>
     */
    private const VISIBLE_BY_DESIGN = [
        // Wer beitragen darf, sieht den Sponsor samt Zuständigen und zugesagten Leistungen.
        // Vereinbarungsnotiz, Kontaktverlauf, Betrag und Anhänge bleiben verborgen.
        '/sponsoring/sponsors/{id}' => ['sponsor', 'deliverable', 'owner'],
    ];

    protected function setUp(): void
    {
        $this->setUpRouteRecordFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownRouteRecordFixtures();
    }

    public function testStrangersReachNoForeignRecord(): void
    {
        $owner = $this->memberWith('Berechtigt', Role::PERMISSIONS, 100);
        $owner->update(['last_name' => $this->secretFor('owner')]);
        $ownerApp = $this->app();
        $this->createRecords($owner, $ownerApp);
        $strangers = [
            'ohne Recht' => [$this->memberWith('Fremd', [], 0), $this->app()],
            'mit engen Rechten' => [$this->memberWith('Eng', self::NARROW_RIGHTS, 0), $this->app()],
        ];

        $leaks = [];
        $notRefused = [];
        $provesNothing = [];
        $checked = 0;
        foreach ($this->protectedRoutes($ownerApp) as [$method, $path]) {
            foreach ($strangers as $label => [$stranger, $app]) {
                $answer = $this->visit($app, $stranger, $method, $path);
                if ($answer === null) {
                    continue; // Schon die Route weist ab, siehe RouteAccessFeatureTest.
                }
                $name = "{$label}: {$method} {$path}";
                $leaked = array_diff($answer['secrets'], self::VISIBLE_BY_DESIGN[$path] ?? []);
                if ($leaked !== []) {
                    $leaks[$name] = array_values($leaked);
                }
                // Nur wer eine Nummer in die Adresse schreibt, greift nach einem Datensatz.
                if (!str_contains($path, '{') || in_array($path, self::NOT_A_RECORD, true)) {
                    continue;
                }
                $checked++;
                $harmlessPage = $method === 'GET' && $answer['writes'] === [] && $leaked === [];
                if (!$this->isRefusal($answer) && !$harmlessPage) {
                    $notRefused[$name] = $answer;
                }
                if ($this->visit($ownerApp, $owner, $method, $path) == $answer) {
                    $provesNothing[$name] = $answer;
                }
            }
        }

        $this->assertSame([], $leaks, 'Diese Seiten zeigen Fremdes.');
        $this->assertSame([], $notRefused, 'Diese Routen weisen Fremde nicht ab.');
        $this->assertSame(
            [],
            $provesNothing,
            'Die berechtigte Person bekommt dieselbe Antwort: Es fehlt ein passender Datensatz oder ein Formularfeld.'
        );
        $this->assertGreaterThan(80, $checked);
    }

    /**
     * Die Antwort auf einen Aufruf, oder null, wenn er nicht bis zum Controller kam. Was er in
     * der Datenbank ändert, wird zurückgerollt.
     *
     * @return array{status: int, error: string, secrets: list<string>, writes: list<string>}|null
     */
    private function visit(App $app, User $user, string $method, string $path): ?array
    {
        $_SESSION = ['user_id' => (int) $user->id, 'auth_epoch' => time()];
        $this->controllerReached = false;
        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $connection->beginTransaction();
        $level = $connection->transactionLevel();
        try {
            $response = $app->handle($this->requestFor($method, $path));
            $status = $response->getStatusCode();
            $body = (string) $response->getBody();
        } catch (HttpNotFoundException) {
            $status = 404;
            $body = '';
        } finally {
            $queries = array_column($connection->getQueryLog(), 'query');
            $connection->disableQueryLog();
            while ($connection->transactionLevel() >= $level) {
                $connection->rollBack();
            }
            FileAccessService::invalidate();
        }
        if (!$this->controllerReached) {
            return null;
        }

        preg_match_all('/' . $this->secret . '-(\w+)/', $body, $secrets);
        $writes = [];
        foreach ($queries as $query) {
            // Eigene Benachrichtigungen als gelesen zu markieren gehört zum Ansehen.
            if (
                preg_match('/^(insert into|update|delete from) `(\w+)`/i', $query, $match) === 1
                && $match[2] !== 'user_notifications'
            ) {
                $writes[] = $match[1] . ' ' . $match[2];
            }
        }

        return [
            'status' => $status,
            'error' => (string) ($_SESSION['error'] ?? ''),
            'secrets' => array_values(array_unique($secrets[1])),
            'writes' => $writes,
        ];
    }

    /** @param array{status: int, error: string, secrets: list<string>, writes: list<string>} $answer */
    private function isRefusal(array $answer): bool
    {
        return $answer['writes'] === [] && (
            in_array($answer['status'], [403, 404], true)
            || preg_match('/Berechtigung|verweigert|nicht gefunden|nicht freigegeben/i', $answer['error']) === 1
        );
    }

    private function requestFor(string $method, string $path): ServerRequestInterface
    {
        $url = $this->urlFor($path);
        // Nur der Anfang des Kennworts: Die Seite wiederholt den Suchbegriff.
        $query = $path === '/files/search' ? ['q' => $this->secret] : [];

        if ($method !== 'POST') {
            return $this->makeRequest($method, $url, queryParams: $query);
        }

        // Ein Satz gültiger Felder für alle Formulare: Eine Abweisung soll am Recht liegen und
        // nicht daran, dass eine Pflichtangabe fehlt.
        $upload = new UploadedFile((new StreamFactory())->createStream('neu'), 'neu.txt', 'text/plain', 3);

        return $this->makeRequest('POST', $url, [
            'name' => 'Neuer Name',
            'title' => 'Neuer Titel',
            'comment' => 'Neue Notiz',
            'type' => $path === '/sponsoring/contacts/{id}' ? SponsoringContact::TYPE_CALL : 'text',
            'content' => 'Neue Notiz',
            'label' => 'Neue Spalte',
            'sponsor_id' => (string) $this->ids['sponsor'],
            'contact_date' => '2026-01-02',
            'summary' => 'Neuer Kontakt',
            'target_id' => (string) $this->ids['targetFolder'],
            'status' => Task::STATUS_DONE,
            'file_id' => (string) $this->ids['file'],
            'user_id' => (string) $this->ids['owner'],
            'user_ids' => [(string) $this->ids['owner']],
        ])->withUploadedFiles(['file' => $upload, 'files' => [$upload]]);
    }
}
