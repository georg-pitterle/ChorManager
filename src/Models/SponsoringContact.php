<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SponsoringContact extends Model
{
    /**
     * Auf welchem Weg der Kontakt zustande kam. Die Werte spiegeln das ENUM der
     * Spalte `sponsoring_contacts.type`.
     *
     * Vorher standen sie als `SponsoringContactController::ALLOWED_CONTACT_TYPES`
     * in der HTTP-Schicht, also als Aufzählung neben dem ENUM statt als dessen
     * Spiegel. Der Controller verweist jetzt hierauf.
     */
    public const TYPE_CALL = 'call';
    public const TYPE_EMAIL = 'email';
    public const TYPE_MEETING = 'meeting';
    public const TYPE_LETTER = 'letter';
    public const TYPE_OTHER = 'other';

    /** @var list<string> */
    public const TYPES = [
        self::TYPE_CALL,
        self::TYPE_EMAIL,
        self::TYPE_MEETING,
        self::TYPE_LETTER,
        self::TYPE_OTHER,
    ];

    /**
     * Beschriftung je Kontaktart.
     *
     * Stand zweimal da: als Twig-Zuordnung in `sponsoring/sponsors/detail.twig`
     * und als lokales Array in
     * `SponsoringDashboardController::mapRecentContact()`, dort bei jedem
     * Aufruf neu gebaut. Gleiche Begründung wie bei
     * `MailQueue::MAIL_TYPE_LABELS`.
     *
     * @var array<string, string>
     */
    public const TYPE_LABELS = [
        self::TYPE_CALL => 'Anruf',
        self::TYPE_EMAIL => 'E-Mail',
        self::TYPE_MEETING => 'Treffen',
        self::TYPE_LETTER => 'Brief',
        self::TYPE_OTHER => 'Sonstiges',
    ];

    protected $table = 'sponsoring_contacts';
    public $timestamps = false;

    protected $fillable = [
        'sponsor_id',
        'sponsorship_id',
        'user_id',
        'contact_date',
        'type',
        'summary',
        'follow_up_date',
        'follow_up_done',
    ];

    /**
     * `$timestamps` steht auf false, deshalb kümmert sich Eloquent nicht von
     * selbst um `created_at` - ohne Cast käme die Spalte als Zeichenkette.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'contact_date'   => 'date',
        'follow_up_date' => 'date',
        'follow_up_done' => 'boolean',
        'created_at'     => 'datetime',
    ];

    /** @return BelongsTo<Sponsor, $this> */
    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Sponsor::class, 'sponsor_id');
    }

    /** @return BelongsTo<Sponsorship, $this> */
    public function sponsorship(): BelongsTo
    {
        return $this->belongsTo(Sponsorship::class, 'sponsorship_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->select(User::qualifiedListColumns());
    }
}
