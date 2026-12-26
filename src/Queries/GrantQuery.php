<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Attachment;
use App\Models\Finance;
use App\Models\FinanceGroup;
use App\Models\GrantItem;
use App\Models\GrantProject;
use App\Models\GrantProjectPlanItem;
use Illuminate\Database\Eloquent\Builder;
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

    /**
     * Alle Kassabuch-Gruppen mit zugeordnetem Posten und Förderprojekt, nach Name.
     *
     * @return Collection<int, FinanceGroup>
     */
    public function groupsWithItems(): Collection
    {
        return FinanceGroup::query()->with(['grantItem', 'grantProject'])->orderBy('name')->get();
    }

    /**
     * Die Stellen, an denen ein Posten in Verwendung sein kann: eine Buchung, eine
     * Kassabuch-Gruppe oder eine Kostenplan-Zeile.
     *
     * Eine Stelle und nicht zwei, weil beide Seiten derselben Frage daran hängen: Die
     * Liste blendet den Löschen-Knopf an einem verwendeten Posten aus
     * (usedItemIds(), `used_item_ids` in grants/items.twig), und das Löschen selbst
     * weist ihn ab (isItemInUse() in GrantPersistence::deleteItem()). Die beiden
     * standen als zwei Dreierketten nebeneinander - eine vierte Tabelle mit
     * `grant_item_id` hätte eine davon erwischt und die andere stehen lassen, und die
     * Liste hätte ein Löschen angeboten, das danach mit einer Fehlermeldung
     * zurückkommt. Dieselbe Forderung wie bei SponsoringQuery::isAssignable() und
     * VoiceGroupListQuery::allowedProjects(): Angebot und Gegenprobe derselben Frage
     * dürfen nicht auseinanderlaufen.
     *
     * Jeder Aufruf baut die Abfragen neu - ein Builder trägt die Bedingungen des
     * Aufrufers, der ihn weiterverwendet.
     *
     * `whereNotNull` steht auch an der Kostenplan-Zeile, obwohl deren Spalte seit
     * 20261221030000 NOT NULL ist: Die drei lesen sich damit gleich, und wer die
     * Spalte wieder öffnet, muss nicht daran denken.
     *
     * @return array{Builder<Finance>, Builder<FinanceGroup>, Builder<GrantProjectPlanItem>}
     */
    private function itemUsageQueries(): array
    {
        return [
            Finance::query()->whereNotNull('grant_item_id'),
            FinanceGroup::query()->whereNotNull('grant_item_id'),
            GrantProjectPlanItem::query()->whereNotNull('grant_item_id'),
        ];
    }

    /** Wird der Posten von einer Buchung, einer Gruppe oder einer Kostenplan-Zeile gebraucht? */
    public function isItemInUse(int $id): bool
    {
        foreach ($this->itemUsageQueries() as $query) {
            if ($query->where('grant_item_id', $id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * IDs aller Posten, die irgendwo in Verwendung sind (für die Liste, ohne Abfrage je Zeile).
     *
     * @return list<int>
     */
    public function usedItemIds(): array
    {
        $ids = [];
        foreach ($this->itemUsageQueries() as $query) {
            $ids = array_merge($ids, $query->distinct()->pluck('grant_item_id')->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Alle Förderprojekte mit Gruppe und Plan, nach Name.
     *
     * @return Collection<int, GrantProject>
     */
    public function projects(): Collection
    {
        return GrantProject::query()->with(['financeGroup', 'planItems'])->orderBy('name')->get();
    }

    /**
     * Kassabuch-Gruppen, die Projektgruppe werden dürfen: weder Projekt noch Posten.
     *
     * @return Collection<int, FinanceGroup>
     */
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
