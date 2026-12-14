<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ein Browser, der Push-Nachrichten empfängt (Migration 20261214130000).
 *
 * @property int $id
 * @property int $user_id
 * @property string $endpoint
 * @property string $endpoint_hash
 * @property string $public_key
 * @property string $auth_token
 * @property string|null $user_agent
 */
class PushSubscription extends Model
{
    protected $table = 'push_subscriptions';

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'endpoint',
        'endpoint_hash',
        'public_key',
        'auth_token',
        'user_agent',
        'created_at',
        'last_success_at',
    ];

    /**
     * Endpoint und Schlüssel erlauben, diesem Gerät Nachrichten zu schicken -
     * sie gehören in keine Ausgabe (toArray/JSON).
     *
     * @var list<string>
     */
    protected $hidden = [
        'endpoint',
        'endpoint_hash',
        'public_key',
        'auth_token',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'created_at' => 'datetime',
        'last_success_at' => 'datetime',
    ];

    public static function hashEndpoint(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }
}
