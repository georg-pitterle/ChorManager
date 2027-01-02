<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Project;
use App\Models\User;
use App\Models\VoiceGroup;
use App\Services\NameFormatterService;
use App\Util\ProjectCastingGroups;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;

class ProjectQuery
{
    private NameFormatterService $nameFormatter;

    public function __construct(NameFormatterService $nameFormatter)
    {
        $this->nameFormatter = $nameFormatter;
    }

    public function findById(int $id): ?Project
    {
        return Project::find($id);
    }

    /**
     * Die Reihenfolge jeder Projektliste kommt aus Project::scopeChronological().
     * Sie liegt am Model, damit auch Abfragen außerhalb dieser Klasse - etwa die
     * Projektauswahl im Sponsoring - dieselbe Reihenfolge bekommen, ohne sie
     * abzuschreiben.
     *
     * Vorher sortierte diese Liste nach Datum und getAccessibleProjects() nach
     * Namen; dasselbe Mitglied sah die Projekte je nach Seite anders geordnet.
     *
     * @return Collection<int, Project>
     */
    public function getAllProjects(): Collection
    {
        return Project::query()->chronological()->get();
    }

    /**
     * Projekte, die der Nutzer auswählen darf: mit dem übergreifenden Recht alle,
     * sonst nur die eigenen. Termine und Auswertungen filtern beide danach und
     * hielten dafür bis hierher je eine wortgleiche Kopie.
     *
     * Ohne Sitzungsnutzer bleibt die Liste leer statt vollständig - das ist die
     * sichere Richtung, wenn die Kennung fehlt. Die Prüfung steht **vor** der
     * Rechtefrage: Stand sie dahinter, lieferte das übergreifende Recht mit
     * userId = 0 sämtliche Projekte, während dieser Absatz das Gegenteil
     * versprach. Hinter der AuthMiddleware war das nicht erreichbar - aber eine
     * Zusicherung, die nur deshalb hält, weil niemand die Methode direkt
     * aufruft, ist keine.
     *
     * @return Collection<int, Project>
     */
    public function getAccessibleProjects(int $userId, bool $seesAllProjects): Collection
    {
        if ($userId <= 0) {
            // Leer ohne Datenbankzugriff - dieselbe Abkürzung wie in
            // getUsersNotInProjectForVoiceGroups(). Eine Abfrage, deren Ergebnis
            // schon feststeht, kostet nur eine Runde zum Server.
            return new Collection();
        }

        if ($seesAllProjects) {
            return $this->getAllProjects();
        }

        // Ohne distinct(): project_users hat den Primärschlüssel (project_id, user_id),
        // je Projekt gibt es zu einem Mitglied also höchstens eine Zeile und der JOIN
        // kann nichts vervielfachen. Das distinct() deckte hier nichts ab - es las sich
        // nur so, als wären Doppelte möglich. Dass es keine gibt, hält jetzt
        // AccessibleProjectsFeatureTest::testEveryProjectAppearsExactlyOnce() fest.
        return Project::query()
            ->select('projects.*')
            ->join('project_users', 'project_users.project_id', '=', 'projects.id')
            ->where('project_users.user_id', $userId)
            ->chronological()
            ->get();
    }

    /**
     * Die Projekte zu einer bereits ermittelten Id-Liste, in derselben Reihenfolge
     * wie jede andere Projektliste. Ersetzt das Laden aller Projekte mit
     * anschließendem filter() in PHP (ProjectController::listForMembers()).
     *
     * Eine leere Id-Liste heißt "keine Projekte" und kommt ohne Abfrage aus.
     *
     * @param array<int> $projectIds
     * @return Collection<int, Project>
     */
    public function getProjectsByIds(array $projectIds): Collection
    {
        if ($projectIds === []) {
            return new Collection();
        }

        return Project::whereIn('projects.id', $projectIds)->chronological()->get();
    }

    /**
     * Kennung des Projekts, das heute läuft, eingegrenzt auf die übergebenen
     * zugänglichen Projekte. Läuft keines: 0.
     *
     * Laufend heißt: Das Startdatum ist erreicht, und das Enddatum ist entweder
     * noch nicht überschritten oder gar nicht gesetzt. Zuvor verlangte die
     * Abfrage ein gesetztes Enddatum, und ein begonnenes Projekt ohne Enddatum
     * kam deshalb nie als Vorauswahl in Frage - obwohl beide Spalten nullable
     * sind und das Projektformular das Enddatum leer lässt. Für ein Chorprojekt
     * ohne festes Ende stand damit keine Vorauswahl bereit. Ein leeres Enddatum
     * liest sich in der Oberfläche als "noch nicht festgelegt", nicht als
     * "schon vorbei".
     *
     * Das Startdatum bleibt Pflicht: Ohne Startdatum gibt es keinen Zeitpunkt,
     * ab dem das Projekt liefe, und die Projektliste stellt es ohnehin ans Ende.
     *
     * Laufen mehrere Projekte parallel, gewinnt das zuletzt gestartete - also
     * genau das, was in jeder Projektliste oben steht (Project::scopeChronological,
     * von dort auch der Gleichstandsbrecher über die Kennung).
     * Vorher gewann das zuerst endende; die Auswertungen wählten damit ein anderes
     * Projekt vor, als die Liste darüber an erster Stelle zeigte. Das offene Ende
     * ist dabei kein Vorrang, nur eine zweite Art, laufend zu sein.
     *
     * @param int[] $accessibleProjectIds
     */
    public function findCurrentProjectId(array $accessibleProjectIds): int
    {
        if ($accessibleProjectIds === []) {
            return 0;
        }

        $today = date('Y-m-d');

        $project = Project::whereIn('projects.id', $accessibleProjectIds)
            ->whereNotNull('start_date')
            ->where('start_date', '<=', $today)
            // Die Klammer ist tragend: Ohne sie bräche das ODER aus der UND-Kette
            // aus, und ein offenes Projekt käme auch dann zurück, wenn es gar
            // nicht zu den zugänglichen gehört.
            ->where(function ($query) use ($today): void {
                $query->whereNull('end_date')
                    ->orWhere('end_date', '>=', $today);
            })
            // Den Gleichstand bricht die Kennung, und zwar im Scope selbst:
            // Gleiches Startdatum und gleicher Name ließen die Reihenfolge sonst
            // offen, und die Vorauswahl wechselte zwischen zwei Aufrufen. Die
            // Zeile stand bis Lauf 123 hier und damit als einzige der
            // Aufrufstellen - siehe Project::scopeChronological().
            ->chronological()
            ->first();

        return $project ? (int) $project->id : 0;
    }

    /**
     * Alle dem Projekt zugeordneten Mitglieder, archivierte eingeschlossen.
     *
     * Ein Filter auf is_active würde ein archiviertes Mitglied unsichtbar machen,
     * ohne die Zuordnung zu lösen: als Kandidat erscheint es ebenfalls nicht, weil
     * getUsersNotInProject() bereits Zugeordnete ausblendet. Es hinge damit still
     * am Projekt und ließe sich über die Oberfläche nicht mehr entfernen.
     *
     * @return Collection<int, User>
     */
    public function getProjectMembers(int $projectId): Collection
    {
        return $this->projectMembersQuery($projectId)->get();
    }

    /**
     * Die Besetzung eines Projekts, wie sie beide Mitgliederansichten brauchen:
     * Listenspalten, Stimmgruppe samt Teilstimme, Namensreihenfolge.
     *
     * Beide Aufrufer standen bis hierher mit derselben Abfrage nebeneinander und
     * unterschieden sich nur darin, dass die Besetzungsansicht die Stimmgruppen
     * ungefiltert lud - gelesen wurden auch dort nur Name und Pivot. Eine gemeinsame
     * Quelle hält die beiden Seiten künftig zusammen; vorher konnte eine Änderung an
     * der einen Ansicht die andere unbemerkt zurücklassen.
     *
     * @return \Illuminate\Database\Eloquent\Builder<User>
     */
    private function projectMembersQuery(int $projectId)
    {
        $query = User::select(User::LIST_COLUMNS)
            ->whereHas('projects', function ($query) use ($projectId) {
                $query->where('project_id', $projectId);
            })
            ->with([
                // sub_voice_id kommt über die Relation selbst mit (User::voiceGroups()
                // deklariert withPivot); hier reicht die Spaltenauswahl.
                'voiceGroups' => function ($query) {
                    $query->select('voice_groups.id', 'voice_groups.name');
                },
                // Nur die Namen der Teilstimmen werden gebraucht; die Stimmgruppe hinter
                // einer Teilstimme mitzuladen wäre eine zusätzliche Query ohne Verwendung.
                'subVoices'
            ]);

        return $this->nameFormatter->applyNameOrder($query);
    }

    /**
     * Die Projektmitglieder samt ihren Anwesenheiten zu den stattgefundenen
     * Pflichtterminen des Projekts - die Grundlage der Auswertungstabelle.
     *
     * Archivierte Mitglieder stehen mit darin, erkennbar über `is_active` je
     * Zeile - dieselbe Grenze wie bei getProjectMembers() und
     * getProjectMembersGroupedByVoice(). Vorher filterte diese Abfrage auf
     * `is_active = 1`, und damit zeigte die Besetzungsansicht eines Projekts
     * jemanden, den die Anwesenheitstabelle desselben Projekts verschwieg -
     * einen Klick daneben. Mit dem Archivieren verschwand auch die erfasste
     * Anwesenheit eines ganzen Projekts aus der Tabelle, rückwirkend. Was
     * weiterhin nur den heutigen Chor zählt, sind die Kennzahlen daneben
     * (EvaluationController::onlyActive()).
     *
     * Stand bis zur Antwort auf Lauf 74 als `User::where('is_active', 1)` mitten
     * in EvaluationController::collectStats() und lud damit die ganze Zeile samt
     * Passwort-Hash. In eine Vorlage ging sie nie - der Controller verrechnet die
     * Modelle zu einem flachen Array -, aber sie stand außerhalb jeder Prüfung
     * der Abfrageschicht, und eine Zeile mehr in der Vorlagen-Übergabe hätte
     * daraus dasselbe gemacht wie bei der Empfängervorschau des Newsletters.
     *
     * Gelesen werden nur `id`, Vor- und Nachname, `is_active`, die Stimmgruppen
     * und die Anwesenheiten; die Listenspalten decken das ab.
     *
     * Die Anwesenheiten kommen eingegrenzt mit, nicht vollständig: Gezählt wird
     * allein über die Pflichttermine dieses Projekts, die schon stattgefunden
     * haben. Ohne die Eingrenzung zöge jede Person ihre gesamte
     * Anwesenheitsgeschichte mit, und die Filterung liefe danach in PHP.
     *
     * `$onlyUserId` schränkt auf eine Person ein - die Einzelauswertung stellt
     * dieselbe Frage für sich allein.
     *
     * @return Collection<int, User>
     */
    public function getMembersWithAttendances(int $projectId, ?int $onlyUserId = null): Collection
    {
        $query = User::select(User::LIST_COLUMNS)
            ->whereHas('projects', function ($relation) use ($projectId): void {
                $relation->where('projects.id', $projectId);
            })
            ->with(['voiceGroups', 'attendances' => function ($relation) use ($projectId): void {
                $relation->whereHas('event', function ($eventQuery) use ($projectId): void {
                    // Wie die Quote: Erst ein Termin, der vorbei ist, zählt mit.
                    $eventQuery->where('attendance_required', true)
                        ->where('ends_at', '<=', Carbon::now())
                        ->forProject($projectId);
                });
            }]);

        if ($onlyUserId !== null) {
            $query->where('users.id', $onlyUserId);
        }

        $this->nameFormatter->applyNameOrder($query);

        return $query->get();
    }

    /**
     * Alle Mitglieder, die dem Projekt noch nicht zugeordnet sind - archivierte
     * (deaktivierte) eingeschlossen. Ein archiviertes Mitglied darf einem Projekt
     * zugeordnet werden und wird mit der Zuordnung reaktiviert.
     *
     * @return Collection<int, User>
     */
    public function getUsersNotInProject(int $projectId): Collection
    {
        return $this->candidatesQuery($projectId)->get();
    }

    /**
     * Wie getUsersNotInProject(), nur eingeschränkt auf Mitglieder, die
     * mindestens einer der übergebenen Stimmgruppen angehören. Für das
     * stimmgruppen-beschränkte Recht zum Zuordnen: Die Kandidatenliste darf dort
     * keine Mitglieder fremder Stimmgruppen preisgeben. Eine leere Liste von
     * Stimmgruppen ergibt keine Kandidaten.
     *
     * Archivierte Mitglieder der eigenen Stimmgruppe stehen hier bewusst mit in der
     * Auswahl: die Zuordnung reaktiviert sie (siehe ProjectPersistence::addProjectMember()),
     * und das ist auch für dieses eingeschränkte Recht so gewollt.
     *
     * @param array<int> $voiceGroupIds
     * @return Collection<int, User>
     */
    public function getUsersNotInProjectForVoiceGroups(int $projectId, array $voiceGroupIds): Collection
    {
        if ($voiceGroupIds === []) {
            return new Collection();
        }

        return $this->candidatesQuery($projectId, $voiceGroupIds)->get();
    }

    /**
     * Die Kandidatenliste eines Projekts: die noch nicht zugeordneten Mitglieder,
     * mit den Listenspalten und in der konfigurierten Namensreihenfolge.
     *
     * Beide Aufrufer standen bis hierher mit derselben Abfrage nebeneinander und
     * unterschieden sich allein in der Einschränkung auf Stimmgruppen. Eine
     * gemeinsame Quelle hält die beiden Seiten künftig zusammen; vorher konnte eine
     * Änderung an der einen Liste die andere unbemerkt zurücklassen - dieselbe
     * Richtung wie bei projectMembersQuery() und UserQuery::orderedListQuery().
     *
     * @param array<int>|null $voiceGroupIds null = keine Einschränkung auf Stimmgruppen
     * @return \Illuminate\Database\Eloquent\Builder<User>
     */
    private function candidatesQuery(int $projectId, ?array $voiceGroupIds = null)
    {
        $query = User::select(User::LIST_COLUMNS)
            ->whereDoesntHave('projects', function ($relation) use ($projectId): void {
                $relation->where('project_id', $projectId);
            });

        if ($voiceGroupIds !== null) {
            $query->whereHas('voiceGroups', function ($relation) use ($voiceGroupIds): void {
                $relation->whereIn('voice_group_id', $voiceGroupIds);
            });
        }

        return $this->nameFormatter->applyNameOrder($query);
    }

    /**
     * Die Kennungen der Stimmgruppen, denen ein Mitglied angehört. Daran hängt
     * die Rechteprüfung für stimmgruppen-beschränkte Änderungen an der
     * Projektbesetzung. Ein unbekanntes Mitglied ergibt [].
     *
     * Geladen wird nur der Schlüssel: für eine Id-Liste werden die
     * Stimmgruppen-Modelle selbst nicht gebraucht.
     *
     * Gefragt wird von der Stimmgruppe aus, nicht vom Konto: So steht die
     * Antwort nach einer Runde zum Server fest. Zuvor lud der Lookup erst das
     * Mitglied und stellte danach die zweite Abfrage über die Beziehung -
     * dieselben zwei Runden, die ProjectMemberPolicy::loadAccessibleProjectIds()
     * schon hinter sich hat, und das an jedem Zuweisen und Entfernen eines
     * Projektmitglieds.
     *
     * Das Konto zuerst zu laden war dort nötig, wo die Beziehung daran hing: Ein
     * direktes User::find(...)->voiceGroups() bräche bei einem gelöschten
     * Mitglied mit einem Fatal Error ab. Von der Stimmgruppe aus fällt derselbe
     * Fall von selbst auf die leere Liste - und damit aus dem
     * stimmgruppen-beschränkten Recht heraus, genau wie bisher.
     *
     * Die Reihenfolge bleibt die von User::voiceGroups() (`voice_groups.id`
     * aufsteigend). Sie spielt für den array_intersect() der Rechteprüfung keine
     * Rolle, aber eine Id-Liste, deren Reihenfolge der Treiber bestimmt, lädt zu
     * einem Test ein, der nur zufällig grün ist.
     *
     * @return array<int>
     */
    public function getUserVoiceGroupIds(int $userId): array
    {
        if ($userId <= 0) {
            // Leer ohne Datenbankzugriff - dieselbe Abkürzung wie in
            // getProjectsByIds(): Kein Konto trägt eine Kennung <= 0.
            return [];
        }

        return VoiceGroup::query()
            ->select('voice_groups.id')
            ->whereHas('users', function ($relation) use ($userId): void {
                $relation->where('users.id', $userId);
            })
            ->orderBy('voice_groups.id')
            ->pluck('voice_groups.id')
            // Nicht `->map('intval')`: Collection::map() reicht den Schlüssel als
            // zweites Argument weiter, und das ist bei intval() die Zahlenbasis. Aus
            // der zweiten Id einer Liste würde damit intval($id, 1), aus der dritten
            // intval($id, 2) - bei String-Werten aus dem Treiber also stillschweigend
            // falsche Ids.
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Wahr, wenn es das Mitglied überhaupt gibt.
     *
     * getUserVoiceGroupIds() liefert für ein unbekanntes Mitglied dasselbe leere
     * Array wie für eines ohne Stimmgruppe - die Existenz muss deshalb getrennt
     * geprüft werden, bevor eine Zuordnung in den Fremdschlüssel läuft.
     */
    public function userExists(int $userId): bool
    {
        return User::whereKey($userId)->exists();
    }

    /**
     * Die Projektbesetzung, nach Stimmgruppe und Teilstimme gruppiert, wie die
     * Besetzungsansicht der Auswertungen sie anzeigt.
     *
     * Geladen wird hier, geformt in ProjectCastingGroups::build() - dort stehen
     * auch die Sammelschlüssel und die beiden Sortierungen, und dort ist
     * festgehalten, warum. Die Gliederung stand bis zur Antwort auf Lauf 116 in
     * dieser Methode, also mitten in der Abfrageschicht, obwohl sie mit dem Laden
     * nichts zu tun hat.
     *
     * @return array<string, array<string, list<array<string, mixed>>>>
     */
    public function getProjectMembersGroupedByVoice(int $projectId): array
    {
        return ProjectCastingGroups::build($this->projectMembersQuery($projectId)->get());
    }
}
