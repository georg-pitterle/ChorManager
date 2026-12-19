<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FinanceGroup extends Model
{
    protected $table = 'finance_groups';

    protected $fillable = [
        'name',
    ];

    /** Der Posten der Förderübersicht, dem die Gruppe zugeordnet ist (leer erlaubt). */
    public function grantItem()
    {
        return $this->belongsTo(GrantItem::class, 'grant_item_id', 'id');
    }

    /** Das Förderprojekt dieser Gruppe, falls sie Projektgruppe ist. */
    public function grantProject()
    {
        return $this->hasOne(GrantProject::class, 'finance_group_id', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsToMany */
    public function finances()
    {
        return $this->belongsToMany(Finance::class, 'finance_group_assignments', 'finance_group_id', 'finance_id');
    }
}
