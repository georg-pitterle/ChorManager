<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read BudgetCategory $category Pflicht: Spalte NOT NULL mit Fremdschlüssel
 */
class BudgetItem extends Model
{
    protected $table = 'budget_items';

    protected $fillable = [
        'budget_category_id',
        'description',
        'planned_amount',
    ];

    protected $casts = [
        'planned_amount' => 'decimal:2',
    ];

    /** @return BelongsTo<BudgetCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(BudgetCategory::class, 'budget_category_id', 'id');
    }
}
