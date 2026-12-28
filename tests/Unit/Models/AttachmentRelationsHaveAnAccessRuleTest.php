<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Concerns\HasEntityAttachments;
use App\Models\Concerns\HasLogoAttachments;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Wer eine Anhang-Beziehung trägt, hat auch eine Regel in der Registry.
 *
 * `AttachmentAccessRegistry::mayAccess()` entscheidet an der gemeinsamen
 * Auslieferungsroute, wer einen Anhang sehen darf, und weist jeden `entity_type`
 * ohne eigenen Zweig über sein `default => false` ab - bewusst, das ist die
 * sichere Richtung. Ein Modell, das `HasEntityAttachments` nutzt, ohne dort
 * genannt zu sein, hat damit eine Beziehung, die niemand je abrufen kann: Die
 * Übersicht zeigt den Anhang, und der Klick darauf endet für jede Person im
 * Verbot.
 *
 * Genau so stand `Project` da. Die Trait blieb nach der Umstellung auf die
 * gemeinsame Route am Modell stehen, während die Projekt-Route, die Vorlage und
 * der Zweig in der Registry verschwanden - still, weil eine ungenutzte Beziehung
 * nichts meldet. Aufgefallen im rotierenden Review-Lauf 107.
 *
 * Die Gegenrichtung wird bewusst nicht geprüft: Ein Zweig ohne Trait ist in
 * Ordnung. Der Newsletter führt seine Anhänge mit eigenen Abfragen, weil sie
 * zusätzlich `delivery_mode` tragen (siehe `Newsletter::ENTITY_TYPE`).
 *
 * Gelesen wird die Quelle der Registry, nicht ihr Verhalten: Die Zweige stehen
 * in einem `match`, und eine Reflexion sieht sie dort nicht. Gleicher Weg und
 * gleiche Begründung wie bei `ModelsStayDataLayerTest`.
 */
final class AttachmentRelationsHaveAnAccessRuleTest extends TestCase
{
    public function testJedeAnhangBeziehungStehtInDerRegistry(): void
    {
        $known = self::entityTypesInRegistry();

        self::assertGreaterThan(
            3,
            count($known),
            'In der Registry wurden kaum Zweige gefunden - der Wächter liefe sonst leer durch.'
        );

        $problems = [];

        foreach (self::attachmentEntityTypes() as $class => $entityTypes) {
            foreach ($entityTypes as $constant => $entityType) {
                if (in_array($entityType, $known, true)) {
                    continue;
                }

                $problems[] = sprintf(
                    '%s::%s ("%s") hat keinen Zweig in AttachmentAccessRegistry::mayAccess(). '
                        . 'Entweder die Regel dort hinterlegen oder die Anhang-Beziehung entfernen.',
                    $class,
                    $constant,
                    $entityType
                );
            }
        }

        self::assertSame([], $problems, implode("\n", $problems));
    }

    /**
     * Die Trait soll nicht leer durchlaufen, weil sie niemand mehr nutzt -
     * gleiche Absicherung wie in EntityRelationTraitsTest.
     */
    public function testEsGibtUeberhauptAnhangBeziehungen(): void // naming:ascii - Methodenname bleibt ASCII.
    {
        self::assertGreaterThanOrEqual(5, count(self::attachmentEntityTypes()));
    }

    /**
     * Alle Modelle mit einer Anhang-Beziehung, je Modell die Namen, unter denen
     * ihre Anhänge hängen. Der Sponsor führt seine Logo-Dateien unter einem
     * zweiten Namen (HasLogoAttachments) und braucht deshalb zwei Regeln.
     *
     * @return array<class-string<Model>, array<string, string>>
     */
    private static function attachmentEntityTypes(): array
    {
        $found = [];

        foreach (glob(dirname(__DIR__, 3) . '/src/Models/*.php') ?: [] as $file) {
            $class = 'App\\Models\\' . basename($file, '.php');

            if (!class_exists($class) || !is_subclass_of($class, Model::class)) {
                continue;
            }

            $traits = class_uses($class) ?: [];
            if (!isset($traits[HasEntityAttachments::class])) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            $constants = ['ENTITY_TYPE'];
            if (isset($traits[HasLogoAttachments::class])) {
                $constants[] = 'LOGO_ENTITY_TYPE';
            }

            foreach ($constants as $constant) {
                self::assertTrue(
                    $reflection->hasConstant($constant),
                    sprintf('%s nutzt die Anhang-Beziehung, benennt aber kein %s.', $class, $constant)
                );

                $found[$class][$constant] = (string) $reflection->getConstant($constant);
            }
        }

        return $found;
    }

    /**
     * Die `entity_type`-Namen aus den Zweigen von `mayAccess()`.
     *
     * @return list<string>
     */
    private static function entityTypesInRegistry(): array
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 3) . '/src/Services/AttachmentAccessRegistry.php'
        );

        $start = strpos($source, 'public function mayAccess(');
        self::assertIsInt($start, 'mayAccess() steht nicht mehr in AttachmentAccessRegistry.');

        $end = strpos($source, 'private function', $start);
        $body = substr($source, $start, $end === false ? null : $end - $start);

        preg_match_all("/'([a-z_]+)'\s*=>/", $body, $matches);

        return array_values(array_unique($matches[1]));
    }
}
