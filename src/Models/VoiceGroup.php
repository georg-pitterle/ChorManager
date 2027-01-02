<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VoiceGroup extends Model
{
    protected $table = 'voice_groups';
    public $timestamps = false;

    protected $fillable = [
        'name'
    ];

    /** @return HasMany<SubVoice, $this> */
    public function subVoices(): HasMany
    {
        return $this->hasMany(SubVoice::class, 'voice_group_id', 'id')
            ->orderBy('name');
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_voice_groups', 'voice_group_id', 'user_id')
            ->withPivot('sub_voice_id')
            ->select(User::qualifiedListColumns());
    }
}
