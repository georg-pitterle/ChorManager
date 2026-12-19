<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasEntityAttachments;
use Illuminate\Database\Eloquent\Model;

/**
 * Ein Förderprojekt: eine Kassabuch-Gruppe mit Kostenplan und Kostenvoranschlägen.
 */
class GrantProject extends Model
{
    use HasEntityAttachments;

    /** Der Wert, unter dem Anhänge an diesem Förderprojekt hängen. */
    public const ENTITY_TYPE = 'grant_project';

    protected $table = 'grant_projects';
    public $timestamps = false;

    protected $fillable = [
        'name',
        'finance_group_id',
        'start_date',
        'end_date',
        'notes',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo */
    public function financeGroup()
    {
        return $this->belongsTo(FinanceGroup::class, 'finance_group_id', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany */
    public function planItems()
    {
        return $this->hasMany(GrantProjectPlanItem::class, 'grant_project_id', 'id')->orderBy('sort_order');
    }
}
