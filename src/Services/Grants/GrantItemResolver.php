<?php

declare(strict_types=1);

namespace App\Services\Grants;

use App\Models\Finance;
use App\Models\FinanceGroup;
use App\Models\GrantItem;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Ermittelt den wirksamen Posten einer Buchung: erst der Posten an der Buchung,
 * sonst der eine Posten, den ihre Gruppen liefern. Gruppen eines Förderprojekts
 * zählen dabei nicht (sie sagen „wozu“, nicht „wofür“). Rein lesend; fehlende
 * Beziehungen werden einmal für alle Buchungen nachgeladen.
 */
final class GrantItemResolver
{
    private const RELATIONS = ['grantItem', 'groups.grantItem', 'groups.grantProject'];

    public function resolve(Finance $finance): ResolvedGrantItem
    {
        $finance->loadMissing(self::RELATIONS);

        return $this->resolveLoaded($finance);
    }

    /**
     * @param iterable<Finance> $finances
     * @return array<int, ResolvedGrantItem> Schlüssel ist die ID der Buchung
     */
    public function resolveMany(iterable $finances): array
    {
        $collection = new EloquentCollection();
        foreach ($finances as $finance) {
            $collection->push($finance);
        }
        $collection->loadMissing(self::RELATIONS);

        $resolved = [];
        foreach ($collection as $finance) {
            $resolved[(int) $finance->id] = $this->resolveLoaded($finance);
        }

        return $resolved;
    }

    private function resolveLoaded(Finance $finance): ResolvedGrantItem
    {
        $projectIds = [];
        /** @var array<int, GrantItem> $groupItems */
        $groupItems = [];
        /** @var FinanceGroup $group */
        foreach ($finance->groups as $group) {
            if ($group->grantProject !== null) {
                $projectIds[] = (int) $group->grantProject->id;
                continue;
            }
            if ($group->grantItem !== null) {
                $groupItems[(int) $group->grantItem->id] = $group->grantItem;
            }
        }
        $projectIds = array_values(array_unique($projectIds));
        sort($projectIds);

        if ($finance->grantItem !== null) {
            return new ResolvedGrantItem(ResolvedGrantItem::STATE_OWN, $finance->grantItem, $projectIds);
        }
        if (count($groupItems) === 1) {
            return new ResolvedGrantItem(ResolvedGrantItem::STATE_GROUP, reset($groupItems), $projectIds);
        }

        $state = $groupItems === [] ? ResolvedGrantItem::STATE_NONE : ResolvedGrantItem::STATE_AMBIGUOUS;

        return new ResolvedGrantItem($state, null, $projectIds);
    }
}
