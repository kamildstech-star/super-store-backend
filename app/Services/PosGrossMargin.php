<?php

namespace App\Services;

use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

final class PosGrossMargin
{
    public static function snapshot(array $lines, string $amountKey, string $costKey): array
    {
        $revenue = $cost = $missing = 0;
        foreach ($lines as $line) {
            if ($line[$costKey] === null) {
                $missing++;
            } else {
                $revenue += (int) $line[$amountKey];
                $cost += $line[$costKey];
            }
        }

        return ['costed_revenue_minor' => $revenue, 'cogs_minor' => $cost, 'uncosted_lines' => $missing];
    }

    public static function summarize(BigInteger $revenue, BigInteger $cogs, int $unresolved, BigInteger $netSales): array
    {
        $profit = $revenue->minus($cogs);

        return [
            'complete' => $unresolved === 0,
            'unresolved_events' => $unresolved,
            'costed_net_revenue_minor' => (string) $revenue,
            'unresolved_net_revenue_minor' => (string) $netSales->minus($revenue),
            'net_cogs_minor' => (string) $cogs,
            'gross_margin_minor' => (string) $profit,
            'gross_margin_bps' => $unresolved === 0 && $revenue->isPositive()
                ? (string) $profit->multipliedBy(10000)->dividedBy($revenue, RoundingMode::HalfUp) : null,
        ];
    }
}
