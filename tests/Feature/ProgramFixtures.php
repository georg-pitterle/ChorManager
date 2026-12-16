<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Program;
use App\Models\ProgramItem;
use App\Models\Project;
use App\Models\ProjectSongAssignment;
use App\Models\Song;
use App\Models\User;
use App\Services\Audience\AudienceFilterService;
use App\Util\PasswordHasher;
use Carbon\Carbon;

/**
 * Bausteine für die Tests der Konzertprogramme: Projekt, Termin mit Zielgruppe,
 * Lied mit Projektzuordnung, Programm mit Punkten, Sitzung.
 */
trait ProgramFixtures
{
    private function makeProgramProject(string $name = 'Frühjahrskonzert'): Project
    {
        return Project::create(['name' => $name . ' ' . bin2hex(random_bytes(4))]);
    }

    /**
     * Termin am 14.03.2027 um 19:30. Die Zielgruppe enthält die übergebenen
     * Projekte; ohne Projekte hat der Termin keine Zielgruppe.
     */
    private function makeProgramEvent(array $projects = [], bool $allDay = false, string $title = 'Konzert'): Event
    {
        $start = Carbon::create(2027, 3, 14, 19, 30);
        $event = Event::create([
            'title' => $title . ' ' . bin2hex(random_bytes(3)),
            'starts_at' => $allDay ? $start->copy()->startOfDay() : $start,
            'ends_at' => $allDay ? $start->copy()->endOfDay() : $start->copy()->addHours(2),
            'is_all_day' => $allDay,
            'location' => 'Pfarrkirche',
        ]);

        if ($projects !== []) {
            (new AudienceFilterService())->create(
                ['project' => array_map(static fn(Project $project): int => (int) $project->id, $projects)],
                'event_id',
                (int) $event->id
            );
        }

        return $event;
    }

    private function makeProgramSong(
        string $title,
        ?int $duration = null,
        ?Project $assignTo = null,
        ?string $composer = null,
        ?string $arranger = null
    ): Song {
        $song = Song::create([
            'title' => $title . ' ' . bin2hex(random_bytes(3)),
            'composer' => $composer,
            'arranger' => $arranger,
            'duration_seconds' => $duration,
        ]);

        if ($assignTo !== null) {
            ProjectSongAssignment::create(['project_id' => $assignTo->id, 'song_id' => $song->id]);
        }

        return $song;
    }

    private function makeProgram(Event $event, ?Project $project): Program
    {
        return Program::create(['event_id' => $event->id, 'project_id' => $project?->id]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function makeProgramItem(Program $program, array $attributes): ProgramItem
    {
        $position = (int) $program->items()->max('position') + 1;
        $type = (string) ($attributes['type'] ?? ProgramItem::TYPE_OTHER);

        return ProgramItem::create(array_merge([
            'program_id' => $program->id,
            'position' => $position,
            'type' => $type,
            'show_in_booklet' => ProgramItem::defaultShowInBooklet($type),
        ], $attributes));
    }

    private function makeProgramManager(): User
    {
        return User::create([
            'first_name' => 'Programm',
            'last_name' => 'Planerin',
            'email' => 'program-' . bin2hex(random_bytes(6)) . '@example.test',
            'password' => PasswordHasher::hash('x'),
            'is_active' => 1,
        ]);
    }

    /** @return array<string, mixed> */
    private function programSession(User $user, bool $canManage = true): array
    {
        return [
            'user_id' => (int) $user->id,
            'can_manage_programs' => $canManage,
        ];
    }
}
