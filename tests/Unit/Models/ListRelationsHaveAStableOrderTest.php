<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\BudgetCategory;
use App\Models\BudgetItem;
use App\Models\FinanceGroup;
use App\Models\Project;
use App\Models\ProjectSongAssignment;
use App\Models\Role;
use App\Models\Song;
use App\Models\Sponsor;
use App\Models\Sponsorship;
use App\Models\Task;
use App\Models\User;
use App\Util\PasswordHasher;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Beziehungen, die als Liste angezeigt werden, stehen in einer zugesicherten
 * Reihenfolge - auch wenn die Zieltabelle keine Spalte `sort_order` hat.
 *
 * Über `sort_order` wacht ModelSchemaConsistencyTest schon. Die fünf
 * Beziehungen hier haben keine solche Spalte und standen deshalb ganz ohne
 * `ORDER BY` da: Was die Datenbank zurückgibt, ist dann nicht zugesichert, und
 * dieselbe Liste kann zwischen zwei Aufrufen die Reihenfolge wechseln.
 *
 * Sichtbar war das vor allem bei den Zuweisungen einer Aufgabe. Dieselbe
 * Personengruppe stand an drei Stellen in drei Ordnungen: `projects/tasks.twig`
 * sortierte die Namenszelle mit `|sort` nach dem angezeigten Namen,
 * `projects/task_detail.twig` mit einem eigenen `|sort` nach `last_name`, und
 * die Namenskürzel auf der Kanban-Karte in derselben Vorlage sortierten gar
 * nicht. Eine Regel, die in jeder Vorlage neu formuliert wird, ist in einer
 * davon vergessen - hier war sie es.
 *
 * Bei den übrigen vier ist die Folge dieselbe, nur stiller: die Rollen-Abzeichen
 * eines Mitglieds in Mitgliederliste und Profil, die Vorgangskarten eines
 * Sponsors, die Projektzuordnungen eines Liedes und die Posten einer
 * Budgetkategorie. Alle vier stehen in einer Tabelle oder Kartenliste, und keine
 * Aufrufstelle sortiert nach.
 *
 * Die Tests erzeugen durchweg einen Gleichstand im ersten Sortierschlüssel und
 * prüfen damit auch den zweiten - ohne ihn entscheidet an genau dieser Stelle
 * weiter die Datenbank.
 */
final class ListRelationsHaveAStableOrderTest extends TestCase
{
    /** Der Zeitstempel, den die drei Vorgänge gemeinsam tragen. */
    private const TIED_CREATED_AT = '2026-01-02 03:04:05';

    private string $suffix;

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $roleIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();

        $this->suffix = bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if ($this->userIds !== []) {
            User::query()->whereIn('id', $this->userIds)->delete();
        }

        if ($this->roleIds !== []) {
            Role::query()->whereIn('id', $this->roleIds)->delete();
        }

        parent::tearDown();
    }

    private function makeUser(string $firstName, string $lastName): User
    {
        $user = User::create([
            'first_name' => $firstName,
            'last_name' => $lastName,
            // naming:ascii - E-Mail-Adressen bleiben ASCII.
            'email' => 'order.' . bin2hex(random_bytes(5)) . '@example.test',
            'password' => PasswordHasher::hash('test123'),
            'is_active' => 1,
        ]);

        $this->userIds[] = (int) $user->id;

        return $user;
    }

    /**
     * Die Zuweisungen einer Aufgabe stehen nach Nachname, dann Vorname; die
     * Kennung bricht den letzten Gleichstand.
     *
     * Zwei der vier Personen heißen gleich - genau der Fall, für den der dritte
     * Schlüssel da ist. Ohne ihn entscheidet bei ihnen die Datenbank, und die
     * Namenskürzel auf der Kanban-Karte könnten sich zwischen zwei Aufrufen
     * tauschen.
     */
    public function testDieZuweisungenEinerAufgabeStehenNachNamen(): void
    {
        $becker = $this->makeUser('Anna', 'Öllinger');
        $zweiterGleicher = $this->makeUser('Bernd', 'Öllinger');
        $gleichnamigA = $this->makeUser('Clara', 'Öllinger');
        $gleichnamigB = $this->makeUser('Clara', 'Öllinger');
        $ammann = $this->makeUser('Dora', 'Ammann');

        $project = Project::create(['name' => 'Reihenfolge Aufgaben ' . $this->suffix]);
        $task = Task::create([
            'project_id' => $project->id,
            'name' => 'Noten sortieren',
            'created_by' => $becker->id,
        ]);

        // Verkehrt herum angehängt, damit die Einfügereihenfolge nicht zufällig
        // die erwartete ist.
        $task->assignees()->attach([
            $gleichnamigB->id,
            $gleichnamigA->id,
            $zweiterGleicher->id,
            $becker->id,
            $ammann->id,
        ]);

        $expected = [
            (int) $ammann->id,
            (int) $becker->id,
            (int) $zweiterGleicher->id,
            (int) min((int) $gleichnamigA->id, (int) $gleichnamigB->id),
            (int) max((int) $gleichnamigA->id, (int) $gleichnamigB->id),
        ];

        $actual = array_map('intval', $task->assignees()->pluck('users.id')->all());

        $task->assignees()->detach();
        $task->delete();
        $project->delete();

        self::assertSame($expected, $actual);
    }

    /**
     * Die Rollen eines Mitglieds stehen mit dem höchsten Hierarchie-Level zuerst,
     * der Name bricht den Gleichstand - dieselbe Reihenfolge wie auf der
     * Rollenverwaltung (`RoleController::index()`).
     */
    public function testDieRollenEinesMitgliedsStehenNachHierarchie(): void
    {
        $user = $this->makeUser('Eva', 'Grüber');

        $hoch = $this->makeRole('Zuständig hoch ' . $this->suffix, 80);
        $mittelB = $this->makeRole('B-Rolle ' . $this->suffix, 40);
        $mittelA = $this->makeRole('A-Rolle ' . $this->suffix, 40);
        $niedrig = $this->makeRole('Mitglied ' . $this->suffix, 10);

        $user->roles()->attach([$niedrig->id, $mittelA->id, $mittelB->id, $hoch->id]);

        self::assertSame(
            [(int) $hoch->id, (int) $mittelA->id, (int) $mittelB->id, (int) $niedrig->id],
            array_map('intval', $user->roles()->pluck('roles.id')->all())
        );
    }

    private function makeRole(string $name, int $hierarchyLevel): Role
    {
        $role = Role::create(['name' => $name, 'hierarchy_level' => $hierarchyLevel]);
        $this->roleIds[] = (int) $role->id;

        return $role;
    }

    /**
     * Die Vorgänge eines Sponsors stehen mit dem jüngsten zuerst - dieselbe
     * Reihenfolge wie seine Kontakthistorie, die auf derselben Seite darunter
     * steht.
     *
     * Der Gleichstand von `created_at` wird gesetzt, nicht erhofft: Bisher
     * verließ sich der Test darauf, dass alle drei Zeilen in derselben Sekunde
     * entstehen. Unter Last trafen sie auf zwei Sekunden, und der Lauf wurde
     * rot, ohne dass an der Reihenfolge etwas falsch war (gesehen im parallelen
     * Lauf zu Review-Lauf 111). Ein fester Zeitstempel für alle drei prüft
     * denselben zweiten Sortierschlüssel, nur ohne die Uhr.
     */
    public function testDieVorgaengeEinesSponsorsStehenMitDemJuengstenZuerst(): void // naming:ascii - Methodenname bleibt ASCII.
    {
        $sponsor = Sponsor::create([
            'type' => Sponsor::TYPE_ORGANIZATION,
            'name' => 'Vorgangsreihenfolge ' . $this->suffix,
        ]);

        $ids = [];
        foreach (['100.00', '200.00', '300.00'] as $amount) {
            $ids[] = (int) Sponsorship::create([
                'sponsor_id' => $sponsor->id,
                'amount' => $amount,
            ])->id;
        }

        Sponsorship::query()
            ->where('sponsor_id', $sponsor->id)
            ->update(['created_at' => self::TIED_CREATED_AT]);

        $distinctCreatedAt = Sponsorship::query()
            ->where('sponsor_id', $sponsor->id)
            ->distinct()
            ->pluck('created_at')
            ->all();

        $actual = array_map('intval', $sponsor->sponsorships()->pluck('id')->all());

        Sponsorship::query()->where('sponsor_id', $sponsor->id)->delete();
        $sponsor->delete();

        self::assertCount(
            1,
            $distinctCreatedAt,
            'Die Vorgänge müssen dieselbe created_at tragen, sonst prüft der Test den Gleichstand nicht.'
        );
        self::assertSame(array_reverse($ids), $actual);
    }

    /**
     * Die Projektzuordnungen eines Liedes stehen in der Reihenfolge, in der sie
     * angelegt wurden.
     *
     * Bewusst die Eingabereihenfolge und nicht der Projektname: Der Name steht in
     * `projects`, eine Sortierung danach bräuchte an der Beziehung einen Join.
     * Die Tabelle auf der Liedseite lässt sich ohnehin umsortieren; zugesichert
     * sein muss nur, womit sie anfängt.
     */
    public function testDieProjektzuordnungenEinesLiedesStehenInEingabereihenfolge(): void
    {
        $song = Song::create(['title' => 'Reihenfolge-Lied ' . $this->suffix]);

        $projects = [];
        foreach (['Zeta', 'Alpha', 'Mitte'] as $name) {
            $projects[] = Project::create(['name' => $name . ' ' . $this->suffix]);
        }

        $ids = [];
        foreach ($projects as $project) {
            $ids[] = (int) ProjectSongAssignment::create([
                'project_id' => $project->id,
                'song_id' => $song->id,
            ])->id;
        }

        $actual = array_map('intval', $song->projectAssignments()->pluck('id')->all());

        ProjectSongAssignment::query()->where('song_id', $song->id)->delete();
        $song->delete();
        foreach ($projects as $project) {
            $project->delete();
        }

        self::assertSame($ids, $actual);
    }

    /**
     * Die Lieder eines Projekts stehen nach Titel; die Kennung bricht den
     * Gleichstand.
     *
     * Die Reihenfolge stand bis hierher nicht an der Beziehung, sondern zweimal
     * an einer Aufrufstelle - in `RehearsalMaterialQuery::projectsForUser()` nach
     * `title`, in `WebdavTreeService::loadProjects()` nach `title` und `id`. Die
     * beiden Fassungen waren sich also schon nicht mehr einig: Zwei Lieder
     * desselben Titels standen auf der Seite "Probenmaterial" anders herum als im
     * eingehängten Ordner, und auf der Seite wechselten sie zwischen zwei
     * Aufrufen. Zwei Arrangements desselben Stücks sind in einem Repertoire keine
     * Ausnahme.
     */
    public function testDieLiederEinesProjektsStehenNachTitel(): void
    {
        $project = Project::create(['name' => 'Liedreihenfolge ' . $this->suffix]);

        $titles = ['Zugabe', 'Amazing Grace', 'Amazing Grace'];
        $songs = [];
        foreach ($titles as $title) {
            $songs[] = Song::create(['title' => $title]);
        }

        foreach ($songs as $song) {
            ProjectSongAssignment::create([
                'project_id' => $project->id,
                'song_id' => $song->id,
            ]);
        }

        $gleichnamig = [(int) $songs[1]->id, (int) $songs[2]->id];
        $expected = [min($gleichnamig), max($gleichnamig), (int) $songs[0]->id];

        $actual = array_map('intval', $project->assignedSongs()->pluck('songs.id')->all());
        $orderBy = self::orderByClauseOf($project->assignedSongs()->toSql());

        ProjectSongAssignment::query()->where('project_id', $project->id)->delete();
        foreach ($songs as $song) {
            $song->delete();
        }
        $project->delete();

        self::assertSame($expected, $actual);

        // Zusätzlich an der Abfrage geprüft: Bei aufsteigender Kennung stimmt die
        // erwartete Reihenfolge zufällig mit der Einfügereihenfolge überein, und
        // MySQL gibt die beiden gleichnamigen Lieder auch ohne zweiten Schlüssel
        // so heraus. Die Zusicherung wäre damit nicht geprüft, sondern geraten.
        self::assertStringContainsString('`songs`.`title`', $orderBy);
        self::assertStringContainsString('`songs`.`id`', $orderBy, 'Der zweite Sortierschlüssel fehlt.');
    }

    /**
     * Der `order by`-Teil einer Abfrage. Geprüft wird nur er: `songs`.`id` steht
     * auch im `select` und im `join`, und eine Suche über die ganze Abfrage ginge
     * deshalb immer durch.
     */
    private static function orderByClauseOf(string $sql): string
    {
        $position = strripos($sql, 'order by');

        return $position === false ? '' : substr($sql, $position);
    }

    /**
     * Die Posten einer Budgetkategorie stehen in der Reihenfolge, in der sie
     * angelegt wurden - gleiche Begründung wie bei den Projektzuordnungen: Ein
     * Budget wird in einer gemeinten Ordnung erfasst, und die soll es behalten.
     */
    public function testDiePostenEinerBudgetkategorieStehenInEingabereihenfolge(): void
    {
        $group = FinanceGroup::create(['name' => 'Budgetreihenfolge ' . $this->suffix]);
        $category = BudgetCategory::create([
            'fiscal_year_start' => 2026,
            'finance_group_id' => $group->id,
            'type' => BudgetCategory::TYPES[0],
        ]);

        $ids = [];
        foreach (['Zuerst erfasst', 'Als zweites', 'Am Ende'] as $description) {
            $ids[] = (int) BudgetItem::create([
                'budget_category_id' => $category->id,
                'description' => $description,
                'planned_amount' => '12.00',
            ])->id;
        }

        $actual = array_map('intval', $category->items()->pluck('id')->all());

        BudgetItem::query()->where('budget_category_id', $category->id)->delete();
        $category->delete();
        $group->delete();

        self::assertSame($ids, $actual);
    }
}
