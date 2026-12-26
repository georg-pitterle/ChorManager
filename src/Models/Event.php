<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasAudienceConditionSets;
use App\Models\Concerns\HasEntityComments;
use App\Util\EventTimeLabel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    use HasAudienceConditionSets;
    use HasEntityComments;

    /** Der Wert, unter dem Notizen und Anhänge an diesem Termin hängen. */
    public const ENTITY_TYPE = 'event';

    protected $table = 'events';
    public $timestamps = false;

    protected $fillable = [
        'title',
        'starts_at',
        'ends_at',
        'is_all_day',
        'event_type_id',
        'series_id',
        'location',
        'registration_enabled',
        'registration_deadline',
        'registration_reminder_sent_at',
        'attendance_required'
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'is_all_day' => 'boolean',
        'event_type_id' => 'integer',
        'series_id' => 'integer',
        'registration_enabled' => 'boolean',
        'registration_deadline' => 'datetime',
        'registration_reminder_sent_at' => 'datetime',
        'attendance_required' => 'boolean',
    ];

    /** @return BelongsTo<EventType, $this> */
    public function eventType(): BelongsTo
    {
        return $this->belongsTo(EventType::class, 'event_type_id', 'id');
    }

    /** @return BelongsTo<EventSeries, $this> */
    public function series(): BelongsTo
    {
        return $this->belongsTo(EventSeries::class, 'series_id', 'id');
    }

    /** @return HasMany<Attendance, $this> */
    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class, 'event_id', 'id');
    }

    /**
     * Zielgruppen-Zeilen, aufsteigend nach `id` - die Reihenfolge, in der sie
     * angelegt wurden. Die Sortierung steht hier und nicht erst beim Nachladen
     * in HasAudienceConditionSets: Sonst kommt die vorab geladene Zielgruppe in
     * der Reihenfolge der Datenbank und die nachgeladene nach `id`, und
     * derselbe Termin bekommt je nach Aufrufer zwei verschiedene
     * Zielgruppen-Beschreibungen.
     *
     * @return HasMany<AudienceFilter, $this>
     */
    public function audienceFilters(): HasMany
    {
        return $this->hasMany(AudienceFilter::class, 'event_id', 'id')
            ->orderBy('audience_filters.id');
    }

    /**
     * Termine, deren Zielgruppe in mindestens einer Zeile das Projekt nennt.
     *
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeForProject(Builder $query, int $projectId): Builder
    {
        return $query->whereHas('audienceFilters.conditions', static function ($condition) use ($projectId): void {
            $condition->where('category', AudienceFilterCondition::CATEGORY_PROJECT)->where('reference_id', $projectId);
        });
    }

    /**
     * Zeitangabe nach dem Datum ("18:00–21:00 Uhr", "ganztägig", ...) für
     * Templates als `event.time_label`. Eine eigene Uhrzeitausgabe im Template
     * zeigte bei ganztägigen Terminen 00:00–23:59.
     */
    public function getTimeLabelAttribute(): ?string
    {
        if ($this->starts_at === null || $this->ends_at === null) {
            return null;
        }

        return EventTimeLabel::time($this->starts_at, $this->ends_at, (bool) $this->is_all_day);
    }

    /**
     * Wochentag, Datum und Zeitangabe ("Sa 13.03.2027, 18:00–21:00 Uhr") als
     * `event.when_label`.
     */
    public function getWhenLabelAttribute(): ?string
    {
        if ($this->starts_at === null || $this->ends_at === null) {
            return null;
        }

        return EventTimeLabel::when($this->starts_at, $this->ends_at, (bool) $this->is_all_day);
    }

    /**
     * Der Name der Terminart - oder eine leere Zeichenkette, wenn keine
     * eingetragen ist.
     *
     * Der Name stand bis Lauf 72 zweimal: in `event_types.name` und
     * zusätzlich als Zeichenkette in `events.type`. Die Spalte wurde beim
     * Anlegen und Bearbeiten eines Termins mitgeschrieben, beim Umbenennen der
     * Terminart dagegen nicht - die Anwesenheitsseite las sie und zeigte
     * deshalb den alten Namen weiter an, während Terminliste und Kalender
     * schon die Beziehung nahmen. Migration 20261112120000 hat die Spalte
     * entfernt.
     *
     * Die Regel steht hier und nicht in jeder Ansicht: Sie stand bis dahin nur
     * im EventController, und die zweite Stelle, die denselben Namen brauchte,
     * griff zur Spalte - genau der Weg, auf dem die beiden Ansichten
     * auseinanderliefen.
     *
     * Leer statt eines Vorgabenamens: `events.event_type_id` darf leer sein,
     * und die Spalte log in diesem Fall - sie trug das hartverdrahtete "Probe"
     * aus `EventController::store()`, obwohl niemand eine Terminart gewählt
     * hatte. Was dasteht, wenn nichts eingetragen ist, entscheidet jetzt die
     * Ansicht; beide zeigen einen Gedankenstrich.
     *
     * Die Beziehung sollte vorab geladen sein (`with('eventType')` oder
     * `setRelation()`), sonst holt Eloquent sie je Termin nach. Falsch wird die
     * Antwort dadurch nicht, nur teuer.
     */
    public function typeName(): string
    {
        return (string) ($this->eventType->name ?? '');
    }

    /** @return HasMany<EventRegistration, $this> */
    public function registrations(): HasMany
    {
        return $this->hasMany(EventRegistration::class, 'event_id', 'id');
    }

    public function registrationDeadlineAt(): Carbon
    {
        return $this->registration_deadline ?? $this->starts_at;
    }

    /**
     * Der Terminbeginn beendet die Anmeldung in jedem Fall, auch wenn eine
     * spätere Frist eingetragen wäre - dieselbe Regel, gegen die das Formular
     * seit Lauf 86 prüft.
     *
     * Bei einem ganztägigen Termin ist dieser Beginn 00:00:00 des ersten Tages.
     * Die Anmeldung schließt damit, sobald der Termintag anbricht: Zu einem
     * Probenwochenende sagt man am Vortag zu, nicht am Samstagmorgen. Aus
     * demselben Grund weist das Formular einen Anmeldeschluss am Termintag ab -
     * auch 10:00 Uhr liegt nach 00:00 Uhr.
     *
     * Beide Zeitpunkte kommen über `$casts` schon als Carbon aus dem Modell.
     * Bis Lauf 107 lief jeder von ihnen zusätzlich durch `Carbon::parse()` -
     * keine Umwandlung mehr, sondern allein die Absicherung gegen einen leeren
     * Beginn, die aus `null` stillschweigend "jetzt" machte und damit jede
     * Anmeldung schloss. `events.starts_at` und `events.ends_at` sind `NOT NULL`,
     * und seit Lauf 107 hält RequiredColumnsAreNotNullableFeatureTest das fest -
     * dieselbe Zusicherung, auf die sich `Poll::isClosed()` stützt.
     *
     * Das ist die Entscheidung aus Review-Lauf 105 (Antwort 1C) und kein
     * Nebenergebnis der ganztägigen Termine: Der naheliegende Weg, dafür das
     * Ende des ersten Tages zu nehmen, wurde abgelehnt. Er machte aus "bis zum
     * Beginn" zwei Regeln - eine für Termine mit Uhrzeit, eine für ganztägige -,
     * und die Zusage am Morgen des Termins kommt für die Planung ohnehin zu
     * spät. EventAllDayRegistrationWindowFeatureTest hält es fest.
     */
    public function isRegistrationOpen(): bool
    {
        if (!(bool) $this->registration_enabled) {
            return false;
        }

        return $this->registrationDeadlineAt()->isFuture()
            && $this->starts_at->isFuture();
    }
}
