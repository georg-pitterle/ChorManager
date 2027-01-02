<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    /**
     * Der Wert, unter dem Notizen und Anhänge an diesem Projekt hängen.
     *
     * Das Projekt trägt die beiden Beziehungen dazu nicht mehr. Es nutzte
     * `HasEntityAttachments` und `HasEntityComments`, aber beide waren seit der
     * Umstellung auf die gemeinsame Auslieferungsroute von keiner Stelle mehr
     * erreichbar: keine Route lädt zu einem Projekt etwas hoch, keine Vorlage
     * liest `project.attachments` oder `project.comments`, und
     * `AttachmentAccessRegistry::mayAccess()` hat keinen Zweig für `project` -
     * sein `default => false` wies damit jeden Projekt-Anhang für alle ab. Eine
     * Beziehung, die etwas anzeigt, das niemand öffnen kann, ist schlimmer als
     * keine; darüber wacht jetzt AttachmentRelationsHaveAnAccessRuleTest.
     *
     * Die Konstante bleibt trotzdem stehen, und mit ihr der Eintrag in
     * `App\Util\EntityType::map()`: Zeilen mit `entity_type = 'project'` aus
     * der Zeit davor liegen weiter in `attachments` und `comments`, und nur über
     * die Map löst `Attachment::entity()` sie noch auf. Wer Notizen oder Anhänge
     * am Projekt wieder einführt, nimmt die Traits dazu und hinterlegt im selben
     * Zug die Regel in der Registry.
     */
    public const ENTITY_TYPE = 'project';

    protected $table = 'projects';
    public $timestamps = false; // Add created_at/updated_at to schema if true

    protected $fillable = [
        'name',
        'description',
        'start_date',
        'end_date',
        'logo_deadline_print',
        'logo_deadline_online',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'logo_deadline_print' => 'date',
        'logo_deadline_online' => 'date',
    ];

    /**
     * Gemeinsame Reihenfolge aller Projektlisten: das zuletzt gestartete Projekt
     * oben, damit das laufende dort steht, wo gesucht wird. Projekte ohne
     * Startdatum landen von selbst am Ende - NULL ist der kleinste Wert und bei
     * absteigender Sortierung damit der letzte. Der Name entscheidet bei gleichem
     * Datum, sonst wechselte die Reihenfolge zwischen zwei Aufrufen.
     *
     * Die Kennung bricht den letzten Gleichstand. `projects.name` ist nicht
     * eindeutig, und zwei Projekte mit demselben Namen und demselben Startdatum
     * sind keine Ausnahme: Ein Chor legt "Adventkonzert" jedes Jahr neu an, und
     * solange der Termin noch nicht steht, tragen zwei davon gar kein Startdatum.
     * Ohne den dritten Schlüssel entscheidet dort die Datenbank, und dieselbe
     * Liste steht zwischen zwei Aufrufen verschieden herum.
     *
     * Bis Review-Lauf 123 stand die Kennung nur an einer der fünfzehn
     * Aufrufstellen (ProjectQuery::findCurrentProjectId(), wo die Vorauswahl daran
     * hängt) - also die Regel am Aufrufer statt an der einen Stelle, auf die
     * dieser Scope gerade hinauswill. Dieselbe Entscheidung wie bei
     * NameFormatterService::orderColumns(), Comment::newestFirst() und
     * Project::assignedSongs().
     *
     * Die Spalten sind qualifiziert, weil Aufrufer über project_users joinen.
     *
     * Liegt am Model und nicht nur in ProjectQuery, damit auch Abfragen mit
     * eigenen Bedingungen dieselbe Reihenfolge bekommen, ohne sie abzuschreiben.
     *
     * @param \Illuminate\Database\Eloquent\Builder<Project> $query
     * @return \Illuminate\Database\Eloquent\Builder<Project>
     */
    public function scopeChronological($query)
    {
        return $query
            ->orderBy('projects.start_date', 'desc')
            ->orderBy('projects.name')
            ->orderBy('projects.id');
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'project_users', 'project_id', 'user_id')
            ->select(User::qualifiedListColumns());
    }

    /**
     * Termine, deren Zielgruppe dieses Projekt in mindestens einer Zeile nennt.
     * Liefert einen Query Builder - ein Termin hängt nicht per Fremdschlüssel an
     * einem Projekt, die Verbindung läuft über die Zielgruppen-Filter.
     *
     * Heißt bewusst `eventsQuery()` und nicht `events()`: Eine parameterlose
     * `events()` hält Eloquent beim Property-Zugriff für eine Relation und
     * wirft "must return a relationship instance", sobald jemand `project.events`
     * schreibt - und genau das schreibt ein Template, ohne zu ahnen, dass hier
     * keine Relation steht. Gleiche Begründung wie bei
     * Finance::getIsReversalAttribute().
     *
     * @return Builder<Event>
     */
    public function eventsQuery(): Builder
    {
        return Event::query()->forProject((int) $this->id);
    }

    /**
     * Lieder des Projekts, nach Titel; die Kennung bricht den Gleichstand. Die
     * Zuordnung läuft ausschließlich über project_song_assignments;
     * `songs.project_id` gibt es seit 20260421120000_drop_songs_project_id nicht
     * mehr.
     *
     * Die Sortierung steht hier und nicht an der Aufrufstelle - gleiche Begründung
     * wie bei `Song::categories()`: Vorher stand sie zweimal da und schon in zwei
     * Fassungen. `RehearsalMaterialQuery::projectsForUser()` ordnete nur nach
     * `title`, `WebdavTreeService::loadProjects()` nach `title` und `id`. Zwei
     * Arrangements desselben Stücks standen damit auf der Seite "Probenmaterial"
     * anders herum als im eingehängten Ordner, und auf der Seite wechselten sie
     * zwischen zwei Aufrufen.
     *
     * Die Spalten sind qualifiziert, weil die Beziehung über
     * `project_song_assignments` joint.
     *
     * @return BelongsToMany<Song, $this>
     */
    public function assignedSongs(): BelongsToMany
    {
        return $this->belongsToMany(
            Song::class,
            'project_song_assignments',
            'project_id',
            'song_id'
        )->withPivot('note', 'created_at')
            ->orderBy('songs.title')
            ->orderBy('songs.id');
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'project_id', 'id');
    }
}
