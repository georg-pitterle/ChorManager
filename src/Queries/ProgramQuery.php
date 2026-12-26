<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Program;
use App\Models\ProgramItem;
use App\Models\Project;
use App\Models\Song;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;

/**
 * Lesewege der Konzertprogramme.
 */
final class ProgramQuery
{
    /**
     * Programme kommender Termine (ab heute, früheste zuerst) oder vergangener
     * (neueste zuerst), mit Termin, Projekt und Punkten samt Lied.
     *
     * @return Collection<int, Program>
     */
    public function forOverview(bool $past): Collection
    {
        return Program::query()
            ->select('programs.*')
            ->join('events', 'events.id', '=', 'programs.event_id')
            ->where('events.starts_at', $past ? '<' : '>=', Carbon::today())
            ->orderBy('events.starts_at', $past ? 'desc' : 'asc')
            // Zwei Termine zur selben Zeit lassen die Reihenfolge sonst dem
            // Treiber; die Übersicht stand damit zwischen zwei Aufrufen
            // verschieden herum. Die Kennung ist qualifiziert, weil der JOIN
            // `events.id` daneben stellt.
            ->orderBy('programs.id', 'asc')
            ->with(['event', 'project', 'items.song'])
            ->get();
    }

    /**
     * Alle Programme als Vorlage zum Kopieren, neueste Termine zuerst.
     *
     * @return Collection<int, Program>
     */
    public function copySources(): Collection
    {
        return Program::query()
            ->select('programs.*')
            ->join('events', 'events.id', '=', 'programs.event_id')
            ->orderBy('events.starts_at', 'desc')
            // Gleichstandsbrecher wie in forOverview().
            ->orderBy('programs.id', 'asc')
            ->with(['event', 'project'])
            ->get();
    }

    public function programIdForEvent(int $eventId): ?int
    {
        $id = Program::where('event_id', $eventId)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @return Collection<int, Project> */
    public function projectsForSelect(): Collection
    {
        return Project::query()->chronological()->get(['id', 'name']);
    }

    /**
     * Die Lieder des Programmprojekts für die Auswahl, alphabetisch.
     *
     * @return list<\App\Models\Song>
     */
    public function projectSongsForSelect(Program $program): array
    {
        if ($program->project_id === null) {
            return [];
        }

        return Song::query()
            ->assignedToProject((int) $program->project_id)
            ->orderBy('title')
            // Zwei Lieder mit demselben Titel lassen die Reihenfolge sonst
            // offen, und an dieser Auswahl hängt mehr als ihre Anzeige:
            // `templates/programs/_item_form.twig` nimmt das erste Lied als
            // Vorbelegung. Dieselbe Lage wie bei
            // ProjectQuery::findCurrentProjectId().
            ->orderBy('id')
            ->get(['id', 'title', 'duration_seconds'])
            ->values()
            ->all();
    }

    /** Der Punkt nur, wenn er zu diesem Programm gehört. */
    public function itemOfProgram(Program $program, int $itemId): ?ProgramItem
    {
        return ProgramItem::where('program_id', $program->id)->where('id', $itemId)->first();
    }
}
