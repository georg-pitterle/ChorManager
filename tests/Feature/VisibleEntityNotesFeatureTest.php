<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\Event;
use App\Models\User;
use App\Queries\CommentQuery;
use App\Util\PasswordHasher;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Die sichtbaren Notizen einer Entität kommen in fester Reihenfolge - die neueste
 * zuerst, `id` bricht den Gleichstand - und ohne fremde private Notizen.
 *
 * `comments.created_at` steht auf Sekunden genau. Ohne den zweiten Schlüssel
 * wechselt die Reihenfolge zweier Notizen aus derselben Sekunde zwischen zwei
 * Aufrufen. `HasEntityComments::comments()` wusste das und hatte den Zweitschlüssel;
 * die beiden handgeschriebenen Abfragen im EventController hatten ihn nicht - und
 * genau sie beliefern die Terminseite, weil nur sie die eigenen privaten Notizen
 * mitnehmen (Review-Lauf 119).
 *
 * Einzelfall und Menge stehen deshalb in CommentQuery nebeneinander und teilen
 * sich eine Grundabfrage; testManyEntitiesAnswerLikeTheSingleOne() vergleicht
 * ihre Antworten.
 */
final class VisibleEntityNotesFeatureTest extends TestCase
{
    use BuildsControllers;
    use EventScopeFixtures;

    private User $author;

    private User $stranger;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        $this->beginFixtureTransaction();
        $_SESSION = [];

        $this->author = $this->createPerson('Notiz');
        $this->stranger = $this->createPerson('Fremd');
        $this->event = Event::create([
            'title' => 'Notizen-Termin ' . bin2hex(random_bytes(4)),
            'starts_at' => Carbon::now()->addDays(3)->setTime(19, 0),
            'ends_at' => Carbon::now()->addDays(3)->setTime(21, 0),
        ]);
    }

    protected function tearDown(): void
    {
        $this->rollBackFixtureTransaction();
        $_SESSION = [];
        parent::tearDown();
    }

    public function testNotesOfTheSameSecondKeepTheirOrder(): void
    {
        $sameSecond = Carbon::now()->subMinutes(5)->startOfSecond();
        $first = $this->note('Zuerst geschrieben', $this->author, false, $sameSecond);
        $second = $this->note('Danach geschrieben', $this->author, false, $sameSecond);
        $third = $this->note('Zuletzt geschrieben', $this->author, false, $sameSecond);

        $notes = (new CommentQuery())->visibleForEntity('event', (int) $this->event->id, (int) $this->author->id);

        $this->assertSame(
            [$third, $second, $first],
            $notes->map(static fn (Comment $note): int => (int) $note->id)->all()
        );
    }

    public function testForeignPrivateNoteStaysOutAndTheOwnComesAlong(): void
    {
        $own = $this->note('Meine eigene Merknotiz', $this->author, true);
        $foreign = $this->note('Fremde Merknotiz', $this->stranger, true);
        $public = $this->note('Für alle sichtbar', $this->stranger, false);

        $ids = (new CommentQuery())
            ->visibleForEntity('event', (int) $this->event->id, (int) $this->author->id)
            ->map(static fn (Comment $note): int => (int) $note->id)
            ->all();

        $this->assertContains($own, $ids);
        $this->assertContains($public, $ids);
        $this->assertNotContains($foreign, $ids);
    }

    /**
     * Die Frage an einer Entität und dieselbe über viele: Beide Wege müssen
     * dieselben Notizen in derselben Reihenfolge nennen, sonst zeigt die
     * Terminliste eine andere Zahl an, als die Terminseite Notizen hat.
     */
    public function testManyEntitiesAnswerLikeTheSingleOne(): void
    {
        $sameSecond = Carbon::now()->subMinutes(7)->startOfSecond();
        $this->note('Erste', $this->author, false, $sameSecond);
        $this->note('Zweite', $this->author, true, $sameSecond);
        $this->note('Dritte', $this->stranger, true, $sameSecond);
        $this->note('Vierte', $this->stranger, false, $sameSecond);

        $query = new CommentQuery();
        $eventId = (int) $this->event->id;
        $single = $query->visibleForEntity('event', $eventId, (int) $this->author->id)
            ->map(static fn (Comment $note): int => (int) $note->id)
            ->all();
        $many = $query->visibleForEntities('event', [$eventId], (int) $this->author->id);

        $this->assertSame(
            $single,
            array_map(static fn (Comment $note): int => (int) $note->id, ($many[$eventId] ?? collect())->all())
        );
    }

    /**
     * Nur dass die Terminseite an dieser Quelle hängt - die Regel selbst prüfen
     * die Methoden darüber.
     */
    public function testEventDetailPageShowsTheNotesInThatOrder(): void
    {
        $sameSecond = Carbon::now()->subMinutes(9)->startOfSecond();
        $first = $this->note('Seite: zuerst', $this->author, false, $sameSecond);
        $second = $this->note('Seite: danach', $this->author, false, $sameSecond);

        $_SESSION = ['user_id' => (int) $this->author->id, 'can_manage_events' => true];

        $captured = [];
        $twig = $this->createStub(Twig::class);
        $twig->method('render')->willReturnCallback(
            static function (ResponseInterface $response, string $template, array $data) use (&$captured): ResponseInterface {
                $captured = $data;

                return $response;
            }
        );

        $controller = $this->eventController(['view' => $twig]);
        $controller->detail(
            $this->createStub(\Psr\Http\Message\ServerRequestInterface::class),
            new \Slim\Psr7\Response(),
            ['id' => (string) $this->event->id]
        );

        $this->assertSame(
            [$second, $first],
            array_map(
                static fn (Comment $note): int => (int) $note->id,
                $captured['event']->comments->all()
            )
        );
    }

    private function note(string $text, User $user, bool $isPrivate, ?Carbon $at = null): int
    {
        $note = Comment::create([
            'entity_type' => 'event',
            'entity_id' => (int) $this->event->id,
            'user_id' => (int) $user->id,
            'comment' => $text,
            'is_private' => $isPrivate,
            'created_at' => $at ?? Carbon::now(),
        ]);

        return (int) $note->id;
    }

    private function createPerson(string $firstName): User
    {
        return User::create([
            'first_name' => $firstName,
            'last_name' => 'Testperson',
            'email' => 'notiz-' . bin2hex(random_bytes(6)) . '@example.test',
            'password' => PasswordHasher::hash('x'),
            'is_active' => 1,
        ]);
    }
}
