<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tests\Unit\Bootstrap;

/**
 * Jede Beziehung, die auf ein Konto zeigt, lädt nur die Listenspalten.
 *
 * Die Begründung steht an `User::LIST_COLUMNS` und an `User::$hidden`: Der
 * Passwort-Hash hat in nichts zu suchen, was an eine Vorlage weitergereicht
 * wird, und `$hidden` hält ihn nur aus `toArray()` und `toJson()` heraus, nicht
 * aus einem `{{ x.user.password }}`. Die Abfrageschicht hält diese Grenze seit
 * Lauf 67 und 74, geprüft von `UserColumnExposureFeatureTest` - die Beziehungen
 * hielten sie nicht: 35 von 36 luden die ganze Zeile, und mindestens drei davon
 * landen in einer Vorlage (`activity.user` in `partials/history.twig`,
 * `assignedUser` in `sponsoring/sponsors/detail.twig`, `createdBy` in
 * `projects/task_detail.twig`). Befund aus Review-Lauf 123, Antwort "1b".
 *
 * Geprüft wird an der gebauten Beziehung und nicht am Quelltext: Eine Beziehung,
 * die ihre Spalten über mehrere Zeilen oder über eine Trait setzt, soll genauso
 * zählen, und eine neue soll nicht deshalb durchrutschen, weil sie anders
 * formatiert ist.
 *
 * Braucht eine Aufrufstelle doch mehr als die Listenspalten, bekommt die
 * Beziehung die zusätzliche Spalte ausdrücklich dazu - nicht die ganze Zeile.
 * Der Test vergleicht deshalb auf "enthält", nicht auf "ist gleich".
 */
final class UserRelationsLoadListColumnsOnlyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
    }

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function modelProvider(): array
    {
        $cases = [];

        foreach (glob(dirname(__DIR__, 3) . '/src/Models/*.php') ?: [] as $file) {
            $shortName = basename((string) $file, '.php');
            $class = 'App\\Models\\' . $shortName;

            if (!class_exists($class) || !is_subclass_of($class, Model::class)) {
                continue;
            }

            $cases[$shortName] = [$class];
        }

        return $cases;
    }

    /**
     * @param class-string<Model> $class
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('modelProvider')]
    public function testEveryRelationToAnAccountSelectsTheListColumns(string $class): void
    {
        $problems = [];

        foreach (self::userRelationsOf($class) as $method => $relation) {
            $columns = $relation->getQuery()->getQuery()->columns ?? [];
            $missing = array_diff(User::qualifiedListColumns(), array_map('strval', $columns));

            if ($columns === []) {
                $problems[] = sprintf(
                    '%s::%s() lädt die ganze Zeile samt Passwort-Hash. '
                        . 'Erwartet: ->select(User::qualifiedListColumns()).',
                    $class,
                    $method
                );
                continue;
            }

            if ($missing !== []) {
                $problems[] = sprintf(
                    '%s::%s() lässt Listenspalten aus: %s.',
                    $class,
                    $method,
                    implode(', ', $missing)
                );
            }
        }

        self::assertSame([], $problems, implode("\n", $problems));
    }

    /**
     * Der Test soll nicht leer durchlaufen, weil die Beziehungen anders heißen
     * oder niemand sie mehr findet.
     */
    public function testTheRelationsAreFoundAtAll(): void
    {
        $found = 0;
        foreach (self::modelProvider() as [$class]) {
            $found += count(self::userRelationsOf($class));
        }

        self::assertGreaterThanOrEqual(30, $found, 'Die Beziehungen auf User werden nicht mehr gefunden.');
    }

    /**
     * Die parameterlosen Beziehungen einer Modellklasse, die auf `User` zeigen.
     *
     * `User` selbst bleibt außen vor: Seine eigenen Beziehungen zeigen auf
     * Rollen, Stimmgruppen und Projekte, und ein Konto, das sein eigenes Konto
     * lädt, gibt es nicht.
     *
     * @param class-string<Model> $class
     * @return array<string, Relation<Model, Model, mixed>>
     */
    private static function userRelationsOf(string $class): array
    {
        if ($class === User::class) {
            return [];
        }

        $relations = [];

        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->getNumberOfParameters() > 0) {
                continue;
            }

            try {
                $relation = (new $class())->{$method->getName()}();
            } catch (\Throwable) {
                continue;
            }

            if (!$relation instanceof Relation || !$relation->getRelated() instanceof User) {
                continue;
            }

            $relations[$method->getName()] = $relation;
        }

        return $relations;
    }
}
