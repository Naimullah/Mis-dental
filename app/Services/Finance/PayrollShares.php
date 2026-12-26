<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Splits an amount by percentages so that the parts always add up to the amount. */
final class PayrollShares
{
    /**
     * Each part is rounded down, then the smallest currency units left over go to the parts
     * that lost the most. With shares totalling 100 no part is counted twice or lost.
     *
     * @param  array<int, string>  $percents  branch id => percentage
     * @return array<int, string> branch id => amount at the currency's scale
     */
    public static function split(string $total, int $scale, array $percents): array
    {
        $scale = max(0, $scale);
        ksort($percents);
        $total = BigDecimal::of($total)->toScale($scale, RoundingMode::HalfUp);
        $parts = [];
        $lost = [];
        $left = $total;
        foreach ($percents as $branch => $percent) {
            $exact = $total->multipliedBy($percent)->withPointMovedLeft(2);
            $parts[$branch] = $exact->toScale($scale, RoundingMode::Down);
            $lost[$branch] = $exact->minus($parts[$branch]);
            $left = $left->minus($parts[$branch]);
        }
        // Stable sort: equal losses keep the branch order.
        uasort($lost, fn (BigDecimal $a, BigDecimal $b): int => $b->compareTo($a));
        $unit = BigDecimal::ofUnscaledValue(1, $scale);
        foreach (array_keys($lost) as $branch) {
            if (! $left->isPositive()) {
                break;
            }
            $parts[$branch] = $parts[$branch]->plus($unit);
            $left = $left->minus($unit);
        }

        return array_map(fn (BigDecimal $part): string => (string) $part, $parts);
    }
}
