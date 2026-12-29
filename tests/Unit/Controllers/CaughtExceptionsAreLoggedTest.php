<?php

declare(strict_types=1);

namespace Tests\Unit\Controllers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fängt ein Controller `Throwable` oder `Exception`, steht die Ausnahme im
 * Protokoll - sonst bleibt von einem fehlgeschlagenen Schreibweg nur die
 * Meldung an die aufrufende Person.
 *
 * Anlass ist Review-Lauf 98: SponsorController und SponsoringContactController
 * beantworteten einen Fehlschlag beim Anlegen, Ändern und Löschen mit
 * "Fehler beim ..." und schrieben keine Zeile, obwohl beide einen Logger
 * haben; die beiden älteren Rückmelde-Endpunkte der Mail-Zustellung gaben dem
 * Provider eine 500 ohne jede Spur. In der Log-Analyse war ein solcher
 * Fehlschlag damit nicht von einem Klick zu unterscheiden, den niemand gemacht
 * hat. Die Nachbarn im selben Modul - SponsorPackageController,
 * SponsorshipController, ScalewayWebhookController - machten es schon richtig.
 *
 * Die Liste unten ist eine Sperrklinke wie in ControllerDataAccessTest: Sie
 * nennt je Controller die Zahl der Fänge, die bewusst nichts protokollieren.
 * Das sind ausschließlich Rückfälle auf einen Vorgabewert bei unlesbarer
 * Eingabe (Datum, Uhrzeit, Farbe) - ein Eingabefehler, kein Betriebsfehler.
 * Ein neuer Fang ohne Protokollzeile macht den Test rot, ein abgebauter
 * ebenfalls, bis die Liste nachgezogen ist.
 *
 * Quelltext-Wächter, weil die Regel für jeden Controller gilt und sich nicht
 * durch Aufrufen prüfen lässt: Ein Weg, der nie scheitert, zeigt im Test
 * dasselbe Verhalten wie einer, der seinen Fehlschlag verschweigt.
 */
final class CaughtExceptionsAreLoggedTest extends TestCase
{
    /** Was den Fang als "nicht stillschweigend" ausweist. */
    private const LOGGING_CALLS = ['logger', 'deny', 'denyAccess', 'logAccessDenied'];

    /** @var array<string, int> Controller-Kurzname => Zahl der Fänge ohne Protokollzeile */
    private const KNOWN_SILENT_CATCHES = [
        // AppSettingController stand hier mit 1 für themeCss(), begründet mit einer
        // unlesbaren Farbe aus den Einstellungen. Die Begründung trug nicht: Eine
        // unbrauchbare Farbe wirft nichts, `PrimaryColor::normalize()` gibt dafür die
        // Vorgabe zurück. Der Fang traf also allein den Fehlschlag beim Lesen der
        // Einstellung - ein Betriebsfehler. Seit Review-Lauf 119 wird er protokolliert;
        // der breite Fang bleibt, damit keine Seite ohne Stil ausgeliefert wird.
        // EventController stand hier mit 2 - create() und update() ließen einen
        // unlesbaren Anmeldeschluss stillschweigend auf den Terminbeginn
        // fallen. Seit Review-Lauf 105 (Antwort 2A) kommt er als Formularfehler
        // zurück: readRegistrationDeadline() wirft eine
        // InvalidEventTimeException, und ein Fang, der weiterwirft, zählt hier
        // nicht mehr mit. Damit bleibt im Controller kein stiller Fang übrig.
        // localTime(): Ein Zeitstempel des Providers, den PHP nicht lesen kann;
        // der Eingang selbst wird protokolliert.
        'ScalewayWebhookController' => 1,
        // store() und update(): unlesbares Datum, das als Meldung am Formular
        // ankommt.
        'TaskController' => 2,
    ];

    #[DataProvider('controllers')]
    public function testCaughtExceptionsAreLoggedBeyondTheKnownCases(string $file): void
    {
        $name = basename($file, '.php');

        self::assertSame(
            self::KNOWN_SILENT_CATCHES[$name] ?? 0,
            count(self::silentCatches($file)),
            $name . ': Fänge ohne Protokollzeile in Zeile '
            . implode(', ', self::silentCatches($file))
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function controllers(): array
    {
        $base = dirname(__DIR__, 3) . '/src/Controllers';
        $files = array_merge(glob($base . '/*.php') ?: [], glob($base . '/Oidc/*.php') ?: []);
        sort($files);

        $cases = [];
        foreach ($files as $file) {
            $cases[basename($file, '.php')] = [$file];
        }

        return $cases;
    }

    /**
     * Gegenprobe: Ohne sie bliebe der Wächter auch dann grün, wenn er nach einer
     * Umbenennung des Verzeichnisses gar keine Datei mehr fände.
     */
    public function testTheGuardScansTheControllers(): void
    {
        self::assertGreaterThan(40, count(self::controllers()));
    }

    public function testACatchWithoutALogLineIsFound(): void
    {
        $file = $this->snippet('try { $x->save(); } catch (\Throwable $e) { $_SESSION[\'error\'] = \'Fehler.\'; }');

        self::assertCount(1, self::silentCatches($file));
    }

    public function testACatchWithALogLineIsAccepted(): void
    {
        $file = $this->snippet(
            'try { $x->save(); } catch (\Throwable $e) { '
            . '$this->logger->error(\'failed\', [\'event\' => \'x.failed\', \'exception\' => $e]); }'
        );

        self::assertSame([], self::silentCatches($file));
    }

    public function testACatchThatRethrowsIsAccepted(): void
    {
        $file = $this->snippet('try { $x->save(); } catch (\Throwable $e) { throw new \RuntimeException(\'x\', 0, $e); }');

        self::assertSame([], self::silentCatches($file));
    }

    /**
     * Ein eigener Ausnahmetyp ist keine Pauschale: Wer genau hinsieht, darf
     * ohne Protokollzeile reagieren - das ist der Fall, für den der Typ da ist.
     */
    public function testANarrowCatchIsNotCounted(): void
    {
        $file = $this->snippet(
            'try { $x->save(); } catch (\App\Services\Files\FileManagementException $e) { return null; }'
        );

        self::assertSame([], self::silentCatches($file));
    }

    public function testACommentMentioningTheLoggerDoesNotCount(): void
    {
        $file = $this->snippet(
            'try { $x->save(); } catch (\Throwable $e) { /* logger kennt das nicht */ $y = 1; }'
        );

        self::assertCount(1, self::silentCatches($file));
    }

    /**
     * Zeilennummern der Fänge, die weder protokollieren noch weiterwerfen.
     *
     * @return list<int>
     */
    private static function silentCatches(string $file): array
    {
        $tokens = array_values(array_filter(
            token_get_all((string) file_get_contents($file)),
            static fn ($token): bool => !is_array($token)
                || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)
        ));

        $lines = [];
        $count = count($tokens);

        foreach ($tokens as $index => $token) {
            if (!is_array($token) || $token[0] !== T_CATCH) {
                continue;
            }

            $position = $index + 1;
            $types = [];
            while ($position < $count && $tokens[$position] !== ')') {
                if (
                    is_array($tokens[$position])
                    && in_array(
                        $tokens[$position][0],
                        [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED],
                        true
                    )
                ) {
                    $types[] = ltrim($tokens[$position][1], '\\');
                }
                $position++;
            }

            if (array_intersect($types, ['Throwable', 'Exception']) === []) {
                continue;
            }

            while ($position < $count && $tokens[$position] !== '{') {
                $position++;
            }

            $depth = 0;
            $speaks = false;
            for (; $position < $count; $position++) {
                if ($tokens[$position] === '{') {
                    $depth++;
                }
                if ($tokens[$position] === '}') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
                if (!is_array($tokens[$position])) {
                    continue;
                }
                if ($tokens[$position][0] === T_THROW) {
                    $speaks = true;
                    break;
                }
                if (
                    $tokens[$position][0] === T_STRING
                    && in_array($tokens[$position][1], self::LOGGING_CALLS, true)
                ) {
                    $speaks = true;
                    break;
                }
            }

            if (!$speaks) {
                $lines[] = $token[2];
            }
        }

        return $lines;
    }

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }
        $this->temporaryFiles = [];

        parent::tearDown();
    }

    private function snippet(string $body): string
    {
        $file = tempnam(sys_get_temp_dir(), 'catchguard') . '.php';
        file_put_contents($file, "<?php\nclass Probe { public function run() { " . $body . " } }\n");
        $this->temporaryFiles[] = $file;

        return $file;
    }
}
