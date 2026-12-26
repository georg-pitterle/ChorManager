<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ein Punkt im Konzertprogramm.
 *
 * Ein Liedpunkt (`song`) zeigt Titel, Komponist, Arrangeur und Dauer des Lieds
 * aus der Bibliothek; `title` hält nur den Titel vom Einplanen fest, für den
 * Fall, dass das Lied gelöscht wird. Ein externes Lied und alle übrigen Punkte
 * tragen ihre Angaben selbst.
 *
 * @property int $id
 * @property int $program_id
 * @property int $position
 * @property string $type
 * @property int|null $song_id
 * @property string|null $title
 * @property string|null $composer
 * @property string|null $arranger
 * @property string|null $performers
 * @property int|null $duration_seconds
 * @property string|null $notes
 * @property bool $show_in_booklet
 */
class ProgramItem extends Model
{
    public const TYPE_SONG = 'song';
    public const TYPE_EXTERNAL_SONG = 'external_song';
    public const TYPE_SPEECH = 'speech';
    public const TYPE_BREAK = 'break';
    public const TYPE_CHANGEOVER = 'changeover';
    public const TYPE_OTHER = 'other';

    /** Gleiche Werte und Reihenfolge wie das ENUM in 20261216102000_create_programs_tables. */
    public const TYPES = [
        self::TYPE_SONG,
        self::TYPE_EXTERNAL_SONG,
        self::TYPE_SPEECH,
        self::TYPE_BREAK,
        self::TYPE_CHANGEOVER,
        self::TYPE_OTHER,
    ];

    public const TYPE_LABELS = [
        self::TYPE_SONG => 'Lied',
        self::TYPE_EXTERNAL_SONG => 'Lied (extern)',
        self::TYPE_SPEECH => 'Rede/Moderation',
        self::TYPE_BREAK => 'Pause',
        self::TYPE_CHANGEOVER => 'Umbau',
        self::TYPE_OTHER => 'Sonstiges',
    ];

    /**
     * Arten, die ohne Titel auskommen: Der Planer speichert sie beim Einfügen sofort,
     * und angezeigt wird dann die Art (displayTitle()).
     */
    public const TITLE_OPTIONAL = [self::TYPE_BREAK, self::TYPE_CHANGEOVER, self::TYPE_SPEECH];

    /** Typen, die nicht ins Programmheft gehören, solange niemand das Häkchen setzt. */
    private const HIDDEN_FROM_BOOKLET_BY_DEFAULT = [self::TYPE_CHANGEOVER, self::TYPE_OTHER];

    protected $table = 'program_items';
    public $timestamps = false;

    protected $fillable = [
        'program_id',
        'position',
        'type',
        'song_id',
        'title',
        'composer',
        'arranger',
        'performers',
        'duration_seconds',
        'notes',
        'show_in_booklet',
    ];

    protected $casts = [
        'program_id' => 'integer',
        'position' => 'integer',
        'song_id' => 'integer',
        'duration_seconds' => 'integer',
        'show_in_booklet' => 'boolean',
    ];

    public static function defaultShowInBooklet(string $type): bool
    {
        return !in_array($type, self::HIDDEN_FROM_BOOKLET_BY_DEFAULT, true);
    }

    /** @return BelongsTo<Program, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    /** @return BelongsTo<Song, $this> */
    public function song(): BelongsTo
    {
        return $this->belongsTo(Song::class, 'song_id');
    }

    public function isLibrarySong(): bool
    {
        return $this->type === self::TYPE_SONG;
    }

    public function isSong(): bool
    {
        return $this->type === self::TYPE_SONG || $this->type === self::TYPE_EXTERNAL_SONG;
    }

    public function typeLabel(): string
    {
        $type = (string) $this->type;

        return self::TYPE_LABELS[$type] ?? $type;
    }

    public function displayTitle(): string
    {
        if ($this->isLibrarySong() && $this->song !== null) {
            return (string) $this->song->title;
        }

        $title = trim((string) $this->title);

        return $title === '' ? $this->typeLabel() : $title;
    }

    public function displayComposer(): ?string
    {
        if ($this->isLibrarySong()) {
            return $this->song?->composer;
        }

        return $this->type === self::TYPE_EXTERNAL_SONG ? $this->composer : null;
    }

    public function displayArranger(): ?string
    {
        if ($this->isLibrarySong()) {
            return $this->song?->arranger;
        }

        return $this->type === self::TYPE_EXTERNAL_SONG ? $this->arranger : null;
    }

    public function effectiveDurationSeconds(): ?int
    {
        if ($this->isLibrarySong()) {
            $duration = $this->song?->duration_seconds;

            return $duration === null ? null : (int) $duration;
        }

        return $this->duration_seconds;
    }
}
