<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasEntityAttachments;
use App\Util\SponsorshipStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Der Weg mit einem Sponsor zu einem Projekt, von der ersten Anfrage bis zum
 * Abschluss. In der Oberfläche heißt das "Vorgang": "Vereinbarung" klang nach
 * dem unterschriebenen Vertrag, und der ist nur ein Beleg daran.
 */
class Sponsorship extends Model
{
    use HasEntityAttachments;

    /** Der Wert, unter dem Anhänge an dieser Vereinbarung hängen. */
    public const ENTITY_TYPE = 'sponsorship';

    /**
     * Die Werte spiegeln das ENUM der Spalte `sponsorships.status`. Geführt
     * werden sie in `App\Util\SponsorshipStatus` - dort hängen Labels, Farben
     * und die Auswertungsgruppen daran, und die Liste wird von dort genommen
     * statt hier ein zweites Mal aufgeschrieben.
     *
     * Dass sie trotzdem am Modell steht: ModelSchemaConsistencyTest sucht die
     * Liste am Modell der Tabelle. Vorher hielt `SponsorshipStatusFeatureTest`
     * die fünf Werte gegen eine im Test abgeschriebene Aufzählung - gegen das
     * ENUM der Spalte stand nichts.
     *
     * @var list<string>
     */
    public const STATUSES = SponsorshipStatus::ALL;

    protected $table = 'sponsorships';
    public $timestamps = true;

    protected $fillable = [
        'sponsor_id',
        'project_id',
        'package_id',
        'assigned_user_id',
        'created_by_user_id',
        'amount',
        'paid_at',
        'status',
        'start_date',
        'end_date',
        'notes',
        'needs_logo_print',
        'needs_logo_online',
    ];

    protected $casts = [
        'needs_logo_print' => 'boolean',
        'needs_logo_online' => 'boolean',
        'amount'     => 'decimal:2',
        'paid_at'    => 'date',
        'start_date' => 'date',
        'end_date'   => 'date',
    ];

    /** @return BelongsTo<Sponsor, $this> */
    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Sponsor::class, 'sponsor_id');
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /** @return BelongsTo<SponsorPackage, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(SponsorPackage::class, 'package_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id')->select(User::qualifiedListColumns());
    }

    /**
     * Die zugesagten Gegenleistungen, in der ausgehandelten Reihenfolge.
     *
     * @return HasMany<SponsorshipBenefit, $this>
     */
    public function benefits(): HasMany
    {
        return $this->hasMany(SponsorshipBenefit::class, 'sponsorship_id')->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Was der Sponsor liefert, in der ausgehandelten Reihenfolge.
     *
     * @return HasMany<SponsorshipDeliverable, $this>
     */
    public function deliverables(): HasMany
    {
        return $this->hasMany(SponsorshipDeliverable::class, 'sponsorship_id')->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Die Kontakte zu diesem Vorgang, der jüngste zuerst - dieselbe
     * Reihenfolge wie bei `Sponsor::contacts()`, wo auch die Begründung steht.
     * Beide stehen auf derselben Seite untereinander und dürfen nicht
     * unterschiedlich herum sortiert sein.
     *
     * @return HasMany<SponsoringContact, $this>
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(SponsoringContact::class, 'sponsorship_id')
            ->orderBy('contact_date', 'desc')
            ->orderBy('id', 'desc');
    }

    /**
     * Kann sich die eingetragene Person um diesen Vorgang kümmern?
     *
     * Die Einzelfall-Fassung von scopeWithoutCapableAssignee(): dort als
     * Bedingung einer Abfrage, hier an einer geladenen Zeile. Beide fragen
     * dasselbe - eingetragen, aktiv, und mit einem der beiden Sponsoring-Rechte.
     *
     * Die Vorlage braucht sie, weil `assignedUser` null sein kann und Twig den
     * Methodenaufruf darauf mit einem Laufzeitfehler beendet, nicht mit `false`.
     *
     * Die Rollen sollten vorab geladen sein (`assignedUser.roles`), sonst holt
     * Eloquent sie je Zeile nach - siehe User::hasSponsoringAccess().
     */
    public function hasCapableAssignee(): bool
    {
        return $this->assignedUser !== null && $this->assignedUser->hasSponsoringAccess();
    }

    /**
     * Laufende Vorgänge, um die sich niemand kümmern *kann*: keine Person
     * eingetragen, oder die eingetragene ist archiviert oder hält kein
     * Sponsoring-Recht mehr. Sie darf eingetragen bleiben
     * (SponsorshipController::validateAssignedUser()), kümmern kann sie sich
     * trotzdem nicht mehr.
     *
     * Hieß bis hierher withoutActiveAssignee() und maß nur `is_active`. Wer das
     * Recht verliert - Rolle gewechselt, Recht entzogen -, blieb damit
     * eingetragen, und der Vorgang stand nie als Lücke da. Er ließ sich auch
     * nicht mehr zuweisen: assign() verlangt eine echte Lücke, und als solche
     * zählte er nicht. Eine Zeile, die niemand mehr aufräumen konnte. Der neue
     * Name sagt, was gemessen wird - nicht "eingetragen und aktiv", sondern
     * "kann handeln".
     *
     * Ein einzelnes whereDoesntHave() deckt beides ab: Ohne eingetragene Person
     * gibt es keine verbundene Zeile, die Bedingung trifft also auch dann zu.
     * Das `assigned_user_id IS NULL` daneben wäre nur eine zweite Schreibweise
     * desselben Falls. Eine verwaiste Kennung kann es nicht geben, der
     * Fremdschlüssel steht auf ON DELETE SET NULL (Migration 20260314130000).
     *
     * @param Builder<Sponsorship> $query
     * @return Builder<Sponsorship>
     */
    public function scopeWithoutCapableAssignee(Builder $query): Builder
    {
        return $query
            ->whereIn('status', SponsorshipStatus::ONGOING)
            ->whereDoesntHave(
                'assignedUser',
                static fn (Builder $user): Builder => $user->withSponsoringAccess()
            );
    }
}
