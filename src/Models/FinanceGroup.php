<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class FinanceGroup extends Model
{
    protected $table = 'finance_groups';

    protected $fillable = [
        'name',
    ];

    /**
     * Der Posten der Förderübersicht, dem die Gruppe zugeordnet ist (leer erlaubt).
     *
     * @return BelongsTo<GrantItem, $this>
     */
    public function grantItem(): BelongsTo
    {
        return $this->belongsTo(GrantItem::class, 'grant_item_id', 'id');
    }

    /**
     * Das Förderprojekt dieser Gruppe, falls sie Projektgruppe ist.
     *
     * @return HasOne<GrantProject, $this>
     */
    public function grantProject(): HasOne
    {
        return $this->hasOne(GrantProject::class, 'finance_group_id', 'id');
    }

    /** @return BelongsToMany<Finance, $this> */
    public function finances(): BelongsToMany
    {
        return $this->belongsToMany(Finance::class, 'finance_group_assignments', 'finance_group_id', 'finance_id');
    }
}
