<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Eine Zeile im Kostenplan eines Förderprojekts: Posten und geschätzter Betrag. */
/**
 * @property-read GrantItem $grantItem Pflicht: Spalte NOT NULL mit Fremdschlüssel
 */
class GrantProjectPlanItem extends Model
{
    protected $table = 'grant_project_plan_items';
    public $timestamps = false;

    protected $fillable = [
        'grant_project_id',
        'grant_item_id',
        'planned_amount',
        'note',
        'sort_order',
    ];

    protected $casts = [
        'planned_amount' => 'decimal:2',
        'sort_order' => 'integer',
    ];

    /** @return BelongsTo<GrantProject, $this> */
    public function grantProject(): BelongsTo
    {
        return $this->belongsTo(GrantProject::class, 'grant_project_id', 'id');
    }

    /** @return BelongsTo<GrantItem, $this> */
    public function grantItem(): BelongsTo
    {
        return $this->belongsTo(GrantItem::class, 'grant_item_id', 'id');
    }
}
