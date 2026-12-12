<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\VoiceGroupListController;
use App\Models\User;
use App\Models\VoiceGroupListColumn;
use App\Models\VoiceGroupListEntry;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Die Übersicht der Stimmgruppen-Listen stellte je Liste eigene Abfragen: die
 * Häkchen-Spalte, die Zeilen der Liste und die gesetzten Häkchen - drei
 * Rundreisen pro Liste. Archivierte Listen bleiben in der Übersicht stehen und
 * sammeln sich über die Jahre an; die Seite wurde damit mit jeder angelegten
 * Liste langsamer.
 *
 * Gemessen wird wie in RegistrationQueryCountFeatureTest nicht eine absolute
 * Zahl, sondern die Steigung: Listen derselben Stimmgruppe und desselben
 * Projekts haben dieselben Zeilen, also darf die Abfragezahl mit ihrer Anzahl
 * nicht wachsen. Eine absolute Schranke müsste bei jeder harmlosen Änderung
 * nachgezogen werden und sagte über das eigentliche Problem nichts aus.
 */
final class VoiceGroupListQueryCountFeatureTest extends TestCase
{
    use TestHttpHelpers;
    use BuildsControllers;
    use TwigViewStubs;
    use VoiceGroupListFixtures;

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

        $_SESSION = [];
        parent::tearDown();
    }

    public function testTheOverviewDoesNotQueryPerList(): void
    {
        $withTwo = $this->countQueries(2);
        $withEight = $this->countQueries(8);

        $this->assertSame(
            $withTwo,
            $withEight,
            'Sechs weitere Listen derselben Stimmgruppe dürfen keine einzige Abfrage kosten'
        );
    }

    /**
     * Die Gegenprobe zur Bündelung: Der gebündelte Stand muss dasselbe sagen wie
     * die Zählung je Liste zuvor. Gebündelt wird über Stimmgruppe und Projekt -
     * zwei Listen derselben Stimmgruppe in verschiedenen Projekten haben
     * verschiedene Zeilen und dürfen deshalb nicht denselben Nenner bekommen.
     */
    public function testEveryListKeepsItsOwnRowsAndChecks(): void
    {
        $group = $this->makeVoiceGroup('Standgruppe');
        $representative = $this->makeMember($group, null, true, 'Vertretung');
        $second = $this->makeMember($group, null, true, 'Zweitstimme');
        $third = $this->makeMember($group, null, true, 'Drittstimme');
        $_SESSION = $this->representativeSession($representative, $group);

        // Drei Zeilen: alle drei Mitglieder der Stimmgruppe.
        $withoutProject = $this->makeList($group, null, 'Liste ohne Projekt');
        $openColumn = $this->makeColumn($withoutProject, VoiceGroupListColumn::TYPE_CHECKBOX, 'Noten geholt');
        $this->check($openColumn, $second);

        // Eine Zeile: nur das Projektmitglied.
        $project = $this->makeProject([$third]);
        $withProject = $this->makeList($group, $project, 'Liste mit Projekt');
        $doneColumn = $this->makeColumn($withProject, VoiceGroupListColumn::TYPE_CHECKBOX, 'Beitrag bezahlt');
        $this->check($doneColumn, $third);

        // Ohne Häkchen-Spalte gibt es keinen Stand.
        $noteOnly = $this->makeList($group, null, 'Liste nur mit Notiz');
        $this->makeColumn($noteOnly, VoiceGroupListColumn::TYPE_NOTE, 'Bemerkung');

        $html = (string) $this->controller()
            ->index($this->makeRequest('GET', '/voice-group-lists'), $this->makeResponse())
            ->getBody();

        $this->assertStringContainsString('Noten geholt 1 / 3', $html);
        $this->assertStringContainsString('Beitrag bezahlt: alle erledigt', $html);
        $this->assertStringContainsString('Noch keine Häkchen-Spalte', $html);
    }

    /**
     * Die erste Häkchen-Spalte ist die mit der kleinsten `sort_order` - das
     * Vorladen der Spalten darf daran nichts ändern.
     */
    public function testTheFirstCheckboxColumnDecidesTheState(): void
    {
        $group = $this->makeVoiceGroup('Reihungsgruppe');
        $representative = $this->makeMember($group, null, true, 'Vertretung');
        $_SESSION = $this->representativeSession($representative, $group);

        $list = $this->makeList($group, null, 'Reihungsliste');
        // Absichtlich in umgekehrter Reihenfolge angelegt: Entscheiden soll
        // `sort_order`, nicht die Kennung.
        $this->makeColumn($list, VoiceGroupListColumn::TYPE_CHECKBOX, 'Zweite Frage', 2);
        $this->makeColumn($list, VoiceGroupListColumn::TYPE_NOTE, 'Bemerkung', 1);
        $this->makeColumn($list, VoiceGroupListColumn::TYPE_CHECKBOX, 'Erste Frage', 0);

        $html = (string) $this->controller()
            ->index($this->makeRequest('GET', '/voice-group-lists'), $this->makeResponse())
            ->getBody();

        $this->assertStringContainsString('Erste Frage 0 / 1', $html);
        $this->assertStringNotContainsString('Zweite Frage', $html);
    }

    private function check(VoiceGroupListColumn $column, User $user): void
    {
        VoiceGroupListEntry::create([
            'column_id' => $column->id,
            'user_id' => $user->id,
            'checked_at' => Carbon::now(),
            'updated_by_user_id' => $user->id,
        ]);
    }

    /**
     * Baut eine Stimmgruppe mit $listCount Listen - jede mit einer
     * Häkchen-Spalte, damit die Übersicht ihren Stand berechnen muss - und
     * zählt die Abfragen des Seitenaufbaus.
     */
    private function countQueries(int $listCount): int
    {
        $group = $this->makeVoiceGroup('Zaehlgruppe');
        $representative = $this->makeMember($group, null, true, 'Vertretung');
        $this->makeMember($group, null, true, 'Zweitstimme');
        $_SESSION = $this->representativeSession($representative, $group);

        for ($i = 0; $i < $listCount; $i++) {
            $this->makeColumn($this->makeList($group, null, 'Zaehlliste ' . $i));
        }

        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $this->controller()->index(
                $this->makeRequest('GET', '/voice-group-lists'),
                $this->makeResponse()
            );
        } finally {
            $count = count($connection->getQueryLog());
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        return $count;
    }

    private function controller(): VoiceGroupListController
    {
        return $this->voiceGroupListController([
            'view' => $this->createAppTwig('/voice-group-lists'),
        ]);
    }
}
