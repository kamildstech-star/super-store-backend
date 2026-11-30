<?php

namespace App\Services;

final class PosSaleAmounts
{
    /** Sum the undiscounted line totals using the immutable sale snapshots. */
    public static function grossMinor(array $lines): int
    {
        return array_reduce($lines, static function (int $total, array $line): int {
            $qty = (int) round($line['qty'] * 1000);

            return $total + intdiv($qty * (int) $line['price_minor'] + 500, 1000);
        }, 0);
    }
}
