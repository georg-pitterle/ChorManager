<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Models\AudienceFilterCondition;
use App\Models\Event;
use App\Models\Program;
use App\Models\ProgramItem;
use App\Models\Project;
use App\Models\ProjectSongAssignment;
use App\Models\Song;
use App\Util\DurationFormat;
use App\Util\InputValidator;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Fachlogik der Konzertprogramme: anlegen, kopieren, Punkte pflegen,
 * umsortieren und mit der Liedliste des Projekts abgleichen.
 *
 * Jede Abweisung kommt als ProgramValidationException mit deutscher Meldung;
 * geändert wird dann nichts.
 */
final class ProgramService
{
    public const START_EMPTY = 'empty';
    public const START_ALL_SONGS = 'all_songs';
    public const START_COPY = 'copy';

    public const STARTS = [self::START_EMPTY, self::START_ALL_SONGS, self::START_COPY];

    public const FLAG_SONG_DELETED = 'Lied gelöscht';
    public const FLAG_NOT_IN_PROJECT = 'nicht mehr im Projekt';

    private const COPIED_FIELDS = [
        'position', 'type', 'song_id', 'title', 'composer', 'arranger', 'performers',
        'duration_seconds', 'notes', 'show_in_booklet',
    ];

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * Voreinstellung "im Programmheft" je Punktart, für das Formular.
     *
     * @return array<string, bool>
     */
    public function bookletDefaults(): array
    {
        $defaults = [];
        foreach (ProgramItem::TYPES as $type) {
            $defaults[$type] = ProgramItem::defaultShowInBooklet($type);
        }

        return $defaults;
    }

    /** Das Projekt der Zielgruppe, wenn sie genau eines nennt. */
    public function suggestedProjectId(Event $event): ?int
    {
        $ids = AudienceFilterCondition::query()
            ->whereIn('audience_filter_id', $event->audienceFilters()->select('audience_filters.id'))
            ->where('category', AudienceFilterCondition::CATEGORY_PROJECT)
            ->distinct()
            ->pluck('reference_id')
            ->map(static fn($id): int => (int) $id)
            ->values()
            ->all();

        return count($ids) === 1 ? $ids[0] : null;
    }

    public function create(Event $event, int $projectId, string $start, ?int $copyFromProgramId, int $userId): Program
    {
        if (Program::where('event_id', $event->id)->exists()) {
            throw new ProgramValidationException('Dieser Termin hat schon ein Programm.');
        }
        if (!in_array($start, self::STARTS, true)) {
            throw new ProgramValidationException('Bitte wählen, womit das Programm beginnt.');
        }
        $project = Project::find($projectId);
        if ($project === null) {
            throw new ProgramValidationException('Bitte ein Projekt wählen.');
        }
        $source = null;
        if ($start === self::START_COPY) {
            $source = $copyFromProgramId === null ? null : Program::find($copyFromProgramId);
            if ($source === null) {
                throw new ProgramValidationException('Bitte das Programm wählen, das kopiert werden soll.');
            }
        }

        $program = DB::connection()->transaction(function () use ($event, $project, $start, $source, $userId): Program {
            $program = Program::create([
                'event_id' => $event->id,
                'project_id' => $project->id,
                'created_by_user_id' => $userId > 0 ? $userId : null,
            ]);

            if ($start === self::START_ALL_SONGS) {
                $this->appendSongRows($program, $this->projectSongs((int) $project->id));
            }
            if ($source !== null) {
                foreach ($source->items()->get() as $item) {
                    ProgramItem::create(['program_id' => $program->id] + $item->only(self::COPIED_FIELDS));
                }
            }

            return $program;
        });

        $this->logger->info('Konzertprogramm angelegt', [
            'event' => $source === null ? 'program.created' : 'program.copied',
            'program_id' => (int) $program->id,
            'event_id' => (int) $event->id,
            'source_program_id' => $source?->id,
        ]);

        return $program;
    }

    /**
     * @param array<string, mixed> $input
     * @param bool $mayEditSongDuration Darf die Person das Repertoire pflegen? Nur dann
     *        geht die eingegebene Liedlänge ins Lied zurück.
     * @param int|null $position Stelle ab 1, an die der Punkt kommt; die Punkte ab dort
     *        rücken eins nach. Ohne Angabe oder hinter dem Ende hängt er hinten an.
     */
    public function addItem(
        Program $program,
        array $input,
        bool $mayEditSongDuration = false,
        ?int $position = null
    ): ProgramItem {
        $attributes = $this->itemAttributes($program, $input, null);
        $attributes['program_id'] = $program->id;
        $end = (int) $program->items()->max('position') + 1;
        $attributes['position'] = $position === null ? $end : max(1, min($position, $end));
        $songDuration = $this->songDurationInput($attributes, $input, $mayEditSongDuration);

        return DB::connection()->transaction(function () use ($program, $attributes, $songDuration): ProgramItem {
            ProgramItem::where('program_id', $program->id)
                ->where('position', '>=', $attributes['position'])
                ->increment('position');
            $item = ProgramItem::create($attributes);
            $this->writeSongDuration($item, $songDuration);

            return $item;
        });
    }

    /**
     * @param array<string, mixed> $input
     * @param bool $mayEditSongDuration siehe addItem()
     */
    public function updateItem(ProgramItem $item, array $input, bool $mayEditSongDuration = false): ProgramItem
    {
        $program = $item->program()->firstOrFail();
        $attributes = $this->itemAttributes($program, $input, $item);
        $songDuration = $this->songDurationInput($attributes, $input, $mayEditSongDuration);

        DB::connection()->transaction(function () use ($item, $attributes, $songDuration): void {
            $item->fill($attributes);
            $item->save();
            $this->writeSongDuration($item, $songDuration);
        });

        return $item;
    }

    /**
     * Die Liedlänge, die ins Repertoire zurückgeht - oder false, wenn nichts zu tun ist.
     *
     * Das Formular schickt mit, zu welchem Lied der Wert im Feld gehört
     * (duration_song_id) und was beim Öffnen darin stand (duration_original).
     * Geschrieben wird nur, wenn der Wert zum gewählten Lied gehört und wirklich
     * geändert wurde. Sonst landete beim Wechsel der Art oder des Lieds der Wert
     * eines anderen Punkts im Lied, und schon das Speichern einer Notiz setzte eine
     * inzwischen im Repertoire geänderte Länge still zurück. Ein geleertes Feld
     * löscht die Länge; leer bleibt leer und ändert nichts.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $input
     */
    private function songDurationInput(array $attributes, array $input, bool $allowed): int|null|false
    {
        if (!$allowed || $attributes['type'] !== ProgramItem::TYPE_SONG || !array_key_exists('duration', $input)) {
            return false;
        }
        $fieldSongId = (int) InputValidator::asString($input['duration_song_id'] ?? null);
        if ($fieldSongId === 0 || $fieldSongId !== (int) $attributes['song_id']) {
            return false;
        }

        $duration = $this->duration($input['duration']);
        try {
            $original = DurationFormat::parse(InputValidator::asString($input['duration_original'] ?? null));
        } catch (InvalidArgumentException) {
            $original = null;
        }

        return $duration === $original ? false : $duration;
    }

    private function writeSongDuration(ProgramItem $item, int|null|false $duration): void
    {
        if ($duration === false || $item->song_id === null) {
            return;
        }
        $song = Song::find($item->song_id);
        if ($song === null || $song->duration_seconds === $duration) {
            return;
        }

        $previous = $song->duration_seconds;
        $song->forceFill(['duration_seconds' => $duration])->save();

        $this->logger->info('Liedlänge aus dem Programmplaner ins Repertoire übernommen', [
            'event' => 'program.song_duration_updated',
            'song_id' => (int) $song->id,
            'program_id' => (int) $item->program_id,
            'previous_seconds' => $previous,
            'duration_seconds' => $duration,
        ]);
    }

    public function deleteItem(ProgramItem $item): void
    {
        DB::connection()->transaction(function () use ($item): void {
            $program = $item->program()->firstOrFail();
            $item->delete();
            $this->renumber($program, $program->items()->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all());
        });
    }

    /**
     * @param list<int> $itemIds
     */
    public function reorder(Program $program, array $itemIds): void
    {
        $current = $program->items()->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();
        $given = array_map('intval', $itemIds);
        $sortedCurrent = $current;
        $sortedGiven = $given;
        sort($sortedCurrent);
        sort($sortedGiven);

        if ($sortedCurrent !== $sortedGiven) {
            throw new ProgramValidationException(
                'Die Reihenfolge passt nicht mehr zum Programm. Bitte die Seite neu laden.'
            );
        }

        DB::connection()->transaction(fn() => $this->renumber($program, $given));
    }

    /** @return Collection<int, Song> */
    public function missingProjectSongs(Program $program): Collection
    {
        if ($program->project_id === null) {
            return new Collection();
        }

        $planned = $program->items()
            ->where('type', ProgramItem::TYPE_SONG)
            ->whereNotNull('song_id')
            ->pluck('song_id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();

        return $this->projectSongs((int) $program->project_id)
            ->reject(static fn(Song $song): bool => in_array((int) $song->id, $planned, true))
            ->values();
    }

    /**
     * Alle Projektlieder für die Palette des Planers, mit der Angabe, ob sie schon im
     * Ablauf stehen. Geplante bleiben in der Liste: Entfernt man ein Lied aus dem
     * Ablauf, blendet der Planer es wieder ein, ohne die Seite neu zu laden.
     *
     * @return list<array{id: int, title: string, duration_label: ?string, planned: bool}>
     */
    public function projectSongsWithPlanned(Program $program): array
    {
        if ($program->project_id === null) {
            return [];
        }

        $missing = $this->missingProjectSongs($program)
            ->map(static fn(Song $song): int => (int) $song->id)
            ->all();

        return $this->projectSongs((int) $program->project_id)
            ->map(static fn(Song $song): array => [
                'id' => (int) $song->id,
                'title' => (string) $song->title,
                'duration_label' => $song->duration_seconds === null
                    ? null
                    : DurationFormat::label((int) $song->duration_seconds),
                'planned' => !in_array((int) $song->id, $missing, true),
            ])
            ->values()
            ->all();
    }

    /** @return array<int, string> Item-ID => Hinweis */
    public function flaggedItemIds(Program $program): array
    {
        $projectSongIds = $program->project_id === null
            ? null
            : $this->projectSongIdList((int) $program->project_id);

        $flags = [];
        foreach ($program->items()->where('type', ProgramItem::TYPE_SONG)->get() as $item) {
            if ($item->song_id === null) {
                $flags[(int) $item->id] = self::FLAG_SONG_DELETED;
            } elseif ($projectSongIds !== null && !in_array((int) $item->song_id, $projectSongIds, true)) {
                $flags[(int) $item->id] = self::FLAG_NOT_IN_PROJECT;
            }
        }

        return $flags;
    }

    /**
     * @param list<int> $songIds
     */
    public function appendSongs(Program $program, array $songIds): void
    {
        $wanted = array_map('intval', $songIds);
        $songs = $this->missingProjectSongs($program)
            ->filter(static fn(Song $song): bool => in_array((int) $song->id, $wanted, true));

        DB::connection()->transaction(fn() => $this->appendSongRows($program, $songs));
    }

    public function changeProject(Program $program, int $projectId): void
    {
        if (Project::find($projectId) === null) {
            throw new ProgramValidationException('Bitte ein Projekt wählen.');
        }

        $program->project_id = $projectId;
        $program->save();

        $this->logger->info('Projekt eines Konzertprogramms geändert', [
            'event' => 'program.project_changed',
            'program_id' => (int) $program->id,
            'project_id' => $projectId,
        ]);
    }

    public function delete(Program $program): void
    {
        $programId = (int) $program->id;
        $eventId = (int) $program->event_id;
        $program->delete();

        $this->logger->info('Konzertprogramm gelöscht', [
            'event' => 'program.deleted',
            'program_id' => $programId,
            'event_id' => $eventId,
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function itemAttributes(Program $program, array $input, ?ProgramItem $existing): array
    {
        $type = trim(InputValidator::asString($input['type'] ?? null));
        if (!in_array($type, ProgramItem::TYPES, true)) {
            throw new ProgramValidationException('Unbekannte Art des Programmpunkts.', 'type');
        }

        $attributes = [
            'type' => $type,
            'song_id' => null,
            'title' => $this->text($input['title'] ?? null),
            'composer' => null,
            'arranger' => null,
            'performers' => $this->text($input['performers'] ?? null),
            'duration_seconds' => null,
            'notes' => $this->longText($input['notes'] ?? null),
        ];

        if ($type === ProgramItem::TYPE_SONG) {
            $songId = (int) InputValidator::asString($input['song_id'] ?? null);
            if ($existing !== null && $this->keepsItsSong($existing, $songId)) {
                // Das bisherige Lied darf bleiben, auch wenn es nicht mehr im Projekt
                // steht oder gelöscht ist - sonst tauschte schon das Ändern der Notiz
                // still das Lied aus. Geprüft wird nur ein neu gewähltes Lied.
                $attributes['song_id'] = $existing->song_id;
                $attributes['title'] = $existing->song !== null ? (string) $existing->song->title : $existing->title;
            } else {
                $song = $this->projectSong($program, $songId);
                $attributes['song_id'] = $song->id;
                $attributes['title'] = (string) $song->title;
            }
        } else {
            if ($attributes['title'] === null && !in_array($type, ProgramItem::TITLE_OPTIONAL, true)) {
                throw new ProgramValidationException('Bitte einen Titel angeben.', 'title');
            }
            $attributes['duration_seconds'] = $this->duration($input['duration'] ?? null);
        }

        if ($type === ProgramItem::TYPE_EXTERNAL_SONG) {
            $attributes['composer'] = $this->text($input['composer'] ?? null);
            $attributes['arranger'] = $this->text($input['arranger'] ?? null);
        }

        if (array_key_exists('show_in_booklet', $input)) {
            $attributes['show_in_booklet'] = InputValidator::asString($input['show_in_booklet']) === '1';
        } elseif ($existing === null) {
            $attributes['show_in_booklet'] = ProgramItem::defaultShowInBooklet($type);
        }

        return $attributes;
    }

    /** Bleibt ein Liedpunkt beim Bearbeiten bei seinem Lied (oder dem gelöschten)? */
    private function keepsItsSong(ProgramItem $existing, int $songId): bool
    {
        if ($existing->type !== ProgramItem::TYPE_SONG) {
            return false;
        }

        return $existing->song_id === null ? $songId === 0 : $songId === (int) $existing->song_id;
    }

    private function projectSong(Program $program, int $songId): Song
    {
        if ($program->project_id === null) {
            throw new ProgramValidationException('Bitte zuerst ein Projekt für das Programm wählen.', 'song_id');
        }
        if (!in_array($songId, $this->projectSongIdList((int) $program->project_id), true)) {
            throw new ProgramValidationException('Dieses Lied ist dem Projekt nicht zugeordnet.', 'song_id');
        }

        return Song::findOrFail($songId);
    }

    /** @return Collection<int, Song> */
    private function projectSongs(int $projectId): Collection
    {
        return Song::query()
            ->assignedToProject($projectId)
            ->orderBy('title')
            ->orderBy('id')
            ->get();
    }

    /** @return list<int> */
    private function projectSongIdList(int $projectId): array
    {
        return ProjectSongAssignment::where('project_id', $projectId)
            ->pluck('song_id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param iterable<Song> $songs
     */
    private function appendSongRows(Program $program, iterable $songs): void
    {
        $position = (int) $program->items()->max('position');
        foreach ($songs as $song) {
            ProgramItem::create([
                'program_id' => $program->id,
                'position' => ++$position,
                'type' => ProgramItem::TYPE_SONG,
                'song_id' => $song->id,
                'title' => (string) $song->title,
                'show_in_booklet' => ProgramItem::defaultShowInBooklet(ProgramItem::TYPE_SONG),
            ]);
        }
    }

    /**
     * Schreibt die neuen Positionen in einer einzigen Anweisung.
     *
     * Vorher lief je Punkt ein eigenes UPDATE; ein Verschieben per Drag-and-drop in
     * einem Programm mit zwanzig Punkten kostete damit zwanzig Abfragen, obwohl es
     * ein Vorgang ist. Ein `CASE` über die Kennungen macht daraus eine.
     *
     * Die Werte im `CASE` stehen roh im SQL - anders lässt sich ein `CASE` nicht
     * binden. Unbedenklich ist das nur, weil beides selbst gebildete Ganzzahlen sind:
     * die Kennungen durch `(int)` der Aufrufer, die Positionen durch den Zähler dieser
     * Schleife. Welche Zeilen getroffen werden, entscheidet weiterhin eine gebundene
     * Abfrage, und `program_id` grenzt sie auf dieses Programm ein.
     *
     * @param list<int> $orderedIds
     */
    private function renumber(Program $program, array $orderedIds): void
    {
        if ($orderedIds === []) {
            return;
        }

        $cases = [];
        foreach ($orderedIds as $index => $id) {
            $cases[] = 'WHEN ' . (int) $id . ' THEN ' . ($index + 1);
        }

        ProgramItem::query()
            ->where('program_id', $program->id)
            ->whereIn('id', $orderedIds)
            ->update(['position' => DB::raw('CASE id ' . implode(' ', $cases) . ' END')]);
    }

    private function text(mixed $value): ?string
    {
        $text = trim(InputValidator::asString($value));

        return $text === '' ? null : mb_substr($text, 0, 255);
    }

    /** Notizen sind TEXT und werden nicht gekürzt. */
    private function longText(mixed $value): ?string
    {
        $text = trim(InputValidator::asString($value));

        return $text === '' ? null : $text;
    }

    private function duration(mixed $value): ?int
    {
        try {
            return DurationFormat::parse(InputValidator::asString($value));
        } catch (InvalidArgumentException $exception) {
            throw new ProgramValidationException($exception->getMessage(), 'duration', 0, $exception);
        }
    }
}
