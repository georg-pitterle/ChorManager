<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Project;
use App\Models\VoiceGroup;
use App\Models\VoiceGroupList;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Collection;

/**
 * Die Abfragen der Stimmgruppenlisten.
 *
 * Sie standen im VoiceGroupListController. Eine leere Liste von Stimmgruppen ergibt
 * eine leere Antwort ohne Abfrage.
 */
class VoiceGroupListQuery
{
    /**
     * @param list<int> $voiceGroupIds
     * @return array<string, VoiceGroup> nach Name
     */
    public function voiceGroupsByName(array $voiceGroupIds): array
    {
        if ($voiceGroupIds === []) {
            return [];
        }

        return VoiceGroup::query()->whereIn('id', $voiceGroupIds)->get()->keyBy('name')->all();
    }

    /**
     * Die Spalten kommen mit: Die Übersicht zeigt je Liste den Stand ihrer ersten
     * Häkchen-Spalte und holte sie bis hierher je Liste mit einer eigenen Abfrage
     * ($list->columns() im Rumpf von VoiceGroupListController::summary()). Eine
     * archivierte Liste bleibt in der Übersicht stehen, die Listen sammeln sich
     * über die Jahre also an - und die Seite wurde mit jeder einzelnen langsamer.
     * Dieselbe Richtung wie bei SongQuery::forIndex(), das seine Anhänge und
     * Kategorien ebenfalls vorab lädt.
     *
     * Die Reihenfolge der Spalten bleibt die von VoiceGroupList::columns()
     * (`sort_order`, dann `id`) - das Vorladen ändert daran nichts, und "die erste
     * Häkchen-Spalte" meint damit weiter dieselbe.
     *
     * @param list<int> $voiceGroupIds
     * @return Collection<int, VoiceGroupList> mit ihrem Projekt und ihren Spalten, nach Titel
     */
    public function listsForVoiceGroups(array $voiceGroupIds): Collection
    {
        if ($voiceGroupIds === []) {
            return collect();
        }

        return VoiceGroupList::query()
            ->with(['project', 'columns'])
            ->whereIn('voice_group_id', $voiceGroupIds)
            ->orderBy('title')
            // Zwei gleich betitelte Listen lassen die Reihenfolge sonst dem
            // Treiber, und die Übersicht stand damit zwischen zwei Aufrufen
            // verschieden herum.
            ->orderBy('id')
            ->get();
    }

    /**
     * Die Projekte, zu denen eine Liste dieser Stimmgruppen gehören darf: Projekte, in
     * denen mindestens ein aktives Mitglied einer der Stimmgruppen mitwirkt - dazu das
     * bisherige Projekt der Liste, damit eine Bearbeitung es nicht verliert.
     *
     * "Aktiv" steht hier, weil die Zeilen der Liste genauso entstehen:
     * VoiceGroupListRows::members() filtert auf `users.is_active = 1`. Ohne den Filter
     * zählte die Auswahl archivierte Mitglieder mit und bot ein Projekt an, dessen
     * Liste danach leer blieb - das Formular verspricht daneben "nur die
     * Projektmitglieder der Stimmgruppe" und hätte niemanden geliefert. Dieselbe
     * Forderung wie bei SponsoringQuery::isAssignable(): Angebot und Gegenprobe
     * derselben Frage dürfen nicht auseinanderlaufen, hier Angebot und Zeilenaufbau.
     * Festgehalten in
     * VoiceGroupListQueryFeatureTest::testOnlyActiveMembersMakeAProjectSelectable().
     *
     * Die Reihenfolge kommt aus Project::scopeChronological() und stand hier zuvor
     * abgeschrieben daneben - genau das, was der Scope verhindern soll: Wer ihn ändert,
     * ändert jede Projektliste außer dieser, und die Auswahl der Liste läse sich dann
     * anders geordnet als die Projektübersicht daneben. Dass beide Seiten dieselbe
     * Reihenfolge liefern, hält
     * VoiceGroupListQueryFeatureTest::testTheProjectChoiceFollowsTheSharedProjectOrder()
     * fest.
     *
     * Die Klammer um die beiden Bedingungen ist tragend - dieselbe Lage wie in
     * ProjectQuery::findCurrentProjectId(). Ungeklammert hing das ODER an der Spitze
     * der UND-Kette; dass dabei nichts kaputtging, lag allein daran, dass
     * Project::scopeChronological() nur sortiert. Eine Bedingung mehr dort oder an der
     * Aufrufkette, und das ODER bricht aus: Jedes Projekt wäre wählbar, auch eines,
     * in dem keine dieser Stimmgruppen mitwirkt.
     *
     * @param list<int> $voiceGroupIds
     * @return Collection<int, Project>
     */
    public function allowedProjects(array $voiceGroupIds, ?int $currentProjectId = null): Collection
    {
        if ($voiceGroupIds === [] && $currentProjectId === null) {
            return collect();
        }

        return Project::query()
            ->where(static function ($query) use ($voiceGroupIds, $currentProjectId): void {
                // Ohne Stimmgruppen trägt die Mitwirkung nichts bei. Das muss
                // ausdrücklich dastehen: Eine Klammer ohne Bedingung ließe jedes
                // Projekt durch - also das Gegenteil von "keine Stimmgruppe, kein
                // Projekt". Das bisherige Projekt bleibt daneben erhalten, sonst
                // hätte der Kurzschluss von vorhin es weiter verschluckt.
                if ($voiceGroupIds === []) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->whereExists(static function ($sub) use ($voiceGroupIds): void {
                        $sub->selectRaw('1')
                            ->from('project_users')
                            ->join('user_voice_groups', 'user_voice_groups.user_id', '=', 'project_users.user_id')
                            ->join('users', 'users.id', '=', 'project_users.user_id')
                            ->whereColumn('project_users.project_id', 'projects.id')
                            ->whereIn('user_voice_groups.voice_group_id', $voiceGroupIds)
                            // Nur aktive Mitglieder, wie beim Zeilenaufbau der Liste.
                            ->where('users.is_active', 1);
                    });
                }

                if ($currentProjectId !== null) {
                    $query->orWhere('projects.id', $currentProjectId);
                }
            })
            ->chronological()
            ->get(['id', 'name', 'start_date']);
    }

    /**
     * Welche der übergebenen Stimmgruppen in welchem Projekt mitwirken - die
     * Auswahl von allowedProjects() aufgeteilt auf die einzelnen Stimmgruppen.
     *
     * Der Dialog "Neue Liste" braucht die Aufteilung, weil er die Stimmgruppe erst
     * abfragt: Sein Projektfeld bietet die Projekte aller zugänglichen Stimmgruppen
     * an und engt sich an diesen Kennungen auf die gewählte Gruppe ein
     * (public/js/voice-group-list-projects.js). Geprüft wird beim Speichern
     * weiterhin mit allowedProjects([$gruppe]) - ohne die Einengung bot das Feld ein
     * Projekt an, das das Speichern danach ablehnte, und der eingegebene Titel war
     * weg.
     *
     * Eine Abfrage für alle Gruppen und nicht je Gruppe eine: Die Zahl der
     * zugänglichen Stimmgruppen ist klein, aber eine Abfrage je Zeile einer Auswahl
     * ist genau das N+1, das frühere Läufe an anderer Stelle abgeräumt haben.
     *
     * Dass die Aufteilung dasselbe sagt wie die Abfrage, gegen die geprüft wird,
     * hält
     * VoiceGroupListQueryFeatureTest::testTheSplitByVoiceGroupAgreesWithTheCheckedChoice()
     * fest. Deshalb steht hier auch derselbe Filter auf aktive Mitglieder wie dort:
     * Zwei Formulierungen derselben Frage dürfen nicht auseinanderlaufen.
     *
     * Das bisherige Projekt einer Liste kennt die Aufteilung nicht - sie dient dem
     * Anlegen, und dort gibt es noch keines. Der Bearbeiten-Dialog fragt
     * allowedProjects() unmittelbar für seine eine Stimmgruppe.
     *
     * @param list<int> $voiceGroupIds
     * @return array<int, list<int>> Projekt => Stimmgruppen, aufsteigend
     */
    public function voiceGroupIdsByProject(array $voiceGroupIds): array
    {
        if ($voiceGroupIds === []) {
            return [];
        }

        $rows = Capsule::table('project_users')
            ->join('user_voice_groups', 'user_voice_groups.user_id', '=', 'project_users.user_id')
            ->join('users', 'users.id', '=', 'project_users.user_id')
            ->whereIn('user_voice_groups.voice_group_id', $voiceGroupIds)
            ->where('users.is_active', 1)
            ->distinct()
            ->get(['project_users.project_id', 'user_voice_groups.voice_group_id']);

        $byProject = [];
        foreach ($rows as $row) {
            $byProject[(int) $row->project_id][] = (int) $row->voice_group_id;
        }

        // Aufsteigend und nicht in der Reihenfolge des Treibers: Die Vorlage schreibt
        // die Kennungen in ein data-Attribut, und ein Test darauf wäre sonst nur
        // zufällig grün - dieselbe Begründung wie bei
        // ProjectQuery::getUserVoiceGroupIds().
        foreach ($byProject as &$ids) {
            sort($ids);
        }

        return $byProject;
    }
}
