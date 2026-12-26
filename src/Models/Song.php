<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasEntityAttachments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Song extends Model
{
    use HasEntityAttachments;

    /** Der Wert, unter dem Anhänge an diesem Lied hängen. */
    public const ENTITY_TYPE = 'song';

    protected $table = 'songs';
    public $timestamps = false;

    protected $fillable = [
        'title',
        'composer',
        'arranger',
        'publisher',
        'duration_seconds',
        'created_by_user_id',
    ];

    /**
     * `$timestamps` steht auf false, deshalb kümmert sich Eloquent nicht von
     * selbst um `created_at` - ohne Cast käme die Spalte als Zeichenkette.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'created_at' => 'datetime',
        'duration_seconds' => 'integer',
    ];

    /**
     * Die Repertoire-Kategorien in der eingestellten Reihenfolge, der Name
     * bricht den Gleichstand.
     *
     * Die Sortierung steht hier und nicht im Eager-Load eines Aufrufers:
     * `repertoire_categories.sort_order` gibt es nur, damit die Kategorien in
     * der eingestellten Ordnung stehen. Vorher sortierte allein
     * `SongLibraryController::show()`, während die Übersicht sie ohne
     * `ORDER BY` lud - dieselben Abzeichen standen damit auf der Einzelansicht
     * und in `songs/manage.twig` unterschiedlich herum. Gleiche Begründung wie
     * bei `Event::audienceFilters()`.
     *
     * @return BelongsToMany<Category, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            Category::class,
            'song_category_assignments',
            'song_id',
            'repertoire_category_id'
        )->orderBy('repertoire_categories.sort_order')->orderBy('repertoire_categories.name');
    }

    /**
     * Einziger Weg vom Lied zum Projekt. Eine direkte belongsTo-Relation gibt es
     * nicht mehr: `songs.project_id` ist mit
     * 20260421120000_drop_songs_project_id entfallen.
     *
     * In der Reihenfolge, in der die Zuordnungen angelegt wurden. Die
     * Sortierung steht hier und nicht an der Aufrufstelle - gleiche Begründung
     * wie bei `categories()`: Vorher kam die Beziehung ohne `ORDER BY` zurück,
     * und `songs/detail.twig` stellte die Zeilen der Tabelle
     * "Projektzuordnungen" in der Reihenfolge der Datenbank dar.
     *
     * Bewusst die Eingabereihenfolge und nicht der Projektname: Der steht in
     * `projects`, eine Sortierung danach bräuchte an der Beziehung einen Join.
     * Die Tabelle lässt sich in der Oberfläche ohnehin umsortieren; zugesichert
     * sein muss nur, womit sie anfängt.
     *
     * @return HasMany<ProjectSongAssignment, $this>
     */
    public function projectAssignments(): HasMany
    {
        return $this->hasMany(ProjectSongAssignment::class, 'song_id', 'id')
            ->orderBy('id');
    }

    /**
     * Die Lieder, die einem Projekt zugeordnet sind.
     *
     * Dieselbe Unterabfrage auf `project_song_assignments` stand an drei
     * Stellen wortgleich daneben: im Angebot des Programmformulars
     * (ProgramQuery::projectSongsForSelect()), im Abgleich "dem Projekt
     * zugeordnet, aber noch nicht eingeplant" (ProgramService::projectSongs())
     * und im Seed. Angebot und Gegenprobe derselben Frage dürfen nicht
     * auseinanderlaufen - eine Bedingung mehr an einer der drei Stellen hätte
     * ein Formular ergeben, das ein Lied anbietet, das der Abgleich daneben
     * nicht kennt. Dieselbe Richtung wie bei `User::scopeWithSponsoringAccess()`.
     *
     * Ohne Reihenfolge: Die hängt am Aufrufer - die Auswahl im Formular ordnet
     * nach Titel, der Seed nach seinem eigenen Zweck.
     *
     * @param \Illuminate\Database\Eloquent\Builder<Song> $query
     * @return \Illuminate\Database\Eloquent\Builder<Song>
     */
    public function scopeAssignedToProject($query, int $projectId)
    {
        return $query->whereIn(
            'songs.id',
            ProjectSongAssignment::query()->select('song_id')->where('project_id', $projectId)
        );
    }

    /**
     * Die Quellen eines Liedes. Es gibt nur eine Art davon
     * (`SongResource::RESOURCE_TYPES`), deshalb steht hier der Filter darauf und
     * nicht daneben noch eine ungefilterte Beziehung.
     *
     * Die gab es bis hierher als `resources()`: dieselbe Beziehung ohne Filter
     * und ohne Sortierung, von keiner Stelle aufgerufen - Controller, Vorlagen
     * und Seed nehmen durchweg diese hier. Zwei Beziehungen auf dieselbe
     * Tabelle, von denen eine nie gelesen wird, laden nur zum Griff nach der
     * falschen ein; kommt eine zweite Quellenart dazu, ist die ungefilterte
     * Beziehung in einem Zug wieder angelegt.
     *
     * @return HasMany<SongResource, $this>
     */
    public function linkResources(): HasMany
    {
        return $this->hasMany(SongResource::class, 'song_id', 'id')
            ->where('resource_type', SongResource::TYPE_LINK)
            ->orderBy('title', 'asc');
    }

    /** @return HasOne<SheetArchive, $this> */
    public function sheetArchive(): HasOne
    {
        return $this->hasOne(SheetArchive::class, 'song_id', 'id');
    }
}
