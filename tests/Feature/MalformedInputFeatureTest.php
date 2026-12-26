<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Middleware\AuthMiddleware;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Services\Files\FileAccessService;
use App\Util\SessionConfig;
use App\Util\UnstorableInput;
use Error;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use ReflectionMethod;
use Slim\App;
use Slim\Exception\HttpException;
use Slim\Psr7\Response;
use Throwable;

/**
 * Kein Formularfeld bringt eine Seite zum Absturz.
 *
 * Jede geschützte Route bekommt ein brauchbares Formular, in dem jeweils ein Feld kaputt
 * ist: Text statt Liste, Liste statt Text, zu lang, zu groß, nicht vorhanden. Nur ein Feld,
 * weil sonst schon die erste Prüfung abweist und der Rest nie gelesen wird. Angemeldet ist
 * jemand mit allen Rechten. Welche Felder eine Aktion liest, steht in ihrem Quelltext; eine
 * neue Route und ein neues Feld sind damit von selbst dabei.
 *
 * Mit rund zehn Sekunden der langsamste Test der Suite: Es sind mehrere tausend Aufrufe.
 */
final class MalformedInputFeatureTest extends TestCase
{
    use RouteRecordFixtures;
    use TestHttpHelpers;

    /** Schreiben Dateien oder den ganzen Seed-Bestand; das nimmt kein rollBack() zurück oder dauert. */
    private const SKIPPED = '~^/(backups|dev/seed)~';

    protected function setUp(): void
    {
        $this->setUpRouteRecordFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownRouteRecordFixtures();
    }

    public function testNoFieldCrashesAPage(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<Error> Vom Controller gefangene Programmfehler */
            public array $caught = [];

            /** @param mixed $level */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (($context['exception'] ?? null) instanceof Error) {
                    $this->caught[] = $context['exception'];
                }
            }
        };
        $user = $this->memberWith('Berechtigt', Role::PERMISSIONS, 100);
        $app = $this->app($logger);
        $this->createRecords($user, $app);
        $session = $this->signInOnce($app, $user);
        $broken = [
            'Text' => 'x',
            'Liste' => ['x'],
            'verschachtelt' => ['x' => ['y' => ['z']]],
            'zu lang' => str_repeat('9', 70000),
            'zu groß' => '99999999999999999999',
            'unbekannte Kennung' => ['99999999'],
        ];

        $crashes = [];
        $checked = 0;
        foreach ($this->protectedRoutes($app) as [$method, $path]) {
            $action = $this->actionOf[$method . ' ' . $path] ?? null;
            if ($action === null || preg_match(self::SKIPPED, $path) === 1) {
                continue;
            }
            $form = [];
            foreach ($this->fieldsReadBy(...$action) as $field) {
                $form[$field] = $this->validValue($field);
            }
            // Eine lesende Seite prüft ihre Angaben unabhängig voneinander: alle auf einmal.
            $targets = $method === 'POST' ? array_map(static fn (string $f): array => [$f], array_keys($form))
                : [array_keys($form)];
            foreach ($targets as $fields) {
                foreach ($broken as $label => $value) {
                    $checked++;
                    $logger->caught = [];
                    $crash = $this->crashOf($app, $session, $method, $path, array_fill_keys($fields, $value) + $form)
                        ?? $logger->caught[0] ?? null;
                    if ($crash !== null) {
                        $crashes["{$method} {$path}: " . implode(', ', $fields) . " ({$label})"] = is_string($crash)
                            ? $crash
                            : $crash::class . ': ' . mb_substr($crash->getMessage(), 0, 200);
                    }
                }
            }
        }

        $this->assertSame([], $crashes, 'Diese Felder enden als Serverfehler statt als Hinweis.');
        $this->assertGreaterThan(2000, $checked);
    }

    /**
     * Meldet die Person einmal echt an und hängt die Anmeldung danach aus: Sie läse sonst bei
     * jedem der tausenden Aufrufe Konto, Rollen und Stimmgruppen neu, fast die halbe Laufzeit.
     *
     * @return array<string, mixed> Die Sitzung, mit der jeder Aufruf beginnt
     */
    private function signInOnce(App $app, User $user): array
    {
        // Vorher starten: session_start() leert $_SESSION.
        SessionConfig::ensureStarted();
        $_SESSION = ['user_id' => (int) $user->id, 'auth_epoch' => time()];
        $app->getContainer()->get(AuthMiddleware::class)->process(
            $this->makeRequest('GET', '/'),
            new class () implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response();
                }
            }
        );
        $session = $_SESSION;
        $this->assertArrayHasKey('can_manage_users', $session, 'Die Anmeldung kam nicht durch.');

        $app->getContainer()->set(AuthMiddleware::class, new class () implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request);
            }
        });

        return $session;
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $form
     */
    private function crashOf(App $app, array $session, string $method, string $path, array $form): Throwable|string|null
    {
        $_SESSION = $session;
        $connection = Capsule::connection();
        $connection->beginTransaction();
        $level = $connection->transactionLevel();
        $warning = null;
        set_error_handler(static function (int $number, string $message) use (&$warning): bool {
            if ((error_reporting() & $number) !== 0) {
                $warning ??= $message;
            }

            return true;
        });

        try {
            $isPost = $method === 'POST';
            $response = $app->handle(
                $this->makeRequest($method, $this->urlFor($path), $isPost ? $form : [], $isPost ? [] : $form)
            );

            return $response->getStatusCode() >= 500 ? 'Status ' . $response->getStatusCode() : $warning;
        } catch (HttpException $exception) {
            return $exception->getCode() >= 500 ? $exception : $warning;
        } catch (QueryException $exception) {
            // Daraus macht der Fehler-Handler eine 422, siehe MiddlewareErrorHandlingFeatureTest.
            return $method === 'POST' && UnstorableInput::matches($exception) ? $warning : $exception;
        } catch (Throwable $exception) {
            return $exception;
        } finally {
            restore_error_handler();
            while ($connection->transactionLevel() >= $level) {
                $connection->rollBack();
            }
            FileAccessService::invalidate();
        }
    }

    /**
     * Alle Schlüssel, die die Aktion und ihre eigenen Hilfsmethoden ansprechen. Darunter
     * sind auch solche, die keine Formularfelder sind; sie schaden nicht.
     *
     * @return list<string>
     */
    private function fieldsReadBy(string $controller, string $action): array
    {
        $fields = [];
        $seen = [];
        $open = [$action];
        while ($open !== []) {
            $name = array_pop($open);
            if (isset($seen[$name]) || !method_exists($controller, $name)) {
                continue;
            }
            $seen[$name] = true;
            $method = new ReflectionMethod($controller, $name);
            $lines = file((string) $method->getFileName()) ?: [];
            $start = (int) $method->getStartLine() - 1;
            $code = implode('', array_slice($lines, $start, (int) $method->getEndLine() - $start));

            preg_match_all('/\$(?!_SESSION)\w+\[\'([a-z_]+)\'\]|\(\)\[\'([a-z_]+)\'\]/', $code, $keys);
            $fields = [...$fields, ...array_filter($keys[1]), ...array_filter($keys[2])];
            preg_match_all('/(?:this->|self::|static::)(\w+)\(/', $code, $calls);
            $open = [...$open, ...$calls[1]];
        }

        return array_values(array_unique($fields));
    }

    private function validValue(string $field): mixed
    {
        $owner = (string) $this->ids['owner'];

        return match (true) {
            $field === 'roles', $field === 'voice_groups' => ['1'],
            $field === 'email' => 'neu@example.test',
            $field === 'status' => Task::STATUS_DONE,
            $field === 'priority' => 'medium',
            $field === 'type' => 'text',
            $field === 'options' => ['a', 'b'],
            $field === 'audience' => [['user' => [$owner]]],
            $field === 'user_id' => $owner,
            $field === 'user_ids' => [$owner],
            $field === 'project_id' => (string) $this->ids['project'],
            $field === 'sponsor_id' => (string) $this->ids['sponsor'],
            $field === 'event_id' => (string) $this->ids['event'],
            $field === 'target_id' => (string) $this->ids['targetFolder'],
            $field === 'file_id' => (string) $this->ids['file'],
            $field === 'year' => '2026',
            str_ends_with($field, '_ids') => ['1'],
            str_contains($field, 'date'), str_ends_with($field, '_at') => '2026-05-04',
            str_contains($field, 'time') => '19:00',
            str_ends_with($field, 'color') => '#112233',
            preg_match('/amount|price|count|days|month|position|_id$|^is_|^can_/', $field) === 1 => '1',
            default => 'Neu',
        };
    }
}
