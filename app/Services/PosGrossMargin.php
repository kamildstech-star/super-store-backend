<?php

namespace App\Services;

use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

final class PosGrossMargin
{
    private BigInteger $revenue;
    private BigInteger $cogs;
    private int $unresolved = 0;

    public function __construct()
    {
        $this->revenue = BigInteger::zero();
        $this->cogs = BigInteger::zero();
    }

    // A null aggregate marks a pre-feature transaction; do not backfill from today's costs.
    public function record(?int $revenue, ?int $cost, ?int $missingLines, bool $refund = false): void
    {
        if ($missingLines === null || $missingLines > 0) {
            $this->unresolved++;
        }
        if ($revenue === null || $cost === null) {
            return;
        }
        $this->revenue = $this->revenue->plus($refund ? -$revenue : $revenue);
        $this->cogs = $this->cogs->plus($refund ? -$cost : $cost);
    }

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

    public function summary(int $netSales): array
    {
        $profit = $this->revenue->minus($this->cogs);

        return [
            'complete' => $this->unresolved === 0,
            'unresolved_events' => $this->unresolved,
            'costed_net_revenue_minor' => (string) $this->revenue,
            'unresolved_net_revenue_minor' => (string) BigInteger::of($netSales)->minus($this->revenue),
            'net_cogs_minor' => (string) $this->cogs,
            'gross_margin_minor' => (string) $profit,
            'gross_margin_bps' => $this->unresolved === 0 && $this->revenue->isPositive()
                ? (string) $profit->multipliedBy(10000)->dividedBy($this->revenue, RoundingMode::HalfUp) : null,
        ];
    }
}
