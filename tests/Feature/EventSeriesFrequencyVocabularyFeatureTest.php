<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\EventSeries;
use App\Util\EventSeriesInput;
use PHPUnit\Framework\TestCase;

/**
 * Der Takt einer Terminserie wird an genau einer Stelle benannt.
 *
 * Vor Lauf 100 war `event_series.frequency` ein `varchar(20)`, und die vier
 * Werte standen an vier Stellen: als Aufzählung in `EventSeriesInput`, als
 * eigene Konstanten in `EventRecurrenceService`, als vier ausgeschriebene
 * `<option>`-Werte in `events/index.twig` und als Vergleich auf `weekly` in
 * `public/js/events.js`. Keine davon bewachte die Spalte, und ein Tippfehler
 * wäre nicht als Fehler aufgefallen, sondern als falsche Serie:
 * `EventRecurrenceService::occurrences()` legt über seinen `default`-Zweig
 * jeden unbekannten Takt als Wochentakt aus.
 *
 * Dass Spalte und Liste zusammenbleiben, hält `ModelSchemaConsistencyTest`
 * über das ENUM fest. Dieser Test hält die andere Hälfte: dass die Liste nicht
 * wieder abgeschrieben wird. Deshalb prüft er auch die Vorlage und das
 * JavaScript über ihren Quelltext - eine Reflexion sieht einen
 * ausgeschriebenen Wert in einer `.twig`- oder `.js`-Datei nicht.
 */
final class EventSeriesFrequencyVocabularyFeatureTest extends TestCase
{
    /** Die vier Takte, wie sie als Zeichenkette in einer Datei stünden. */
    private const LITERALS = ['daily', 'weekly', 'monthly', 'yearly'];

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public function testJederTaktHatEineBeschriftungUndUmgekehrt(): void
    {
        self::assertSame(
            EventSeries::FREQUENCIES,
            array_keys(EventSeries::FREQUENCY_LABELS),
            'Die Beschriftungen müssen dieselben Takte in derselben Reihenfolge nennen wie die Liste - '
                . 'sonst fällt ein Takt aus dem Auswahlfeld oder steht an falscher Stelle.'
        );

        foreach (EventSeries::FREQUENCY_LABELS as $frequency => $label) {
            self::assertNotSame('', trim($label), sprintf('Takt "%s" hat keine Beschriftung.', $frequency));
        }
    }

    public function testDieEingaberegelNimmtDieListeVomModell(): void
    {
        self::assertSame(
            EventSeries::FREQUENCIES,
            EventSeriesInput::FREQUENCIES,
            'EventSeriesInput darf die Takte nicht ein zweites Mal aufschreiben.'
        );
    }

    public function testJederTaktDesModellsKommtDurchDieEingaberegel(): void
    {
        foreach (EventSeries::FREQUENCIES as $frequency) {
            self::assertSame(
                $frequency,
                EventSeriesInput::frequency($frequency),
                sprintf('Takt "%s" steht in der Liste, wird aber von der Eingaberegel abgewiesen.', $frequency)
            );
        }
    }

    public function testDasAuswahlfeldWirdAusDerZuordnungGebaut(): void
    {
        $template = (string) file_get_contents(self::root() . '/templates/events/index.twig');

        self::assertStringContainsString(
            '{% for value, label in frequencies %}',
            $template,
            'Das Auswahlfeld muss über die Zuordnung laufen, damit ein ergänzter Takt von selbst auftaucht.'
        );
        self::assertStringContainsString('data-weekly-frequency="{{ weekly_frequency }}"', $template);

        foreach (self::LITERALS as $literal) {
            self::assertStringNotContainsString(
                '"' . $literal . '"',
                $template,
                sprintf('events/index.twig nennt den Takt "%s" wieder ausgeschrieben.', $literal)
            );
        }
    }

    public function testDasJavaScriptLiestDenWochentaktAmElementAb(): void
    {
        $script = (string) file_get_contents(self::root() . '/public/js/events.js');

        self::assertStringContainsString('weekdaySelector.dataset.weeklyFrequency', $script);

        foreach (self::LITERALS as $literal) {
            self::assertStringNotContainsString(
                "'" . $literal . "'",
                $script,
                sprintf('public/js/events.js nennt den Takt "%s" wieder ausgeschrieben.', $literal)
            );
        }
    }

    public function testDerControllerGibtTakteUndWochentaktAnDieVorlage(): void
    {
        $controller = (string) file_get_contents(self::root() . '/src/Controllers/EventController.php');

        self::assertStringContainsString("'frequencies' => EventSeries::FREQUENCY_LABELS", $controller);
        self::assertStringContainsString("'weekly_frequency' => EventSeries::FREQUENCY_WEEKLY", $controller);
    }

    /**
     * Niemand sonst schreibt den Takt als Zeichenkette aus - auch der Seed
     * nicht. Genau dort stand er bis zur Nacharbeit zu Lauf 100 viermal, und
     * ein Vertipper hätte Testdaten erzeugt, die die Anwendung nicht findet.
     */
    public function testNurDasModellNenntDieTakteAusgeschrieben(): void
    {
        $offenders = [];

        foreach (self::sourceFiles() as $file) {
            if (str_ends_with($file, 'src/Models/EventSeries.php')) {
                continue;
            }

            $source = (string) file_get_contents($file);

            foreach (self::LITERALS as $literal) {
                if (str_contains($source, "'" . $literal . "'") || str_contains($source, '"' . $literal . '"')) {
                    $offenders[] = substr($file, strlen(self::root()) + 1) . ' nennt "' . $literal . '"';
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            "Der Takt gehört EventSeries::FREQUENCY_*. Ausgeschrieben gefunden in:\n" . implode("\n", $offenders)
        );
    }

    /**
     * @return list<string>
     */
    private static function sourceFiles(): array
    {
        $files = [];

        foreach (['src', 'templates', 'public/js', 'bin'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(self::root() . '/' . $directory)
            );

            foreach ($iterator as $entry) {
                $path = $entry->getPathname();
                if (is_file($path) && preg_match('/\.(php|twig|js)$/', $path) === 1) {
                    $files[] = $path;
                }
            }
        }

        self::assertGreaterThan(300, count($files), 'Es wurden kaum Quelldateien gefunden.');

        return $files;
    }
}
