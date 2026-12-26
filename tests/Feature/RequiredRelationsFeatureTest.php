<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use PHPUnit\Framework\TestCase;

/**
 * Ein Modell, das eine Beziehung als Pflicht ausweist (`@property-read Project $project`),
 * hat dafür auch eine Spalte NOT NULL mit Fremdschlüssel.
 *
 * PHPStan glaubt dem Kommentar und meldet an diesen Stellen keinen möglichen null mehr. Macht
 * eine Migration die Spalte später optional, wäre die Angabe falsch und die Prüfung blind.
 */
final class RequiredRelationsFeatureTest extends TestCase
{
    public function testDeclaredRelationsCannotBeNull(): void
    {
        $checked = 0;
        foreach (glob(dirname(__DIR__, 2) . '/src/Models/*.php') ?: [] as $file) {
            preg_match_all('/@property-read (\w+) \$(\w+)/', (string) file_get_contents($file), $declared, PREG_SET_ORDER);
            foreach ($declared as [, , $name]) {
                $class = 'App\\Models\\' . basename($file, '.php');
                $model = new $class();
                self::assertInstanceOf(Model::class, $model);
                if (!method_exists($model, $name)) {
                    continue; // Ein berechnetes Feld, keine Beziehung.
                }
                $relation = $model->{$name}();
                if (!$relation instanceof BelongsTo) {
                    continue;
                }

                $label = "{$class}::\${$name}";
                $table = $model->getTable();
                $column = $relation->getForeignKeyName();
                $schema = Capsule::connection()->getSchemaBuilder();
                $nullable = array_column($schema->getColumns($table), 'nullable', 'name')[$column];
                $foreignKeys = array_merge(...array_column($schema->getForeignKeys($table), 'columns'));
                $this->assertFalse($nullable, "{$label}: {$table}.{$column} erlaubt null.");
                $this->assertContains($column, $foreignKeys, "{$label}: {$table}.{$column} ohne Fremdschlüssel.");
                $checked++;
            }
        }

        $this->assertGreaterThanOrEqual(8, $checked);
    }
}
