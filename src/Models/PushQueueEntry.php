<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Eine Push-Nachricht für ein Gerät (Migration 20261214130100).
 *
 * @property int $id
 * @property int $push_subscription_id
 * @property string $notification_type
 * @property array{title: string, body: ?string, url: string, tag: string} $payload
 * @property string $status
 * @property int $attempts
 * @property int $max_attempts
 */
class PushQueueEntry extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_DEAD = 'dead';

    /** Spiegelt das ENUM der Spalte status (ModelSchemaConsistencyTest). */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_SENDING,
        self::STATUS_SENT,
        self::STATUS_FAILED,
        self::STATUS_DEAD,
    ];

    protected $table = 'push_queue';

    protected $fillable = [
        'push_subscription_id',
        'notification_type',
        'payload',
        'status',
        'attempts',
        'max_attempts',
        'next_attempt_at',
        'last_error',
        'sent_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'next_attempt_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<PushSubscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(PushSubscription::class, 'push_subscription_id');
    }
}
