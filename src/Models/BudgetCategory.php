<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BudgetCategory extends Model
{
    /**
     * Einnahme oder Ausgabe - dieselben zwei Werte wie `finances.type`, und
     * nicht zufällig: `BudgetService::computeActual()` reicht
     * `budget_categories.type` unverändert als Bedingung in die Abfrage auf
     * `finances` weiter. Es ist also ein Vokabular, nicht zwei, und die Liste
     * wird deshalb von `Finance::TYPES` genommen statt ein zweites Mal
     * aufgeschrieben.
     *
     * Dass sie hier überhaupt steht: `ModelSchemaConsistencyTest` hält eine
     * Liste nur dann mit dem ENUM der Spalte zusammen, wenn es sie am Modell
     * der Tabelle gibt. Ohne sie stand `budget_categories.type` ungeprüft da,
     * und `BudgetController` brachte die beiden Werte als eigene Aufzählung mit.
     *
     * @var list<string>
     */
    public const TYPES = Finance::TYPES;

    protected $table = 'budget_categories';

    protected $fillable = [
        'fiscal_year_start',
        'finance_group_id',
        'type',
    ];

    protected $casts = [
        'fiscal_year_start' => 'integer',
        'finance_group_id' => 'integer',
    ];

    /**
     * Die Posten dieser Kategorie, in der Reihenfolge, in der sie angelegt
     * wurden.
     *
     * Die Sortierung steht hier und nicht an der Aufrufstelle - gleiche
     * Begründung wie bei `Event::audienceFilters()`: Vorher kam die Beziehung
     * ohne `ORDER BY` zurück, `BudgetService::getOverview()` reichte sie
     * unverändert an die Vorlage weiter, und `budget/index.twig` stellte die
     * Zeilen in der Reihenfolge der Datenbank dar.
     *
     * Bewusst die Eingabereihenfolge und nicht die Beschreibung: Ein Budget wird
     * in einer gemeinten Ordnung erfasst - die großen Posten zuerst -, und die
     * soll es behalten. Alphabetisch umsortieren kann die Tabelle in der
     * Oberfläche jeder selbst.
     *
     * @return HasMany<BudgetItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(BudgetItem::class, 'budget_category_id', 'id')
            ->orderBy('id');
    }

    /** @return BelongsTo<FinanceGroup, $this> */
    public function financeGroup(): BelongsTo
    {
        return $this->belongsTo(FinanceGroup::class, 'finance_group_id', 'id');
    }

    /**
     * Display name resolved from the linked finance group.
     */
    public function getGroupNameAttribute(): string
    {
        return $this->financeGroup->name ?? '';
    }
}
