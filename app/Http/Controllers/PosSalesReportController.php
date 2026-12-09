<?php

namespace App\Http\Controllers;

use App\Models\PosOrder;
use App\Models\PosRefund;
use App\Services\PosGrossMargin;
use App\Services\PosListing;
use App\Services\PosOrderNumber;
use App\Services\PosReportRange;
use App\Services\PosSaleAmounts;
use Brick\Math\BigInteger;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PosSalesReportController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $filters = PosListing::filters($request);
        $range = PosReportRange::fromRequest($request);
        $options = $request->validate([
            'cashier_id' => ['sometimes', 'integer', 'min:1'],
            'kind' => ['sometimes', 'in:sales,refunds'],
        ]);

        $page = (int) ($filters['page'] ?? 1);
        $size = (int) ($filters['per_page'] ?? 15);
        $cashierId = isset($options['cashier_id']) ? (int) $options['cashier_id'] : null;
        $kind = $options['kind'] ?? 'sales';

        // Keep aggregates and detail on one snapshot on MySQL's default REPEATABLE READ.
        return DB::transaction(fn () => response()->json(
            $this->report($range, $kind, $page, $size, $cashierId)
        )->header('Cache-Control', 'no-store'));
    }

    private function report(PosReportRange $range, string $kind, int $page, int $size, ?int $cashierId): array
    {
        $orders = DB::table('pos_orders')->where('finalized_at', '>=', $range->utcStart())
            ->where('finalized_at', '<', $range->utcEnd());
        // Use the refund posting date, not the original sale's date.
        $refunds = DB::table('pos_refunds')->where('posted_at', '>=', $range->utcStart())
            ->where('posted_at', '<', $range->utcEnd());
        $sales = (clone $orders)->when($cashierId !== null, fn (Builder $q) => $q->where('finalized_by', $cashierId));
        $returns = (clone $refunds)->when($cashierId !== null, fn (Builder $q) => $q->where('pos_refunds.user_id', $cashierId));

        $gross = $paid = $revenue = $cogs = $cashAtCheckout = $newCredit = BigInteger::zero();
        $count = $unresolved = $legacyCount = 0;
        $payments = [];
        $payment = "COALESCE(payment_method, 'unrecorded')";
        foreach ($this->totals(clone $sales)->selectRaw("$payment AS method, SUM(gross_minor) AS gross, COUNT(*) - COUNT(gross_minor) AS legacy_count,
                SUM(COALESCE(cash_paid_minor, CASE WHEN payment_method = 'cash' THEN total_minor ELSE 0 END)) AS cash_at_checkout,
                SUM(COALESCE(credit_minor, 0)) AS new_credit")
            ->groupByRaw($payment)->get() as $group) {
            $gross = $gross->plus((string) ($group->gross ?? 0));
            $paid = $paid->plus((string) $group->paid);
            $revenue = $revenue->plus((string) $group->costed_revenue);
            $cogs = $cogs->plus((string) $group->cogs);
            $cashAtCheckout = $cashAtCheckout->plus((string) $group->cash_at_checkout);
            $newCredit = $newCredit->plus((string) $group->new_credit);
            $count += (int) $group->record_count;
            $unresolved += (int) $group->unresolved;
            $legacyCount += (int) $group->legacy_count;
            $payments[$group->method] = ['method' => $group->method, 'total_minor' => (string) $group->paid, 'order_count' => (int) $group->record_count];
        }
        ksort($payments);

        // Normal operation never reads order lines for report summaries. Preserve totals if a
        // finalized row was written by the old code after backfill (e.g. rollback and redeploy).
        if ($legacyCount > 0) {
            foreach ((clone $sales)->whereNull('gross_minor')->select('id', 'lines')->lazyById(250) as $oldSale) {
                $gross = $gross->plus(PosSaleAmounts::grossMinor(json_decode($oldSale->lines, true, 512, JSON_THROW_ON_ERROR)));
            }
        }

        $refund = $this->totals(clone $returns)->selectRaw('
            COALESCE(SUM(COALESCE(cash_refund_minor, total_minor)), 0) AS cash_refunds,
            COALESCE(SUM(COALESCE(credit_reduction_minor, 0)), 0) AS credit_reductions
        ')->first();
        $refundCount = (int) $refund->record_count;
        $net = $paid->minus((string) $refund->paid);
        $margin = PosGrossMargin::summarize(
            $revenue->minus((string) $refund->costed_revenue), $cogs->minus((string) $refund->cogs),
            $unresolved + (int) $refund->unresolved, $net,
        );

        $rows = $kind === 'sales'
            ? $this->salesPage($sales, $page, $size)
            : $this->refundsPage($returns, $page, $size);
        $rowCount = $kind === 'sales' ? $count : $refundCount;
        $offset = ($page - 1) * $size;

        return [
            'range' => $range->data(),
            'summary' => [
                'gross_minor' => (string) $gross, 'discount_minor' => (string) $gross->minus($paid),
                'sales_after_discount_minor' => (string) $paid, 'refunds_minor' => (string) $refund->paid,
                'net_sales_minor' => (string) $net, 'refund_count' => $refundCount, 'order_count' => $count,
            ],
            'khata' => [
                'cash_at_checkout_minor' => (string) $cashAtCheckout,
                'new_credit_minor' => (string) $newCredit,
                'cash_refunds_minor' => (string) $refund->cash_refunds,
                'credit_reductions_minor' => (string) $refund->credit_reductions,
            ] + $this->khataBalances($range, $cashierId),
            'payments' => array_values($payments),
            'cashiers' => $this->cashiers($orders, $refunds),
            'margin' => $margin,
            'data' => $rows,
            'meta' => [
                'page' => $page, 'per_page' => $size, 'last_page' => max(1, (int) ceil($rowCount / $size)),
                'total' => $rowCount, 'from' => $rows ? $offset + 1 : null, 'to' => $rows ? $offset + count($rows) : null,
            ],
        ];
    }

    private function khataBalances(PosReportRange $range, ?int $cashierId): array
    {
        // A payment reversal counts in its own posting period. Reversing an opening
        // balance has no cash impact and never appears in the collections amount.
        $posted = DB::table('pos_khata_entries as entry')
            ->leftJoin('pos_khata_entries as original', 'original.id', '=', 'entry.reverses_id')
            ->where('entry.created_at', '>=', $range->utcStart())
            ->where('entry.created_at', '<', $range->utcEnd())
            ->when($cashierId !== null, fn (Builder $q) => $q->where('entry.user_id', $cashierId))
            ->where(fn (Builder $q) => $q->where('entry.kind', 'collection')
                ->orWhere(fn (Builder $reverse) => $reverse->where('entry.kind', 'reversal')->where('original.kind', 'collection')))
            ->selectRaw('COALESCE(-SUM(entry.amount_minor), 0) AS net_collections')
            ->first();
        // A customer's balance is not the sum of just the visible period or cashier.
        $balance = DB::table('pos_khata_entries')->selectRaw('COALESCE(SUM(amount_minor), 0) AS outstanding')->first();

        return [
            'collections_minor' => (string) $posted->net_collections,
            'outstanding_minor' => (string) $balance->outstanding,
        ];
    }

    private function totals(Builder $query): Builder
    {
        // Preserve incomplete historical costs and exclude partially populated cost pairs from both sums.
        $known = 'costed_revenue_minor IS NOT NULL AND cogs_minor IS NOT NULL';

        return $query->selectRaw("
            COUNT(*) AS record_count, COALESCE(SUM(total_minor), 0) AS paid,
            COALESCE(SUM(CASE WHEN $known THEN costed_revenue_minor ELSE 0 END), 0) AS costed_revenue,
            COALESCE(SUM(CASE WHEN $known THEN cogs_minor ELSE 0 END), 0) AS cogs,
            COUNT(CASE WHEN uncosted_lines IS NULL OR uncosted_lines > 0 THEN 1 END) AS unresolved
        ");
    }

    private function salesPage(Builder $sales, int $page, int $size): array
    {
        $rows = $sales->leftJoin('users as finalizer', 'finalizer.id', '=', 'pos_orders.finalized_by')
            ->orderByDesc('finalized_at')->orderByDesc('pos_orders.id')->forPage($page, $size)
            ->get(['pos_orders.id', 'business_date', 'daily_number', 'finalized_at', 'finalized_cashier',
                'finalizer.name as cashier_name', 'customer', 'line_count', 'total_minor', 'payment_method', 'credit_minor', 'cash_paid_minor']);

        return PosOrder::hydrate($rows->all())->map(static fn (PosOrder $order) => [
            'id' => (int) $order->id, 'reference' => $order->reference, 'business_date' => $order->business_date,
            'finalized_at' => $order->finalized_at, 'cashier' => $order->finalized_cashier ?: $order->cashier_name,
            'customer' => $order->customer, 'line_count' => $order->line_count, 'total_minor' => (string) $order->total_minor,
            'payment_method' => $order->payment_method ?? 'unrecorded',
            'cash_paid_minor' => $order->cash_paid_minor !== null || $order->payment_method === 'cash'
                ? (string) ($order->cash_paid_minor ?? $order->total_minor) : null,
            'credit_minor' => (string) ($order->credit_minor ?? 0),
        ])->all();
    }

    private function refundsPage(Builder $refunds, int $page, int $size): array
    {
        $rows = $refunds->join('pos_orders as origin', 'origin.id', '=', 'pos_refunds.order_id')
            ->orderByDesc('posted_at')->orderByDesc('pos_refunds.id')->forPage($page, $size)
            ->get(['pos_refunds.id', 'pos_refunds.order_id', 'posted_at', 'actor', 'pos_refunds.total_minor',
                'pos_refunds.cash_refund_minor', 'pos_refunds.credit_reduction_minor', 'origin.business_date', 'origin.daily_number']);

        return PosRefund::hydrate($rows->all())->map(static fn (PosRefund $refund) => [
            'id' => (int) $refund->id, 'order_id' => (int) $refund->order_id, 'posted_at' => $refund->posted_at,
            'order_reference' => PosOrderNumber::reference((int) $refund->order_id, $refund->daily_number),
            'order_business_date' => $refund->business_date, 'cashier' => $refund->actor, 'total_minor' => (string) $refund->total_minor,
            'cash_refund_minor' => (string) ($refund->cash_refund_minor ?? $refund->total_minor),
            'credit_reduction_minor' => (string) ($refund->credit_reduction_minor ?? 0),
        ])->all();
    }

    private function cashiers(Builder $sales, Builder $refunds): array
    {
        // Preserve the API's date-range operator options even when a cashier filter is applied.
        // Sales take precedence over refunds; legacy names use the same ordering as before.
        $saleOptions = $sales->whereNotNull('finalized_by')
            ->leftJoin('users as finalizer', 'finalizer.id', '=', 'pos_orders.finalized_by')
            ->selectRaw('finalized_by AS id, finalizer.name AS current_name, finalized_cashier AS snapshot_name,
                ROW_NUMBER() OVER (PARTITION BY finalized_by ORDER BY finalized_at, pos_orders.id) AS operator_row');
        $refundOptions = $refunds->selectRaw('user_id AS id, actor AS snapshot_name,
            ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY posted_at DESC, id DESC) AS operator_row');
        $cashiers = [];
        foreach (DB::query()->fromSub($saleOptions, 'sale_operators')->where('operator_row', 1)->get() as $operator) {
            $cashiers[$operator->id] = [
                'id' => (int) $operator->id,
                'name' => $operator->current_name ?: ($operator->snapshot_name ?: 'Cashier #'.$operator->id),
            ];
        }
        foreach (DB::query()->fromSub($refundOptions, 'refund_operators')->where('operator_row', 1)->get() as $operator) {
            $cashiers[$operator->id] ??= ['id' => (int) $operator->id, 'name' => $operator->snapshot_name];
        }
        uasort($cashiers, static fn (array $a, array $b) => strnatcasecmp($a['name'], $b['name']) ?: ($a['id'] <=> $b['id']));

        return array_values($cashiers);
    }
}
