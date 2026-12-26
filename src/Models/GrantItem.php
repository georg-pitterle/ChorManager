<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Ein Posten der Förderübersicht (z. B. „Notenkauf“), dem Buchungen und
 * Kassabuch-Gruppen zugeordnet werden.
 */
class GrantItem extends Model
{
    protected $table = 'grant_items';
    public $timestamps = false;

    protected $fillable = [
        'name',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * Eingestellte Reihenfolge, bei Gleichstand nach Name.
     *
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }
}
