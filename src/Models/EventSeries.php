<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventSeries extends Model
{
    /**
     * Der Takt einer Serie. Die Werte spiegeln das ENUM der Spalte
     * `event_series.frequency` (Migration 20261210030000).
     *
     * Bis dahin war die Spalte ein `varchar(20)`, und das Vokabular stand an
     * vier Stellen, aber an keiner, die die Spalte bewacht:
     * `EventSeriesInput::FREQUENCIES` als Aufzählung,
     * `EventRecurrenceService::FREQUENCY_*` als eigene Konstanten, vier
     * `<option>`-Werte in `events/index.twig` und ein Vergleich auf `weekly`
     * in `public/js/events.js`. Am Modell der Tabelle stand nichts, deshalb
     * ging `ModelSchemaConsistencyTest` über diese Spalte hinweg - dieselbe
     * Lage, die `attendance.status` und `song_resources.resource_type` vor
     * ihrer ENUM-Migration hatten.
     *
     * Ein Vertipper in einer Schreibstelle wäre still geblieben und hätte
     * trotzdem gewirkt: `EventRecurrenceService::occurrences()` legt über
     * seinen `default`-Zweig jeden unbekannten Takt als Wochentakt aus. Aus
     * "monthy" wäre also keine Fehlermeldung geworden, sondern eine Serie mit
     * wöchentlichen Terminen.
     *
     * Aufgefallen im rotierenden Review-Lauf 100, entschieden in der
     * Nacharbeit dazu.
     */
    public const FREQUENCY_DAILY = 'daily';
    public const FREQUENCY_WEEKLY = 'weekly';
    public const FREQUENCY_MONTHLY = 'monthly';
    public const FREQUENCY_YEARLY = 'yearly';

    /**
     * Reihenfolge wie das Auswahlfeld und wie das ENUM - vom kürzesten zum
     * längsten Takt. Gleiche Begründung wie bei `Task::STATUSES`: Eine zweite
     * Reihenfolge daneben läuft irgendwann auseinander.
     *
     * @var list<string>
     */
    public const FREQUENCIES = [
        self::FREQUENCY_DAILY,
        self::FREQUENCY_WEEKLY,
        self::FREQUENCY_MONTHLY,
        self::FREQUENCY_YEARLY,
    ];

    /**
     * Beschriftung je Takt für die Oberfläche. Das Auswahlfeld steht hinter
     * "Wiederhole jeden", deshalb der Singular ohne Artikel: "jeden Tag",
     * "jeden Monat".
     *
     * Steht hier und nicht in der Vorlage - gleiche Begründung wie bei
     * `Task::STATUS_LABELS` und `MailQueue::MAIL_TYPE_LABELS`: Als vier
     * ausgeschriebene `<option>`-Elemente trug die Vorlage den Wert und den
     * Text, und ein per Migration ergänzter Takt wäre im Formular nicht
     * aufgetaucht, obwohl die Spalte ihn kennt.
     *
     * @var array<string, string>
     */
    public const FREQUENCY_LABELS = [
        self::FREQUENCY_DAILY => 'Tag',
        self::FREQUENCY_WEEKLY => 'Woche',
        self::FREQUENCY_MONTHLY => 'Monat',
        self::FREQUENCY_YEARLY => 'Jahr',
    ];

    public $timestamps = false;
    protected $table = 'event_series';

    protected $fillable = [
        'frequency',
        'recurrence_interval',
        'weekdays',
        'end_date'
    ];

    protected $casts = [
        'end_date' => 'date',
    ];

    /** @return HasMany<Event, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class, 'series_id', 'id');
    }
}
