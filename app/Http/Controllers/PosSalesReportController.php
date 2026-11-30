<?php

namespace App\Http\Controllers;

use App\Models\PosOrder;
use App\Models\PosRefund;
use App\Services\PosListing;
use App\Services\PosGrossMargin;
use App\Services\PosOrderNumber;
use App\Services\PosReportRange;
use App\Services\PosSaleAmounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        $offset = ($page - 1) * $size;
        $cashierId = isset($options['cashier_id']) ? (int) $options['cashier_id'] : null;
        $query = PosOrder::query()
            ->leftJoin('users as finalizer', 'finalizer.id', '=', 'pos_orders.finalized_by')
            ->where('pos_orders.finalized_at', '>=', $range->utcStart())
            ->where('pos_orders.finalized_at', '<', $range->utcEnd())
            ->orderByDesc('pos_orders.finalized_at')->orderByDesc('pos_orders.id')
            ->select([
                'pos_orders.id', 'pos_orders.finalized_at', 'pos_orders.finalized_by', 'pos_orders.finalized_cashier',
                'pos_orders.customer', 'pos_orders.line_count', 'pos_orders.total_minor', 'pos_orders.payment_method',
                'pos_orders.lines', 'pos_orders.costed_revenue_minor', 'pos_orders.cogs_minor', 'pos_orders.uncosted_lines', 'pos_orders.business_date', 'pos_orders.daily_number', 'finalizer.name as cashier_name',
            ]);

        $kind = $options['kind'] ?? 'sales';
        $gross = $paid = $count = $refunded = $refundCount = 0;
        $payments = $cashiers = $rows = [];
        $margin = new PosGrossMargin;
        // Read the same finalized rows for summary, payment breakdown, and paginated detail.
        // Use immutable line snapshots; current prices/discounts must not change old reports.
        foreach ($query->cursor() as $order) {
            if ($order->finalized_by !== null) {
                $cashiers[$order->finalized_by] = [
                    'id' => (int) $order->finalized_by,
                    'name' => $order->cashier_name ?: ($order->finalized_cashier ?: 'Cashier #'.$order->finalized_by),
                ];
            }
            if ($cashierId !== null && (int) $order->finalized_by !== $cashierId) {
                continue;
            }

            $gross += PosSaleAmounts::grossMinor($order->lines);
            $paid += $order->total_minor;
            $margin->record($order->costed_revenue_minor, $order->cogs_minor, $order->uncosted_lines);
            $method = $order->payment_method ?? 'unrecorded';
            $payments[$method] ??= ['method' => $method, 'total_minor' => 0, 'order_count' => 0];
            $payments[$method]['total_minor'] += $order->total_minor;
            $payments[$method]['order_count']++;
            if ($kind === 'sales' && $count >= $offset && count($rows) < $size) {
                $rows[] = [
                    'id' => $order->id, 'reference' => $order->reference, 'business_date' => $order->business_date,
                    'finalized_at' => $order->finalized_at,
                    'cashier' => $order->finalized_cashier ?: $order->cashier_name,
                    'customer' => $order->customer,
                    'line_count' => $order->line_count,
                    'total_minor' => (string) $order->total_minor,
                    'payment_method' => $method,
                ];
            }
            $count++;
        }

        // Refunds belong to the posting date and posting cashier, independently of the original sale.
        $refunds = PosRefund::query()
            ->join('pos_orders as origin', 'origin.id', '=', 'pos_refunds.order_id')
            ->where('pos_refunds.posted_at', '>=', $range->utcStart())->where('pos_refunds.posted_at', '<', $range->utcEnd())
            ->orderByDesc('pos_refunds.posted_at')->orderByDesc('pos_refunds.id')
            ->select([
                'pos_refunds.id', 'pos_refunds.posted_at', 'pos_refunds.order_id', 'pos_refunds.user_id', 'pos_refunds.actor',
                'pos_refunds.total_minor', 'pos_refunds.costed_revenue_minor', 'pos_refunds.cogs_minor', 'pos_refunds.uncosted_lines', 'origin.business_date', 'origin.daily_number',
            ]);
        foreach ($refunds->cursor() as $refund) {
            $cashiers[$refund->user_id] ??= ['id' => (int) $refund->user_id, 'name' => $refund->actor];
            if ($cashierId !== null && (int) $refund->user_id !== $cashierId) {
                continue;
            }
            $refunded += (int) $refund->total_minor;
            $margin->record($refund->costed_revenue_minor, $refund->cogs_minor, $refund->uncosted_lines, refund: true);
            if ($kind === 'refunds' && $refundCount >= $offset && count($rows) < $size) {
                $rows[] = [
                    'id' => $refund->id, 'order_id' => $refund->order_id, 'posted_at' => $refund->posted_at,
                    'order_reference' => PosOrderNumber::reference($refund->order_id, $refund->daily_number),
                    'order_business_date' => $refund->business_date,
                    'cashier' => $refund->actor, 'total_minor' => (string) $refund->total_minor,
                ];
            }
            $refundCount++;
        }
        $rowCount = $kind === 'refunds' ? $refundCount : $count;

        uasort($cashiers, static fn (array $a, array $b) => strnatcasecmp($a['name'], $b['name']) ?: ($a['id'] <=> $b['id']));
        ksort($payments);
        return response()->json([
            'range' => $range->data(),
            'summary' => [
                'gross_minor' => (string) $gross,
                'discount_minor' => (string) ($gross - $paid),
                'sales_after_discount_minor' => (string) $paid,
                'refunds_minor' => (string) $refunded,
                'net_sales_minor' => (string) ($paid - $refunded),
                'refund_count' => $refundCount,
                'order_count' => $count,
            ],
            'payments' => array_values(array_map(static function (array $payment): array {
                $payment['total_minor'] = (string) $payment['total_minor'];

                return $payment;
            }, $payments)),
            'cashiers' => array_values($cashiers),
            'margin' => $margin->summary($paid - $refunded),
            'data' => $rows,
            'meta' => [
                'page' => $page,
                'per_page' => $size,
                'last_page' => max(1, (int) ceil($rowCount / $size)),
                'total' => $rowCount,
                'from' => $rows ? $offset + 1 : null,
                'to' => $rows ? $offset + count($rows) : null,
            ],
        ])->header('Cache-Control', 'no-store');
    }
}
