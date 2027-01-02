<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Änderungsjournal des Kassabuchs. Jede Anlage, Änderung und jedes Storno einer
 * Buchung hinterlässt hier einen Eintrag mit den Vorher-Werten.
 */
class FinanceRevision extends Model
{
    public const ACTION_CREATE = 'create';
    public const ACTION_UPDATE = 'update';
    public const ACTION_REVERSE = 'reverse';
    /** Buchungsabschluss verschoben - hängt an keiner einzelnen Buchung. */
    public const ACTION_LOCK = 'lock';

    /**
     * Die Werte spiegeln das ENUM der Spalte `finance_revisions.action`. Die
     * Konstanten gab es schon und FinanceJournalService benutzt sie durchweg;
     * gefehlt hat die Liste, und ohne sie stand die Spalte ungeprüft da.
     *
     * @var list<string>
     */
    public const ACTIONS = [
        self::ACTION_CREATE,
        self::ACTION_UPDATE,
        self::ACTION_REVERSE,
        self::ACTION_LOCK,
    ];

    protected $table = 'finance_revisions';
    public $timestamps = false;

    protected $fillable = [
        'finance_id',
        'user_id',
        'user_first_name',
        'user_last_name',
        'action',
        'change_set',
        'created_at',
    ];

    /**
     * `change_set` als `json:unicode` und nicht als `array`: Beide decodieren
     * beim Lesen gleich, aber `array` schreibt Umlaute als `\uXXXX`. Die Spalte
     * ist das Journal des Kassabuchs - wer darin einmal per SQL nachsieht, soll
     * "Grüße" lesen und nicht "Gr\u00fc\u00dfe". `json:unicode` schreibt
     * byte-identisch das, was FinanceJournalService vorher von Hand mit
     * `json_encode(..., JSON_UNESCAPED_UNICODE)` erzeugt hat.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'created_at' => 'datetime',
        'change_set' => 'json:unicode',
    ];

    /** @return BelongsTo<Finance, $this> */
    public function finance(): BelongsTo
    {
        return $this->belongsTo(Finance::class, 'finance_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id')->select(User::qualifiedListColumns());
    }

    /**
     * Die handelnde Person für die Anzeige - als Vor-/Nachname-Paar, damit der
     * `person_name`-Filter die eingestellte Namensreihenfolge anwenden kann.
     *
     * Gelesen wird der Schnappschuss aus der Zeile, nicht das verknüpfte
     * Mitglied: Nur so bleibt der Eintrag lesbar, nachdem das Mitglied gelöscht
     * wurde. `null` heißt "keine Person" und wird als "System" angezeigt.
     *
     * Bewusst ein Accessor und keine actor()-Methode - gleiche Begründung wie bei
     * Finance::getIsReversalAttribute(): Eine parameterlose Methode hält Eloquent
     * beim Property-Zugriff für eine Relation und wirft "must return a
     * relationship instance", sobald das Template sie anfasst.
     *
     * @return array{first_name: string, last_name: string}|null
     */
    public function getActorAttribute(): ?array
    {
        $firstName = trim((string) $this->getAttribute('user_first_name'));
        $lastName = trim((string) $this->getAttribute('user_last_name'));

        if ($firstName === '' && $lastName === '') {
            return null;
        }

        return ['first_name' => $firstName, 'last_name' => $lastName];
    }

    /**
     * Decoded change set: field => ['from' => mixed, 'to' => mixed].
     *
     * Das Decodieren erledigt der Cast; hier bleibt nur die Zusicherung, dass
     * ein Aufrufer immer ein Array bekommt. `null` steht für "nichts geändert"
     * (ACTION_LOCK schreibt das), und eine unlesbare Zeile soll die
     * Journalansicht nicht abbrechen lassen.
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public function changeSet(): array
    {
        $decoded = $this->getAttribute('change_set');

        return is_array($decoded) ? $decoded : [];
    }
}
