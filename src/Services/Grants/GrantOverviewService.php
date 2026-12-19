<?php

declare(strict_types=1);

namespace App\Services\Grants;

use App\Models\Finance;
use App\Util\DecimalCents;
use Carbon\CarbonImmutable;

/**
 * Rechnet die Förderübersicht für laufende Kosten: Ausgaben mit Rechnungsdatum im Zeitraum,
 * ohne Stornopaare und ohne Buchungen eines Förderprojekts, je wirksamem Posten summiert.
 *
 * Beträge laufen intern in ganzen Cent (kein Gleitkomma) und kommen als Dezimal-Strings heraus.
 */
final class GrantOverviewService
{
    public function __construct(private readonly GrantItemResolver $resolver)
    {
    }

    /**
     * @param array<int, int> $sharePercentByItemId Anteil je Posten-ID; fehlend oder außerhalb 1-100 gilt 100
     */
    public function runningCosts(
        CarbonImmutable $from,
        CarbonImmutable $to,
        array $sharePercentByItemId = []
    ): GrantOverview {
        $finances = Finance::query()
            ->where('type', Finance::TYPE_EXPENSE)
            ->whereBetween('invoice_date', [$from->format('Y-m-d'), $to->format('Y-m-d')])
            ->withoutReversalPairs()
            ->with('attachments')
            ->orderBy('invoice_date')
            ->orderBy('running_number')
            ->get();
        $resolved = $this->resolver->resolveMany($finances);

        /** @var array<int, array{item: \App\Models\GrantItem, cents: int, finances: list<Finance>}> $byItem */
        $byItem = [];
        $withoutItem = [];
        $ambiguous = [];
        $withoutCents = 0;
        $ambiguousCents = 0;
        foreach ($finances as $finance) {
            $result = $resolved[(int) $finance->id];
            if ($result->projectIds !== []) {
                continue;
            }
            $cents = DecimalCents::parse((string) $finance->amount);
            if ($result->item !== null) {
                $itemId = (int) $result->item->id;
                $byItem[$itemId] ??= ['item' => $result->item, 'cents' => 0, 'finances' => []];
                $byItem[$itemId]['cents'] += $cents;
                $byItem[$itemId]['finances'][] = $finance;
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
        $totalCents = 0;
        foreach ($byItem as $itemId => $entry) {
            $percent = self::normalizePercent($sharePercentByItemId[$itemId] ?? 100);
            $creditedCents = DecimalCents::share($entry['cents'], $percent);
            $totalCents += $creditedCents;
            $rows[] = new GrantOverviewRow(
                $entry['item'],
                DecimalCents::format($entry['cents']),
                $percent,
                DecimalCents::format($creditedCents),
                $entry['finances']
            );
        }

        return new GrantOverview(
            $rows,
            DecimalCents::format($totalCents),
            $withoutItem,
            DecimalCents::format($withoutCents),
            $ambiguous,
            DecimalCents::format($ambiguousCents)
        );
    }

    private static function normalizePercent(int $percent): int
    {
        return $percent >= 1 && $percent <= 100 ? $percent : 100;
    }
}
