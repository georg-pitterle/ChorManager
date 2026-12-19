<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Song;
use App\Queries\ProgramQuery;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Die Liedauswahl eines Programms bietet genau die Lieder des Programmprojekts
 * an, nach Titel geordnet; ohne Projekt bleibt sie leer.
 *
 * Die Abfrage stand bis hierher ohne Test da, obwohl an ihrer Reihenfolge mehr
 * hängt als eine Liste: `templates/programs/_item_form.twig` nimmt das erste
 * Lied als Vorbelegung des Formulars. Und ihre Menge ist das Angebot zu einer
 * Gegenprobe - ProgramService prüft beim Speichern gegen dieselbe Frage
 * (`Song::assignedToProject()`). Ein Lied aus einem fremden Projekt im Angebot
 * hätte das Speichern danach abgelehnt.
 */
final class ProgramQueryFeatureTest extends TestCase
{
    use ProgramFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheSongChoiceOffersOnlyTheProjectSongsOrderedByTitle(): void
    {
        $project = $this->makeProgramProject();
        $otherProject = $this->makeProgramProject('Fremdprojekt');

        // In umgekehrter Titelreihenfolge angelegt: Käme die Auswahl ohne
        // `ORDER BY`, stünde "Zebra" vorn. Das fremde Lied trägt den kleinsten
        // Titel - gerät es ins Angebot, fällt es an erster Stelle auf.
        $zebra = $this->makeProgramSong('Zebra', 120, $project);
        $abend = $this->makeProgramSong('Abend', null, $project);
        $this->makeProgramSong('Aaa fremd', 90, $otherProject);

        $program = $this->makeProgram($this->makeProgramEvent([$project]), $project);

        $songs = (new ProgramQuery())->projectSongsForSelect($program);

        self::assertSame(
            [(int) $abend->id, (int) $zebra->id],
            array_map(static fn (Song $song): int => (int) $song->id, $songs)
        );
    }

    public function testWithoutAProjectTheSongChoiceStaysEmpty(): void
    {
        $project = $this->makeProgramProject();
        $this->makeProgramSong('Abend', 120, $project);

        $program = $this->makeProgram($this->makeProgramEvent(), null);

        self::assertSame([], (new ProgramQuery())->projectSongsForSelect($program));
    }
}
