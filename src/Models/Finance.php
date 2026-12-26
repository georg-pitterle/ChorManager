<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasEntityAttachments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Finance extends Model
{
    use HasEntityAttachments;

    /** Der Wert, unter dem Anhänge an dieser Buchung hängen. */
    public const ENTITY_TYPE = 'finance';

    /**
     * Richtung einer Buchung - Einnahme oder Ausgabe. Die Werte spiegeln das
     * ENUM der Spalte `finances.type`.
     *
     * Wie bei `MailQueue::STATUS_*` und `NewsletterRecipient::STATUS_*` auch:
     * Vorher standen die beiden Werte nur als Zeichenketten da - im
     * FinanceController (Bericht und Filter), im FinanceAccountService und im
     * Seed. Ein Tippfehler an einer davon wäre still geblieben, denn das ENUM
     * weist einen unbekannten Wert nicht in jedem Modus ab, und eine
     * `where('type', 'incom')` hätte schlicht nichts summiert.
     */
    public const TYPE_INCOME = 'income';
    public const TYPE_EXPENSE = 'expense';

    /** @var list<string> */
    public const TYPES = [
        self::TYPE_INCOME,
        self::TYPE_EXPENSE,
    ];

    /**
     * Wie bezahlt wurde. Die Werte spiegeln das ENUM der Spalte
     * `finances.payment_method`.
     *
     * Nicht zu verwechseln mit `FinanceAccount::TYPE_CASH`/`TYPE_BANK`: Das ist
     * die Art des Kontos, nicht die Zahlungsart der Buchung. Beide Spalten
     * schreiben `cash` gleich, meinen aber Verschiedenes, und die Übersetzung
     * zwischen ihnen stand in `FinanceAccount::paymentMethod()` und
     * `FinanceAccountService::defaultAccountForPaymentMethod()` mit unbenannten
     * Zeichenketten da - an beiden Stellen war nicht zu sehen, welche der zwei
     * Bedeutungen gerade gemeint ist.
     */
    public const PAYMENT_METHOD_CASH = 'cash';
    public const PAYMENT_METHOD_BANK_TRANSFER = 'bank_transfer';

    /** @var list<string> */
    public const PAYMENT_METHODS = [
        self::PAYMENT_METHOD_CASH,
        self::PAYMENT_METHOD_BANK_TRANSFER,
    ];

    protected $table = 'finances';
    public $timestamps = false;

    protected $fillable = [
        'running_number',
        'invoice_date',
        'payment_date',
        'description',
        'type',
        'amount',
        'payment_method',
        'finance_account_id',
        'import_hash',
        'reversal_of_id',
        'grant_item_id',
    ];

    protected $casts = [
        'invoice_date' => 'date',
        'payment_date' => 'date',
        'amount' => 'decimal:2',
    ];

    /**
     * Alle Gruppen der Buchung: Kostenart und beliebig viele Anlässe.
     *
     * @return BelongsToMany<FinanceGroup, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(FinanceGroup::class, 'finance_group_assignments', 'finance_id', 'finance_group_id');
    }

    /**
     * Namen der Gruppen, alphabetisch und ohne Rücksicht auf Groß-/Kleinschreibung.
     * Liste, Export und Journal zeigen sie in dieser Reihenfolge, damit dieselbe
     * Zuordnung immer gleich aussieht.
     *
     * @return list<string>
     */
    public function groupNames(): array
    {
        $names = $this->groups->map(static fn(FinanceGroup $group): string => (string) $group->name)->all();
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /** @return BelongsTo<FinanceAccount, $this> */
    public function financeAccount(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'finance_account_id', 'id');
    }

    /**
     * Der eigene Posten der Buchung für die Förderübersicht (leer = aus der Gruppe).
     *
     * @return BelongsTo<GrantItem, $this>
     */
    public function grantItem(): BelongsTo
    {
        return $this->belongsTo(GrantItem::class, 'grant_item_id', 'id');
    }

    /**
     * Ohne Stornopaare: weder eine Gegenbuchung noch eine Buchung, die storniert wurde.
     *
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeWithoutReversalPairs(Builder $query): Builder
    {
        return $query->whereNull('reversal_of_id')->whereDoesntHave('reversedBy');
    }

    /**
     * Die Buchung, die diese Gegenbuchung storniert.
     *
     * @return BelongsTo<Finance, $this>
     */
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(Finance::class, 'reversal_of_id', 'id');
    }

    /**
     * Die Gegenbuchung, die diese Buchung storniert.
     *
     * @return HasOne<Finance, $this>
     */
    public function reversedBy(): HasOne
    {
        return $this->hasOne(Finance::class, 'reversal_of_id', 'id');
    }

    /**
     * Storno-Status bewusst als Accessor statt als isReversal()-Methode und
     * statt eines direkten Relationszugriffs im Template:
     *
     * - Eine parameterlose Methode hält Eloquent beim Property-Zugriff für eine
     *   Relation und wirft "must return a relationship instance".
     * - Auf eine ungeladene Relation greift Twig per Methodenaufruf zu und
     *   bekommt das Relation-Objekt zurück, das immer truthy ist.
     *
     * Accessoren liefern dagegen zuverlässig den Wahrheitswert.
     */
    public function getIsReversalAttribute(): bool
    {
        return $this->reversal_of_id !== null;
    }

    /**
     * Ob diese Buchung ein Storno getragen hat.
     *
     * Drei Wege stehen zur Antwort, in dieser Reihenfolge: die geladene
     * Beziehung, die Spalte aus `withExists('reversedBy')` - und erst zuletzt
     * eine eigene Abfrage.
     *
     * Die mittlere Stufe kam in Lauf 114 dazu. `FinanceBookingService` lädt
     * seine gesperrten Zeilen mit `withExists('reversedBy')` und bekam die
     * Antwort damit schon aus der Datenbank; dieser Zugriff kannte sie nicht
     * und fragte je Zeile noch einmal nach. Ein Sammelvorgang über fünfzig
     * Belege kostete damit fünfzig vermeidbare Abfragen - und zwar genau dann,
     * wenn die Zeilen ohnehin unter `lockForUpdate()` liegen.
     */
    public function getIsReversedAttribute(): bool
    {
        if ($this->relationLoaded('reversedBy')) {
            return $this->getRelation('reversedBy') !== null;
        }

        $withExists = $this->getAttributeValue('reversed_by_exists');
        if ($withExists !== null) {
            return (bool) $withExists;
        }

        return $this->reversedBy()->exists();
    }

    /**
     * Gehört diese Buchung zu einem Storno-Paar - als stornierte Buchung oder
     * als das Storno selbst?
     *
     * Das ist die Frage hinter jeder Sperre, die an einem Storno hängt: Weder
     * die Buchung noch ihre Gegenbuchung darf nachträglich umgewidmet oder ein
     * zweites Mal storniert werden.
     *
     * Sie stand an vier Stellen in drei Schreibweisen: zweimal im
     * `FinanceBookingService` - einmal über `reversed_by_exists`, einmal über
     * `reversedBy()->exists()` - und zweimal in `finances/index.twig` als
     * `item.is_reversal or item.is_reversed`. Die beiden Einzelfragen bleiben,
     * weil die Vorlage für das Abzeichen auseinanderhalten muss, ob eine
     * Buchung storniert wurde oder selbst das Storno ist; zusammengesetzt wird
     * sie jetzt nur noch hier.
     */
    public function isPartOfReversalPair(): bool
    {
        return $this->is_reversal || $this->is_reversed;
    }
}
