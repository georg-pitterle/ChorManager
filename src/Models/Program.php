<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Konzertprogramm: der geplante Ablauf eines Termins.
 *
 * Das Projekt ist fest gewählt und bestimmt, welche Lieder eingeplant werden
 * dürfen. Ist es leer, wurde das Projekt gelöscht und muss neu gewählt werden.
 *
 * @property int $id
 * @property int $event_id
 * @property int|null $project_id
 * @property int|null $created_by_user_id
 */
class Program extends Model
{
    protected $table = 'programs';

    protected $fillable = [
        'event_id',
        'project_id',
        'created_by_user_id',
    ];

    protected $casts = [
        'event_id' => 'integer',
        'project_id' => 'integer',
        'created_by_user_id' => 'integer',
    ];

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /** @return HasMany<ProgramItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ProgramItem::class, 'program_id')->orderBy('position')->orderBy('id');
    }
}
