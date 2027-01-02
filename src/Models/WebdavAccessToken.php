<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebdavAccessToken extends Model
{
    protected $table = 'webdav_access_tokens';
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'token_hash',
        'created_at',
        'last_used_at',
    ];

    /**
     * Der Hash taugt zum Abgleich gegen einen geratenen Token und hat deshalb in
     * Logs, Fehlerausgaben und JSON-Antworten nichts verloren - gleiche Grenze
     * wie bei CalendarSubscriptionToken.
     *
     * @var list<string>
     */
    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id')->select(User::qualifiedListColumns());
    }
}
