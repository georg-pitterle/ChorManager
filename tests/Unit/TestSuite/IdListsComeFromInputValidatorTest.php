<?php

declare(strict_types=1);

namespace Tests\Unit\TestSuite;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Eine Kennungsliste aus einem Formular entsteht über `InputValidator::idList()`.
 *
 * Der Anlass steht in Review-Lauf 117: `idList()` war seit dem Commit "Kein kaputtes
 * Formularfeld endet mehr als Serverfehler" die benannte Stelle für diese Regel,
 * benutzt wurde sie aber an drei von damals rund einem Dutzend Aufrufstellen. Die
 * übrigen schrieben `array_map('intval', (array) $data[...])` von Hand ab, und keine
 * zwei taten genau dasselbe - mal fielen Doppelte weg, mal nicht, mal überlebte die
 * Null. Solange die Abschriften zusammenpassen, bleibt jeder Test grün; auffallen
 * würde erst die nächste Änderung, die eine davon vergisst.
 *
 * Gezählt wird `array_map('intval', …)` je Controller, aus der Quelle ohne Kommentare
 * (token_get_all) - sonst zählte dieser Klassenkommentar sich selbst mit. Die Liste
 * unten ist eine Sperrklinke wie in ControllerDataAccessTest: Eine neue Stelle macht
 * den Test rot, eine abgebaute ebenfalls, bis die Liste nachgezogen ist.
 *
 * Die Einträge sind kein Freibrief, sondern je eine begründete Abweichung. Wer einen
 * Controller ohnehin anfasst, prüft, ob sein Eintrag noch stimmt.
 */
final class IdListsComeFromInputValidatorTest extends TestCase
{
    /**
     * Je Controller die Zahl der handgeschriebenen `array_map('intval', …)` und der
     * Grund, warum `idList()` dort nicht passt.
     *
     * @var array<string, array{count: int, reason: string}>
     */
    private const ALLOWED = [
        'FinanceController.php' => [
            'count' => 1,
            // `selected` nennt Zeilennummern der Import-Vorschau, keine Kennungen, und
            // die zählen ab 0. `idList()` wirft alles unter 1 weg und schluckte damit
            // still die erste Zeile jedes Imports. Doppelte fallen dort weg, und zwar
            // aus einem eigenen Grund (UNIQUE-Index auf `import_hash`, siehe Kommentar
            // an der Stelle).
            'reason' => 'Zeilennummern der Import-Vorschau ab 0, nicht Kennungen ab 1',
        ],
        'EventController.php' => [
            'count' => 2,
            // `weekdays` sind Wochentage 1-7 mit Vorgabe [1], keine Kennungen. Und
            // rowsForRedisplay() formt bereits geprüfte Zeilen aus der Sitzung zurück
            // ins Formular, nicht eine rohe Eingabe.
            'reason' => 'Wochentage statt Kennungen; rowsForRedisplay arbeitet auf geprüften Zeilen',
        ],
        'PollController.php' => [
            'count' => 2,
            // Dieselben beiden Fälle wie im Termin-Formular: die Auswahl aus dem
            // Sitzungs-Vermerk einer abgewiesenen Stimme und rowsForRedisplay().
            'reason' => 'Anzeige aus dem Sitzungs-Vermerk; rowsForRedisplay arbeitet auf geprüften Zeilen',
        ],
        'UserController.php' => [
            'count' => 4,
            // Zweimal `sub_voices`: eine nach Stimmgruppe geschlüsselte Zuordnung, keine
            // Liste - buildVoiceGroupPivot() liest sie über den Schlüssel. Dazu zwei
            // private Helfer, deren Parameter ausdrücklich `array<int|string>` ist und
            // die auch aus Modellwerten gerufen werden.
            'reason' => 'nach Stimmgruppe geschlüsselte Zuordnung; Helfer mit array<int|string>',
        ],
        'AttendanceController.php' => [
            'count' => 1,
            // `array_keys()` einer nach Mitglied geschlüsselten Formularzuordnung.
            // Schlüssel eines Arrays sind bereits eindeutig, und die Werte daneben
            // tragen die eigentliche Angabe.
            'reason' => 'Schlüssel einer nach Mitglied geschlüsselten Zuordnung',
        ],
        'RegistrationController.php' => [
            'count' => 1,
            'reason' => 'Schlüssel einer nach Mitglied geschlüsselten Zuordnung',
        ],
        'TaskController.php' => [
            'count' => 1,
            // Kommt aus pluck() auf der Datenbank, nicht aus einer Anfrage.
            'reason' => 'Modellwerte aus pluck(), keine Eingabe',
        ],
        'SponsorController.php' => [
            'count' => 1,
            // Kennungen, die der Controller selbst aus geladenen Modellen gesammelt hat.
            'reason' => 'Kennungen aus geladenen Modellen, keine Eingabe',
        ],
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function controllerFiles(): array
    {
        $cases = [];
        foreach (glob(__DIR__ . '/../../../src/Controllers/*.php') ?: [] as $path) {
            $cases[basename($path)] = [$path];
        }

        self::assertNotSame([], $cases, 'Keine Controller gefunden - stimmt der Pfad noch?');

        return $cases;
    }

    #[DataProvider('controllerFiles')]
    public function testOnlyTheListedControllersBuildIdListsByHand(string $path): void
    {
        $name = basename($path);
        $found = self::countHandWrittenIdLists($path);
        $expected = self::ALLOWED[$name]['count'] ?? 0;

        $this->assertSame(
            $expected,
            $found,
            $expected === 0
                ? $name . ' baut eine Kennungsliste von Hand. Dafür gibt es InputValidator::idList();'
                    . ' passt sie dort nicht, gehört der Grund in die Liste dieses Wächters.'
                : $name . ' hat ' . $found . ' handgeschriebene Stellen statt der erlaubten '
                    . $expected . ' (' . self::ALLOWED[$name]['reason'] . ').'
        );
    }

    /**
     * Die Zählung ist der Prüfgegenstand und wird deshalb selbst geprüft: Ein
     * Kommentar zählt nicht mit, der echte Aufruf schon.
     */
    public function testCommentsDoNotCount(): void
    {
        $withComment = "<?php\n// array_map('intval', \$data['x'])\n\$a = 1;\n";
        $withCall = "<?php\n\$a = array_map('intval', \$data['x']);\n";

        $this->assertSame(0, self::countInSource($withComment));
        $this->assertSame(1, self::countInSource($withCall));
    }

    /** Auch die Schreibweise mit doppelten Anführungszeichen zählt. */
    public function testDoubleQuotedCallbackCounts(): void
    {
        $this->assertSame(1, self::countInSource("<?php\n\$a = array_map(\"intval\", \$ids);\n"));
    }

    private static function countHandWrittenIdLists(string $path): int
    {
        return self::countInSource((string) file_get_contents($path));
    }

    /**
     * Zählt `array_map('intval', …)` in der Quelle, Kommentare ausgenommen.
     *
     * Gelesen wird über die Token des Übersetzers statt über einen regulären Ausdruck:
     * Der Klassenkommentar hier nennt das Muster selbst, und ein Wächter, der sich an
     * seiner eigenen Begründung verschluckt, ist keiner.
     */
    private static function countInSource(string $source): int
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn (array|string $token): bool => !is_array($token) || !in_array(
                $token[0],
                [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE],
                true
            )
        ));

        $count = 0;
        foreach ($tokens as $index => $token) {
            if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== 'array_map') {
                continue;
            }

            $callback = $tokens[$index + 2] ?? null;
            if (
                is_array($callback)
                && $callback[0] === T_CONSTANT_ENCAPSED_STRING
                && trim($callback[1], '"\'') === 'intval'
            ) {
                $count++;
            }
        }

        return $count;
    }
}
