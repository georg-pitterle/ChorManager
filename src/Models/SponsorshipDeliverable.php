<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Eine Leistung, die der Sponsor in einer Vereinbarung zugesagt hat - Banner,
 * Vertrag, Sachleistung. Abgehakt ist sie, sobald received_at gesetzt ist.
 *
 * @property-read Sponsorship $sponsorship Pflicht: Spalte NOT NULL mit Fremdschlüssel
 */
class SponsorshipDeliverable extends Model
{
    protected $table = 'sponsorship_deliverables';
    public $timestamps = false;

    protected $fillable = [
        'sponsorship_id',
        'description',
        'sort_order',
        'received_at',
        'received_by_user_id',
    ];

    protected $casts = [
        'received_at' => 'date',
    ];

    /** @return BelongsTo<Sponsorship, $this> */
    public function sponsorship(): BelongsTo
    {
        return $this->belongsTo(Sponsorship::class, 'sponsorship_id');
    }

    /** @return BelongsTo<User, $this> */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_user_id')->select(User::qualifiedListColumns());
    }
}
