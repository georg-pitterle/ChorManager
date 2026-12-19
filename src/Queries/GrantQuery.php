<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Attachment;
use App\Models\Finance;
use App\Models\FinanceGroup;
use App\Models\GrantItem;
use App\Models\GrantProject;
use App\Models\GrantProjectPlanItem;
use Illuminate\Database\Eloquent\Collection;

/**
 * Liest Posten und Gruppen-Zuordnungen für die Förderungen.
 */
class GrantQuery
{
    /** @return Collection<int, GrantItem> */
    public function items(bool $activeOnly = false): Collection
    {
        $query = GrantItem::query()->ordered();
        if ($activeOnly) {
            $query->where('is_active', true);
        }

        return $query->get();
    }

    /** Alle Kassabuch-Gruppen mit zugeordnetem Posten und Förderprojekt, nach Name. */
    public function groupsWithItems(): Collection
    {
        return FinanceGroup::query()->with(['grantItem', 'grantProject'])->orderBy('name')->get();
    }

    /** Wird der Posten von einer Buchung, einer Gruppe oder einer Kostenplan-Zeile gebraucht? */
    public function isItemInUse(int $id): bool
    {
        return Finance::query()->where('grant_item_id', $id)->exists()
            || FinanceGroup::query()->where('grant_item_id', $id)->exists()
            || GrantProjectPlanItem::query()->where('grant_item_id', $id)->exists();
    }

    /**
     * IDs aller Posten, die irgendwo in Verwendung sind (für die Liste, ohne Abfrage je Zeile).
     *
     * @return list<int>
     */
    public function usedItemIds(): array
    {
        $ids = array_merge(
            Finance::query()->whereNotNull('grant_item_id')->distinct()->pluck('grant_item_id')->all(),
            FinanceGroup::query()->whereNotNull('grant_item_id')->distinct()->pluck('grant_item_id')->all(),
            GrantProjectPlanItem::query()->distinct()->pluck('grant_item_id')->all()
        );

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** Alle Förderprojekte mit Gruppe und Plan, nach Name. */
    public function projects(): Collection
    {
        return GrantProject::query()->with(['financeGroup', 'planItems'])->orderBy('name')->get();
    }

    /** Kassabuch-Gruppen, die Projektgruppe werden dürfen: weder Projekt noch Posten. */
    public function freeProjectGroups(): Collection
    {
        return FinanceGroup::query()
            ->whereNull('grant_item_id')
            ->whereDoesntHave('grantProject')
            ->orderBy('name')
            ->get();
    }

    /**
     * Posten für die Auswahl im Kostenplan: alle aktiven und die ausgeblendeten, die schon im Plan stehen.
     *
     * @return Collection<int, GrantItem>
     */
    public function selectableItemsForPlan(GrantProject $project): Collection
    {
        $inPlan = GrantProjectPlanItem::query()->where('grant_project_id', $project->id)->pluck('grant_item_id')->all();

        return GrantItem::query()
            ->ordered()
            ->where(static fn ($query) => $query->where('is_active', true)->orWhereIn('id', $inPlan))
            ->get();
    }

    /**
     * Metadaten (ohne Inhalt) eines Anhangs, der als Rechnung der Förderübersicht in Frage
     * kommt: hängt an einer Ausgabe, die weder storniert noch selbst eine Gegenbuchung ist.
     * Alles andere ergibt null. Ob die Buchung auch in einer Postenzeile stehen kann, prüft
     * GrantController zusätzlich über den GrantItemResolver.
     */
    public function invoiceAttachment(int $attachmentId): ?Attachment
    {
        if ($attachmentId <= 0) {
            return null;
        }

        return Attachment::query()
            ->select(Attachment::METADATA_COLUMNS)
            ->whereKey($attachmentId)
            ->where('entity_type', Finance::ENTITY_TYPE)
            ->whereIn(
                'entity_id',
                Finance::query()->select('id')->where('type', Finance::TYPE_EXPENSE)->withoutReversalPairs()
            )
            ->first();
    }
}
