<?php

declare(strict_types=1);

namespace App\Services\Grants;

use App\Models\Finance;
use App\Models\GrantItem;
use App\Models\GrantProject;
use App\Util\DecimalCents;

/**
 * Rechnet die Abrechnung eines Förderprojekts: Plan je Posten gegen alle Ausgaben der
 * Projektgruppe (ohne Datumsgrenze, ohne Stornopaare). Beträge laufen in ganzen Cent.
 */
final class GrantSettlementService
{
    public function __construct(private readonly GrantItemResolver $resolver)
    {
    }

    public function settle(GrantProject $project): GrantSettlement
    {
        /** @var array<int, array{item: GrantItem, planned: int, actual: int, finances: list<Finance>}> $byItem */
        $byItem = [];
        $plannedTotal = 0;
        foreach ($project->planItems()->with('grantItem')->get() as $line) {
            $cents = DecimalCents::parse((string) $line->planned_amount);
            $itemId = (int) $line->grant_item_id;
            $byItem[$itemId] ??= ['item' => $line->grantItem, 'planned' => 0, 'actual' => 0, 'finances' => []];
            $byItem[$itemId]['planned'] += $cents;
            $plannedTotal += $cents;
        }

        $finances = Finance::query()
            ->where('type', Finance::TYPE_EXPENSE)
            ->whereHas('groups', static fn ($groups) => $groups->whereKey($project->finance_group_id))
            ->withoutReversalPairs()
            ->with('attachments')
            ->orderBy('invoice_date')
            ->orderBy('running_number')
            ->get();
        $resolved = $this->resolver->resolveMany($finances);

        $withoutItem = [];
        $ambiguous = [];
        $withoutCents = 0;
        $ambiguousCents = 0;
        $actualTotal = 0;
        foreach ($finances as $finance) {
            $result = $resolved[(int) $finance->id];
            $cents = DecimalCents::parse((string) $finance->amount);
            if ($result->item !== null) {
                $itemId = (int) $result->item->id;
                $byItem[$itemId] ??= ['item' => $result->item, 'planned' => 0, 'actual' => 0, 'finances' => []];
                $byItem[$itemId]['actual'] += $cents;
                $byItem[$itemId]['finances'][] = $finance;
                $actualTotal += $cents;
            } elseif ($result->state === ResolvedGrantItem::STATE_AMBIGUOUS) {
                $ambiguous[] = $finance;
                $ambiguousCents += $cents;
            } else {
                $withoutItem[] = $finance;
                $withoutCents += $cents;
            }
        }

        uasort($byItem, static fn (array $a, array $b): int => [$a['item']->sort_order, $a['item']->name]
            <=> [$b['item']->sort_order, $b['item']->name]);

        $rows = [];
        foreach ($byItem as $entry) {
            $rows[] = new GrantSettlementRow(
                $entry['item'],
                DecimalCents::format($entry['planned']),
                DecimalCents::format($entry['actual']),
                count($entry['finances']),
                $entry['finances']
            );
        }

        return new GrantSettlement(
            $rows,
            DecimalCents::format($plannedTotal),
            DecimalCents::format($actualTotal),
            $withoutItem,
            DecimalCents::format($withoutCents),
            $ambiguous,
            DecimalCents::format($ambiguousCents)
        );
    }
}
