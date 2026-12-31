<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Attachment;
use App\Models\Concerns\HasEntityAttachments;
use App\Models\Song;
use App\Models\Sponsor;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * "Anhänge nach Dateiname" steht an genau einer Stelle.
 *
 * Die Regel stand fünfmal da und in zwei Fassungen: `SongQuery::forIndex()`,
 * `SongLibraryController::show()` und `RehearsalMaterialQuery::projectsForUser()`
 * sortierten nur nach `original_name`, `WebdavTreeService::loadProjects()`
 * zusätzlich nach `id`, und `HasLogoAttachments::logos()` hielt noch eine eigene
 * Fassung. Dieselben Anhänge desselben Liedes standen damit in der Übersicht, auf
 * der Liedseite und im eingehängten Ordner verschieden herum, sobald zwei Dateien
 * denselben Namen tragen - und das ist bei Noten der Normalfall, weil jede Stimme
 * ihre eigene Datei mit demselben Titel bekommt.
 *
 * Die Reihenfolge liegt deshalb am Modell (`Attachment::scopeByFileName()`), und
 * seit der Antwort auf Lauf 121 (1a) trägt die Beziehung selbst sie - also auch
 * bei Aufgabe, Buchung, Sponsor und Förderprojekt, die ihre Anhänge bis dahin in
 * der Reihenfolge der Datenbank zeigten. Gleiche Richtung wie bei
 * `Comment::scopeNewestFirst()`, das in `HasEntityComments::comments()` steht.
 *
 * Die Hochlade-Reihenfolge der Belege bleibt davon unberührt: Sie ist eine andere
 * Zusage, steht in `GrantAttachmentFiles::ofFinance()` und sortiert die geladene
 * Menge nach `id`.
 */
final class AttachmentFileNameOrderTest extends TestCase
{
    private string $suffix;

    /** @var list<int> */
    private array $songIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();

        $this->suffix = bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if ($this->songIds !== []) {
            Attachment::query()
                ->where('entity_type', Song::ENTITY_TYPE)
                ->whereIn('entity_id', $this->songIds)
                ->delete();
            Song::query()->whereIn('id', $this->songIds)->delete();
            $this->songIds = [];
        }

        parent::tearDown();
    }

    /**
     * Nach Dateiname, und bei gleichem Namen nach Kennung. Ohne den zweiten
     * Schlüssel entscheidet genau dort die Datenbank.
     */
    public function testAnhaengeStehenNachDateinameUndBeiGleichstandNachKennung(): void // naming:ascii - Methodenname bleibt ASCII.
    {
        $song = $this->makeSong();

        // Verkehrt herum angelegt, damit die Einfügereihenfolge nicht zufällig
        // die erwartete ist.
        $zuletzt = $this->attach($song, 'Tenor.pdf');
        $gleichB = $this->attach($song, 'Alt.pdf');
        $gleichA = $this->attach($song, 'Alt.pdf');
        $zuerst = $this->attach($song, 'Alt 2.pdf');

        $expected = [
            $zuerst,
            min($gleichA, $gleichB),
            max($gleichA, $gleichB),
            $zuletzt,
        ];

        self::assertSame(
            $expected,
            array_map('intval', $song->attachments()->pluck('attachments.id')->all())
        );

        // Zusätzlich an der Abfrage geprüft: Bei aufsteigender Kennung stimmt die
        // erwartete Reihenfolge zufällig mit der Einfügereihenfolge überein, und
        // MySQL gibt die beiden gleichnamigen Dateien auch ohne zweiten Schlüssel
        // so heraus. Die Zusicherung wäre damit nicht geprüft, sondern geraten.
        self::assertStringContainsString(
            '`attachments`.`id`',
            self::orderByClauseOf($song->attachments()->toSql()),
            'Der zweite Sortierschlüssel fehlt.'
        );
    }

    /**
     * Jede Entität mit Anhängen bekommt die Reihenfolge, nicht nur das Lied.
     *
     * Bis zur Antwort auf Lauf 121 trugen sie nur die vier Aufrufstellen rund um die
     * Liedbibliothek; Aufgabe, Buchung, Sponsor und Förderprojekt zeigten ihre
     * Anhänge in der Reihenfolge der Datenbank, und die kann zwischen zwei Aufrufen
     * wechseln. Geprüft werden die Beziehungen selbst, weil die Regel seither dort
     * steht und nicht mehr an den Aufrufstellen.
     *
     * @param class-string<Model> $class
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('entityWithAttachmentsProvider')]
    public function testJedeEntitaetMitAnhaengenSortiertNachDateiname(string $class): void // naming:ascii - Methodenname bleibt ASCII.
    {
        $orderBy = self::orderByClauseOf((new $class())->attachments()->toSql());

        self::assertStringContainsString('original_name', $orderBy, $class . ' sortiert nicht nach Dateiname.');
        self::assertStringContainsString('`attachments`.`id`', $orderBy, $class . ': zweiter Schlüssel fehlt.');
    }

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function entityWithAttachmentsProvider(): array
    {
        $cases = [];

        foreach (glob(dirname(__DIR__, 3) . '/src/Models/*.php') ?: [] as $file) {
            $class = 'App\\Models\\' . basename($file, '.php');

            if (!class_exists($class) || !is_subclass_of($class, Model::class)) {
                continue;
            }

            if (in_array(HasEntityAttachments::class, class_uses_recursive($class), true)) {
                $cases[basename($file, '.php')] = [$class];
            }
        }

        return $cases;
    }

    /**
     * Die Logo-Dateien eines Sponsors nutzen dieselbe Regel - sie liegen auf
     * derselben Tabelle und stehen in derselben Art Liste.
     */
    public function testDieLogoBeziehungNutztDieselbeRegel(): void
    {
        $orderBy = self::orderByClauseOf((new Sponsor())->logos()->toSql());

        self::assertStringContainsString('original_name', $orderBy);
        self::assertStringContainsString('`id`', $orderBy, 'Der zweite Sortierschlüssel fehlt.');
    }

    /**
     * Niemand schreibt die Regel ein zweites Mal auf. Gelesen wird die Quelle und
     * nicht das Verhalten: Eine zweite Fassung an einer Aufrufstelle ist für sich
     * genommen richtig und fällt nur im Vergleich auf - genau deshalb lief sie
     * auseinander.
     */
    public function testDieReihenfolgeStehtNurAmModell(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];

        foreach ($this->phpFilesIn($root . '/src') as $file) {
            if ($file === $root . '/src/Models/Attachment.php') {
                continue;
            }

            $source = (string) file_get_contents($file);
            if (preg_match("/orderBy\(\s*'(attachments\.)?original_name'/", $source) === 1) {
                $offenders[] = substr($file, strlen($root) + 1);
            }
        }

        self::assertSame(
            [],
            $offenders,
            'Diese Dateien sortieren Anhänge selbst nach Dateiname statt über '
                . 'Attachment::scopeByFileName(): ' . implode(', ', $offenders)
        );
    }

    /**
     * Der `order by`-Teil einer Abfrage. Geprüft wird nur er: `attachments`.`id`
     * steht auch im `select`, und eine Suche über die ganze Abfrage ginge deshalb
     * immer durch.
     */
    private static function orderByClauseOf(string $sql): string
    {
        $position = strripos($sql, 'order by');

        return $position === false ? '' : substr($sql, $position);
    }

    /**
     * @return list<string>
     */
    private function phpFilesIn(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));

        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    private function makeSong(): Song
    {
        $song = Song::create(['title' => 'Anhangreihenfolge ' . $this->suffix]);
        $this->songIds[] = (int) $song->id;

        return $song;
    }

    private function attach(Song $song, string $originalName): int
    {
        return (int) Attachment::create([
            'entity_type' => Song::ENTITY_TYPE,
            'entity_id' => (int) $song->id,
            'filename' => bin2hex(random_bytes(8)) . '_' . $originalName,
            'original_name' => $originalName,
            'mime_type' => 'application/pdf',
            'file_size' => 3,
            'file_content' => 'pdf',
        ])->id;
    }
}
