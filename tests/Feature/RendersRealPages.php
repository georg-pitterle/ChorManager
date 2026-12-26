<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Util\PasswordHasher;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\Capsule\Manager as Capsule;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Views\Twig;
use Tests\Support\TestContainer;
use Tests\Unit\Bootstrap;

/**
 * Seiten durch den echten Container und die echte Vorlage rendern.
 *
 * Mehrere Kernseiten (Mitgliederliste, Rollen, Einstellungen, Budget) wurden in der
 * Suite nur als Text durchsucht, nie gerendert: Eine leere Seite fiel dort nicht auf
 * (Assertion-Untersuchung vom 26.12.2026).
 */
trait RendersRealPages
{
    use TestHttpHelpers;

    private ContainerInterface $container;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
        $_SESSION = [];
        $this->container = TestContainer::build();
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

    /**
     * Den Controller erst nach der Anmeldung holen: Die Policies lesen die Sitzung
     * beim Bau. Twig dagegen vorher, weil sein Aufbau die Sitzung neu aufsetzt.
     *
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $session
     * @return T
     */
    private function controllerFor(string $class, array $session): object
    {
        $this->container->get(Twig::class);
        $_SESSION = $session;

        return $this->container->get($class);
    }

    /** Seite als durchsuchbarer Baum; ein Status ungleich 200 fällt sofort auf. */
    private function page(ResponseInterface $response): DOMXPath
    {
        $this->assertSame(200, $response->getStatusCode());

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . (string) $response->getBody());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    /** Sichtbarer Text des ersten Treffers, Leerraum zusammengezogen. */
    private function textOf(DOMXPath $page, string $query): string
    {
        $nodes = $page->query($query);
        $this->assertNotFalse($nodes);
        $this->assertGreaterThan(0, $nodes->length, 'Nicht auf der Seite: ' . $query);

        return trim((string) preg_replace('/\s+/u', ' ', (string) $nodes->item(0)?->textContent));
    }

    private function matchCount(DOMXPath $page, string $query): int
    {
        $nodes = $page->query($query);
        $this->assertNotFalse($nodes);

        return $nodes->length;
    }

    /** @param array<string, mixed> $attributes */
    private function person(string $lastName, array $attributes = []): User
    {
        return User::create($attributes + [
            'first_name' => 'Test',
            'last_name' => $lastName,
            'email' => 'page.' . bin2hex(random_bytes(6)) . '@example.test',
            'password' => PasswordHasher::hash('irrelevant'),
            'is_active' => 1,
        ]);
    }
}
