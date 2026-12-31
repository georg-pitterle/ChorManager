<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Project;
use App\Models\VoiceGroup;
use Illuminate\Database\Eloquent\Collection;

/**
 * Das Probenmaterial einer Person: die Projekte, in denen sie mitsingt, mit Liedern,
 * Dateien und Links.
 *
 * Die Abfrage stand im DownloadController. Seit "Offline üben" braucht sie auch die
 * Dateiliste für das Gerät, und beide müssen dasselbe zeigen. Alles ist read-only.
 */
class RehearsalMaterialQuery
{
    /**
     * @return Collection<int, Project>
     */
    public function projectsForUser(int $userId): Collection
    {
        return Project::query()
            ->select('projects.*')
            ->join('project_users', 'project_users.project_id', '=', 'projects.id')
            ->where('project_users.user_id', $userId)
            // Ohne eigene Fassung der Reihenfolge: Sie steht an der Beziehung
            // (Project::assignedSongs(), Song::linkResources()) bzw. im Scope
            // Attachment::byFileName(). Hier standen die Lieder nach `title` ohne
            // zweiten Sortierschlüssel und die Anhänge ebenso - WebdavTreeService
            // hatte ihn für dieselben Zeilen längst.
            ->with([
                'assignedSongs',
                'assignedSongs.attachments' => function ($query) {
                    $query->byFileName();
                },
                'assignedSongs.linkResources',
            ])
            // Ohne distinct(): project_users trägt den Primärschlüssel
            // (project_id, user_id), je Projekt gibt es zu einer Person also
            // höchstens eine Zeile und der JOIN kann nichts vervielfachen. Dieselbe
            // Entscheidung wie in ProjectQuery::getAccessibleProjects(), wo dasselbe
            // distinct() an demselben JOIN entfallen ist: Es deckte nichts ab, las
            // sich aber so, als wären Doppelte möglich - und die beiden Abfragen
            // sagten damit zwei verschiedene Dinge über dieselbe Tabelle. Dass es
            // keine Doppelten gibt, hält
            // RehearsalMaterialQueryFeatureTest::testEveryProjectAppearsExactlyOnce()
            // fest.
            ->chronological()
            ->get();
    }

    /**
     * Stimmgruppen in Anzeigereihenfolge, für RehearsalFileGroups::build().
     *
     * @return list<string>
     */
    public function voiceGroupNames(): array
    {
        return array_values(
            VoiceGroup::orderBy('id')->pluck('name')->map(fn ($name) => (string) $name)->all()
        );
    }
}
