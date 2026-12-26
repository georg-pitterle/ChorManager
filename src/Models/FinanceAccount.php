<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinanceAccount extends Model
{
    public const TYPE_CASH = 'cash';
    public const TYPE_BANK = 'bank';

    /**
     * Die Werte spiegeln das ENUM der Spalte `finance_accounts.type`. Die
     * Konstanten gab es schon, die Liste nicht - und erst sie hält
     * ModelSchemaConsistencyTest gegen die Spalte.
     *
     * Nicht zu verwechseln mit `Finance::TYPES`: Das ist die Richtung einer
     * Buchung (Einnahme/Ausgabe), hier steht die Art des Kontos. Beide heißen
     * `type` und meinen Verschiedenes - siehe `paymentMethod()` weiter unten.
     *
     * @var list<string>
     */
    public const TYPES = [
        self::TYPE_CASH,
        self::TYPE_BANK,
    ];

    protected $table = 'finance_accounts';

    protected $fillable = [
        'name',
        'type',
        'iban',
        'opening_balance',
        'opening_date',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'opening_date' => 'date',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /** @return HasMany<Finance, $this> */
    public function finances(): HasMany
    {
        return $this->hasMany(Finance::class, 'finance_account_id', 'id');
    }

    /**
     * Payment method mirrored onto the booking so report, PDF and table sorting
     * keep working on the denormalized column.
     *
     * Rückgabe sind `Finance::PAYMENT_METHOD_*`, nicht die eigenen `TYPE_*`:
     * Hier wird von der Art des Kontos auf die Zahlungsart der Buchung
     * übersetzt. Dass `cash` in beiden Spalten gleich geschrieben wird, machte
     * die Zeile vorher zweideutig - sie gab unbenannte Zeichenketten zurück,
     * und ob `'cash'` den Kontotyp oder die Zahlungsart meinte, stand nirgends.
     */
    public function paymentMethod(): string
    {
        return $this->type === self::TYPE_CASH
            ? Finance::PAYMENT_METHOD_CASH
            : Finance::PAYMENT_METHOD_BANK_TRANSFER;
    }

    /**
     * Normalizes an IBAN for comparison: no spaces, upper case.
     */
    public static function normalizeIban(?string $iban): ?string
    {
        if ($iban === null) {
            return null;
        }

        $normalized = strtoupper(preg_replace('/\s+/', '', trim($iban)) ?? '');

        return $normalized === '' ? null : $normalized;
    }
}
