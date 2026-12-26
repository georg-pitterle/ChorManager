<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Comment extends Model
{
    protected $table = 'comments';
    public $timestamps = false; // We define created_at and updated_at explicitly or manage them

    protected $fillable = [
        'entity_type',
        'entity_id',
        'user_id',
        'comment',
        'is_private',
        'created_at',
        'updated_at'
    ];

    protected $casts = [
        'is_private' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Sichtbare Notizen: alle öffentlichen und die eigenen privaten. Eine
     * private Notiz gehört nur der Person, die sie geschrieben hat - ohne
     * angemeldete Person ist deshalb nur der öffentliche Teil sichtbar.
     *
     * @param Builder<Comment> $query
     * @return Builder<Comment>
     */
    public function scopeVisibleTo(Builder $query, ?int $userId): Builder
    {
        return $query->where(function (Builder $grouped) use ($userId): void {
            $grouped->where('is_private', false);

            if ($userId !== null && $userId > 0) {
                $grouped->orWhere(function (Builder $own) use ($userId): void {
                    $own->where('is_private', true)->where('user_id', $userId);
                });
            }
        });
    }
}
