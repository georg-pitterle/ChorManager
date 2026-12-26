<?php

declare(strict_types=1);

namespace Tests\Support;

use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as Capsule;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Tests\Unit\Bootstrap;

/**
 * Baut den Anwendungs-Container für einen Test - mit der Datenbankverbindung, die
 * die Suite ohnehin schon offen hat.
 *
 * Ohne diese Stelle legte jeder Container seine eigene zweite Verbindung an:
 * `Dependencies.php` definiert `Capsule::class` als Fabrik, die eine neue Capsule
 * erzeugt und mit `setAsGlobal()` samt `bootEloquent()` global setzt. Löste ein Test
 * diese Definition aus, hing Eloquent danach an dieser zweiten Verbindung - und zwar
 * mitten im Test, nach dem `beginTransaction()` aus dem setUp. Die Folgen trafen
 * nicht den Test selbst, sondern die danach:
 *
 * - Schreibzugriffe liefen an der Transaktion vorbei und wurden sofort
 *   festgeschrieben. Das `rollBack()` im tearDown griff auf die neue Verbindung und
 *   fand dort nichts zu rollen, die Zeilen blieben stehen. Ein späterer Test zählte
 *   sie mit ("Failed asserting that 11 is identical to 1").
 * - Die erste Verbindung behielt ihre Sperren bis zum Prozessende. Ein Test, der
 *   dieselben Zeilen anfasste, wartete 50 Sekunden und brach mit "Lock wait timeout
 *   exceeded" ab, gefolgt von Dutzenden "SAVEPOINT trans2 does not exist".
 *
 * Beide Symptome sahen nach Zufall aus, weil es davon abhing, welche Testklassen
 * paratest in denselben Prozess legt - und das verschob sich mit jeder neuen
 * Testdatei.
 *
 * Die Überschreibung steht hier und nicht in `Dependencies.php`: Im Betrieb ist der
 * Container der einzige, der eine Capsule anlegt, ein Zweig "nimm die vorhandene"
 * liefe dort nie. Das wäre eine Test-Naht im Produktivcode, und genau so eine hat
 * 0264035 an anderer Stelle wieder ausgebaut.
 *
 * Wer die echte Definition braucht, weil sie sein Prüfgegenstand ist, baut weiter
 * selbst: DependenciesContainerWiringTest, CapsuleEventDispatcherOrderingTest und
 * DatabaseSocketSettingsTest. Darüber wacht
 * Tests\Guard\TestDatabaseConnectionGuardTest.
 */
final class TestContainer
{
    /**
     * Der fertige Container.
     *
     * @param array<string, mixed> $definitions Überschreibungen für diesen Test
     */
    public static function build(array $definitions = []): ContainerInterface
    {
        return self::builder($definitions)->build();
    }

    /**
     * Der Bauplan, wenn ein Test ihn vor dem Bauen noch anfassen muss - etwa weil er
     * denselben Container zweimal mit verschiedenen Definitionen braucht.
     *
     * @param array<string, mixed> $definitions Überschreibungen für diesen Test
     */
    public static function builder(array $definitions = []): ContainerBuilder
    {
        Bootstrap::setupTestDatabase();

        $root = dirname(__DIR__, 2);

        $builder = new ContainerBuilder();
        (require $root . '/src/Settings.php')($builder);
        (require $root . '/src/Dependencies.php')($builder);

        $builder->addDefinitions([
            Capsule::class => static function (): Capsule {
                $capsule = Bootstrap::getCapsule();
                if ($capsule === null) {
                    throw new RuntimeException(
                        'Die Testdatenbank ist nicht eingerichtet; '
                        . 'Bootstrap::setupTestDatabase() muss vorher gelaufen sein.'
                    );
                }

                return $capsule;
            },
        ]);

        if ($definitions !== []) {
            $builder->addDefinitions($definitions);
        }

        return $builder;
    }
}
