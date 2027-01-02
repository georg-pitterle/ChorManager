<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Attendance extends Model
{
    public const STATUS_PRESENT = 'present';
    public const STATUS_EXCUSED = 'excused';
    public const STATUS_UNEXCUSED = 'unexcused';

    /**
     * Offen: das Mitglied ist noch nicht bewertet. Normalerweise existiert dann
     * gar kein Datensatz; er bleibt nur bestehen, wenn eine Notiz erfasst wurde,
     * die sonst verloren ginge.
     */
    public const STATUS_UNKNOWN = 'unknown';

    /** Status, die als tatsächliche Erfassung zählen. */
    public const RECORDED_STATUSES = [
        self::STATUS_PRESENT,
        self::STATUS_EXCUSED,
        self::STATUS_UNEXCUSED,
    ];

    /**
     * Alle zulässigen Werte - anders als RECORDED_STATUSES einschließlich
     * `unknown`. Die Werte spiegeln das ENUM aus Migration 20261022120000.
     *
     * Die Liste stand vorher nirgends, weil die Spalte ein `varchar(50)` war:
     * Es gab keine Grenze, gegen die sie hätte stehen können, und ein Tippfehler
     * an einer Schreibstelle landete als eigener Status in der Tabelle, ohne
     * dass etwas aufgefallen wäre. Seit die Spalte ein ENUM ist, hält
     * ModelSchemaConsistencyTest diese Liste damit zusammen.
     *
     * @var list<string>
     */
    public const SUPPORTED_STATUSES = [
        self::STATUS_PRESENT,
        self::STATUS_EXCUSED,
        self::STATUS_UNEXCUSED,
        self::STATUS_UNKNOWN,
    ];

    protected $table = 'attendance';
    public $timestamps = false;

    protected $fillable = [
        'event_id',
        'user_id',
        'status',
        'note'
    ];

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id')->select(User::qualifiedListColumns());
    }
}
