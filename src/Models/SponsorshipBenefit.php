<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Eine Gegenleistung, die der Verein einem Sponsor in einer Vereinbarung
 * zugesagt hat. Abgehakt ist sie, sobald delivered_at gesetzt ist.
 *
 * @property-read Sponsorship $sponsorship Pflicht: Spalte NOT NULL mit Fremdschlüssel
 */
class SponsorshipBenefit extends Model
{
    protected $table = 'sponsorship_benefits';
    public $timestamps = false;

    protected $fillable = [
        'sponsorship_id',
        'description',
        'sort_order',
        'delivered_at',
        'delivered_by_user_id',
    ];

    protected $casts = [
        'delivered_at' => 'date',
    ];

    /** @return BelongsTo<Sponsorship, $this> */
    public function sponsorship(): BelongsTo
    {
        return $this->belongsTo(Sponsorship::class, 'sponsorship_id');
    }

    /** @return BelongsTo<User, $this> */
    public function deliveredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delivered_by_user_id')->select(User::qualifiedListColumns());
    }
}
