<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SubVoice extends Model
{
    protected $table = 'sub_voices';
    public $timestamps = false;

    protected $fillable = [
        'name',
        'voice_group_id'
    ];

    /** @return BelongsTo<VoiceGroup, $this> */
    public function voiceGroup(): BelongsTo
    {
        return $this->belongsTo(VoiceGroup::class, 'voice_group_id', 'id');
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_voice_groups', 'sub_voice_id', 'user_id')
            ->withPivot('voice_group_id')
            ->select(User::qualifiedListColumns());
    }
}
