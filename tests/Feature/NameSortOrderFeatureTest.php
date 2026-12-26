<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Queries\ProjectQuery;
use App\Queries\UserQuery;
use App\Services\NameFormatterService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

final class NameSortOrderFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Nur die Verbindung, keine Transaktion: Die Tests hier schreiben nichts.
        // Die drei Abfrage-Tests lesen allein das SQL aus dem Protokoll, und die
        // Sammlungs-Sortierung läuft auf einer Liste aus dem Arbeitsspeicher.
        Bootstrap::setupTestDatabase();
    }

    /**
     * Die ORDER BY-Klausel der Abfrage, die `users` liest.
     *
     * Beobachtet wird am Abfrage-Protokoll und nicht an einem Mitschnitt des
     * Builders: Hier soll belegt sein, dass die Kennung bis in das SQL
     * durchkommt, das die Datenbank wirklich bekommt.
     */
    private function orderClauseOfUserQuery(callable $run): string
    {
        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $run();

            $userQueries = array_values(array_filter(
                $connection->getQueryLog(),
                static fn (array $entry): bool => str_contains($entry['query'], 'from `users`')
                    && str_contains($entry['query'], 'order by')
            ));
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $this->assertNotSame([], $userQueries, 'Keine sortierte Abfrage auf `users` im Protokoll.');

        $query = (string) $userQueries[0]['query'];
        $position = strrpos($query, 'order by');

        return $position === false ? '' : substr($query, $position);
    }

    /**
     * @return array<int, array{0: string}>
     */
    public static function sortingSources(): array
    {
        return [
            ['src/Queries/UserQuery.php'],
            ['src/Queries/ProjectQuery.php'],
            ['src/Controllers/AttendanceController.php'],
            // Der EvaluationController stand hier, solange er die Besetzung der
            // Auswertung selbst abfragte und sortierte. Die Abfrage liegt seit der
            // Antwort auf Lauf 74 in ProjectQuery::getMembersWithAttendances() -
            // dort oben in dieser Liste -, weil sie im Controller die ganze Zeile
            // samt Passwort-Hash lud. Er braucht den Namensformatierer damit gar
            // nicht mehr; die Namen der Tabelle setzt der Filter `person_name`.
            // Die Personenauswahl der Zielgruppen (Termine, Newsletter, Freigaben)
            // sortiert der gemeinsame Describer.
            ['src/Services/Audience/AudienceDescriber.php'],
            // Der NewsletterController stand hier, solange er seine
            // Empfängervorschau selbst abfragte und sortierte. Die Abfrage
            // liegt jetzt in UserQuery::getUsersByIds() - dort oben in dieser
            // Liste -, weil sie als `User::query()` im Controller-Rumpf die
            // ganze Zeile samt Passwort-Hash in die Vorlage reichte. Der
            // Controller sortiert damit keine Personen mehr; dass niemand die
            // Reihenfolge erneut hart verdrahtet, hält
            // testNoSourceFileInSrcHardcodesNameOrdering() ohne Liste fest.
            ['src/Controllers/RegistrationController.php'],
            ['src/Controllers/TaskController.php'],
            // Die beiden Personenauswahlen der Sponsoring-Vorgänge: der
            // Bearbeiten-Dialog am Sponsor und das Zuweisen aus "Ohne
            // Zuständigkeit".
            ['src/Queries/SponsoringQuery.php'],
        ];
    }

    #[DataProvider('sortingSources')]
    public function testNoHardcodedNameOrdering(string $relativePath): void
    {
        $source = file_get_contents(self::projectRoot() . '/' . $relativePath);

        $this->assertIsString($source);
        $this->assertStringNotContainsString("orderBy('last_name')", $source);
        $this->assertStringNotContainsString("orderBy('first_name')", $source);
        $this->assertStringNotContainsString("sortBy(['last_name', 'first_name'])", $source);

        // Die Reihenfolge kommt entweder aus applyNameOrder() - dem Weg für
        // Abfragen - oder aus orderColumns(), das die beiden Sammlungs-Sortierungen
        // (AttendanceController, RegistrationController) und die Spaltenliste der
        // Auswertungstabelle brauchen. Hart verdrahtet wird sie nirgends.
        $usesFormatter = str_contains($source, 'applyNameOrder(')
            || str_contains($source, 'orderColumns()');
        $this->assertTrue(
            $usesFormatter,
            $relativePath . ' muss die Namensreihenfolge über NameFormatterService beziehen.'
        );
    }

    /**
     * Dasselbe Verbot wie oben, nur ohne Liste: geprüft wird ganz src/.
     *
     * Die Liste in sortingSources() kann nur Dateien prüfen, die jemand
     * eingetragen hat - und genau daran lief die Regel vorbei. Die
     * Personenauswahl der Sponsoring-Vorgänge sortierte in zwei Dateien hart
     * nach `last_name`, während der Filter `person_name` daneben die
     * eingestellte Reihenfolge ausgab: Die Auswahl las sich damit unsortiert,
     * sobald "Vorname Nachname" eingestellt war. Beide Dateien standen nicht in
     * der Liste, und der Wächter schwieg.
     *
     * Dieser Teil braucht keine Liste: Wer die Reihenfolge irgendwo in src/ hart
     * verdrahtet, läuft hier auf, auch in einer Datei, die es heute noch nicht
     * gibt.
     */
    public function testNoSourceFileInSrcHardcodesNameOrdering(): void
    {
        $forbidden = [
            "orderBy('last_name')",
            "orderBy('first_name')",
            "sortBy(['last_name', 'first_name'])",
        ];
        $offenders = [];

        foreach (self::phpFilesIn(self::projectRoot() . '/src') as $path) {
            $source = (string) file_get_contents($path);
            foreach ($forbidden as $needle) {
                if (!str_contains($source, $needle)) {
                    continue;
                }
                $offenders[] = substr($path, strlen(self::projectRoot()) + 1) . ': ' . $needle;
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'Die Namensreihenfolge gehört in NameFormatterService::applyNameOrder(), '
                . 'nicht in ein hart verdrahtetes orderBy(): ' . implode(', ', $offenders)
        );
    }

    /**
     * Die Schleife über orderColumns() stand neunmal wortgleich im Code, bis
     * NameFormatterService::applyNameOrder() sie aufgenommen hat. Dieser Wächter
     * hält den Zustand: wer sie erneut abschreibt, statt die Methode zu rufen,
     * läuft hier auf.
     */
    public function testOrderColumnsLoopIsNotCopiedAgain(): void
    {
        // Die eine Schleife, die bleiben muss: sie steckt in applyNameOrder() selbst.
        $home = self::projectRoot() . '/src/Services/NameFormatterService.php';
        $offenders = [];

        foreach (self::phpFilesIn(self::projectRoot() . '/src') as $path) {
            if ($path === $home) {
                continue;
            }
            $source = (string) file_get_contents($path);
            if (preg_match('/foreach\s*\(.*orderColumns\(\).*as\s/', $source) !== 1) {
                continue;
            }
            $offenders[] = substr($path, strlen(self::projectRoot()) + 1);
        }

        $this->assertSame(
            [],
            $offenders,
            'Statt einer eigenen Schleife über orderColumns() gehört hier '
                . 'NameFormatterService::applyNameOrder() aufgerufen: '
                . implode(', ', $offenders)
        );
    }

    /**
     * Namensvettern stehen in jeder Personenliste in derselben Reihenfolge.
     *
     * Die Namensreihenfolge war bis zur Antwort auf Lauf 116 die einzige Reihenfolge
     * im Projekt ohne Gleichstandsbrecher: Zwei Mitglieder mit gleichem Vor- und
     * Nachnamen - in einem Chor keine Seltenheit - überließen die Reihenfolge dem
     * Treiber, und dieselbe Liste konnte zwischen zwei Aufrufen verschieden herum
     * stehen. Für jede andere Liste haben frühere Läufe genau dafür die Kennung
     * nachgezogen (SongQuery::forIndex(), ProgramQuery::forOverview(),
     * VoiceGroupListQuery::listsForVoiceGroups(), ProjectQuery::findCurrentProjectId()).
     *
     * Geprüft werden beide Wege, die NameFormatterService anbietet: die Abfrage über
     * applyNameOrder() und die Sammlungs-Sortierung über orderColumns(). Dass die
     * Kennung in der Abfrage wirklich ankommt, zeigt das Abfrage-Protokoll - die
     * Reihenfolge der Zeilen allein belegt es nicht, weil der Treiber die
     * Namensvettern auch ohne Gleichstandsbrecher zufällig in Kennungsfolge liefern
     * kann.
     *
     * Die Tests stehen hier und nicht in einer eigenen Datei: Das Thema ist dasselbe,
     * und jede zusätzliche Testdatei verschiebt die Verteilung der Dateien auf die
     * vier paratest-Prozesse. Diese Verteilung ist derzeit nicht gleichgültig - siehe
     * den Befund zu den Testklassen mit eigener Datenbankverbindung.
     */
    public function testTheMemberListQueryCarriesTheTiebreaker(): void
    {
        $query = new UserQuery(new NameFormatterService());

        $this->assertStringContainsString(
            '`first_name` asc, `last_name` asc, `id` asc',
            $this->orderClauseOfUserQuery(static fn () => $query->getActiveUsers()),
            'Die Mitgliederliste braucht die Kennung als letzten Schlüssel.'
        );
    }

    /**
     * Derselbe Gleichstandsbrecher, auch wenn "Nachname Vorname" eingestellt ist:
     * Er hängt an der Spaltenliste, nicht am Format.
     */
    public function testTheTiebreakerHoldsInTheOtherNameFormat(): void
    {
        $query = new UserQuery(new NameFormatterService('last_first'));

        $this->assertStringContainsString(
            '`last_name` asc, `first_name` asc, `id` asc',
            $this->orderClauseOfUserQuery(static fn () => $query->getActiveUsers())
        );
    }

    public function testTheProjectCastingQueryCarriesTheTiebreaker(): void
    {
        $query = new ProjectQuery(new NameFormatterService());
        // Irgendein Projekt: Geprüft wird das SQL, nicht das Ergebnis.
        $projectId = 1;

        $this->assertStringContainsString(
            '`first_name` asc, `last_name` asc, `id` asc',
            $this->orderClauseOfUserQuery(static fn () => $query->getProjectMembers($projectId))
        );
    }

    /**
     * Die beiden Sammlungs-Sortierungen (AttendanceController,
     * RegistrationController) gehen nicht über applyNameOrder(), sondern über
     * orderColumns(). Sie brauchen denselben Gleichstandsbrecher, sonst sortiert
     * dieselbe Personenliste je nach Seite anders.
     */
    public function testTheCollectionSortUsesTheSameTiebreaker(): void
    {
        $formatter = new NameFormatterService();

        // Absteigend aufgereiht: Ohne Gleichstandsbrecher lässt die stabile Sortierung
        // von PHP genau diese Reihenfolge stehen, und der Test läuft rot.
        $namesakes = collect([
            ['id' => 3, 'first_name' => 'Maria', 'last_name' => 'Zwilling'],
            ['id' => 2, 'first_name' => 'Maria', 'last_name' => 'Zwilling'],
            ['id' => 1, 'first_name' => 'Maria', 'last_name' => 'Zwilling'],
        ]);

        $sorted = $namesakes->sortBy($formatter->orderColumns())->values();

        $this->assertSame(
            [1, 2, 3],
            $sorted->pluck('id')->all(),
            'Die Sammlungs-Sortierung muss dieselbe Reihenfolge liefern wie die Abfrage.'
        );
    }

    private static function projectRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @return list<string>
     */
    private static function phpFilesIn(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
