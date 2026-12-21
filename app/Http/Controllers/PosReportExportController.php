<?php

namespace App\Http\Controllers;

use App\Models\PosOrder;
use App\Services\PosOrderNumber;
use App\Services\PosReportRange;
use App\Services\PosSaleAmounts;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PosReportExportController extends Controller
{
    public function __invoke(Request $request, string $kind): StreamedResponse
    {
        $range = PosReportRange::fromRequest($request);
        $filename = sprintf('pos-%s-%s-to-%s.csv', $kind, $range->start->toDateString(), $range->end->toDateString());

        return response()->streamDownload(function () use ($range, $kind): void {
            $stream = fopen('php://output', 'wb');
            try {
                fwrite($stream, "\xEF\xBB\xBF");
                $rows = match ($kind) {
                    'sales' => $this->sales($range),
                    'refunds' => $this->refunds($range),
                    'drawer-closings' => $this->drawerClosings($range),
                    'price-changes' => $this->priceChanges($range),
                };
                foreach ($rows as $row) {
                    fputcsv($stream, $row, ',', '"', '', "\r\n");
                }
            } finally {
                fclose($stream);
            }
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function sales(PosReportRange $range): iterable
    {
        yield [
            'Order ID', 'Order reference', 'Order business date (PKT)', 'Finalized at (PKT)',
            'Operator', 'Customer', 'Line count', 'Payment method', 'Shift ID',
            'Gross sales (PKR)', 'Discounts (PKR)', 'Sales after discounts (PKR)', 'Cash tendered (PKR)', 'Cash change (PKR)',
            'Cash kept at checkout (PKR)', 'Udhar added (PKR)',
        ];
        $orders = PosOrder::query()
            ->leftJoin('users as finalizer', 'finalizer.id', '=', 'pos_orders.finalized_by')
            ->where('pos_orders.finalized_at', '>=', $range->utcStart())
            ->where('pos_orders.finalized_at', '<', $range->utcEnd())
            ->select([
                'pos_orders.id', 'pos_orders.business_date', 'pos_orders.daily_number', 'pos_orders.finalized_at',
                'pos_orders.finalized_cashier', 'finalizer.name as cashier_name', 'pos_orders.customer',
                'pos_orders.line_count', 'pos_orders.payment_method', 'pos_orders.cash_session_id',
                'pos_orders.gross_minor', 'pos_orders.total_minor', 'pos_orders.cash_received_minor',
                'pos_orders.cash_paid_minor', 'pos_orders.credit_minor',
            ])->selectRaw('CASE WHEN pos_orders.gross_minor IS NULL THEN pos_orders.`lines` END AS `lines`')
            ->lazyById(250, 'pos_orders.id', 'id');
        foreach ($orders as $order) {
            $gross = $order->gross_minor ?? PosSaleAmounts::grossMinor($order->lines);
            $cash = $order->cash_paid_minor ?? ($order->payment_method === 'cash' ? $order->total_minor : null);
            yield [
                $order->id, $order->reference, $order->business_date ?? '', self::pkt($order->finalized_at),
                self::text($order->finalized_cashier ?: $order->cashier_name), self::text($order->customer), $order->line_count,
                self::text($order->payment_method ?? 'unrecorded'), $order->cash_session_id ?? '',
                self::pkr($gross), self::pkr($gross - $order->total_minor), self::pkr($order->total_minor),
                self::pkr($order->cash_received_minor),
                self::pkr($order->cash_received_minor === null || $cash === null ? null : $order->cash_received_minor - (int) $cash),
                self::pkr($cash), self::pkr($order->credit_minor ?? 0),
            ];
        }
    }

    private function refunds(PosReportRange $range): iterable
    {
        yield [
            'Refund ID', 'Refund reference', 'Original order ID', 'Original order reference', 'Original order business date (PKT)',
            'Posted at (PKT)', 'Operator', 'Shift ID', 'Cash refund (PKR)', 'Udhar reduced (PKR)', 'Refund total (PKR)',
        ];
        $refunds = DB::table('pos_refunds')
            ->join('pos_orders as origin', 'origin.id', '=', 'pos_refunds.order_id')
            ->where('pos_refunds.posted_at', '>=', $range->utcStart())
            ->where('pos_refunds.posted_at', '<', $range->utcEnd())
            ->select([
                'pos_refunds.id', 'pos_refunds.order_id', 'origin.daily_number', 'origin.business_date',
                'pos_refunds.posted_at', 'pos_refunds.actor', 'pos_refunds.cash_session_id', 'pos_refunds.total_minor',
                'pos_refunds.cash_refund_minor', 'pos_refunds.credit_reduction_minor',
            ])->lazyById(250, 'pos_refunds.id', 'id');
        foreach ($refunds as $refund) {
            yield [
                $refund->id, 'RF-'.str_pad((string) $refund->id, 3, '0', STR_PAD_LEFT), $refund->order_id,
                PosOrderNumber::reference((int) $refund->order_id, $refund->daily_number === null ? null : (int) $refund->daily_number),
                $refund->business_date ?? '', self::pkt($refund->posted_at), self::text($refund->actor),
                $refund->cash_session_id ?? '', self::pkr($refund->cash_refund_minor ?? $refund->total_minor),
                self::pkr($refund->credit_reduction_minor ?? 0), self::pkr($refund->total_minor),
            ];
        }
    }

    private function drawerClosings(PosReportRange $range): iterable
    {
        yield [
            'Shift ID', 'Opened at (PKT)', 'Closed at (PKT)', 'Opened by', 'Closed by',
            'Opening cash (PKR)', 'Cash sales (PKR)', 'Cash refunds (PKR)', 'Cash in (PKR)', 'Cash out (PKR)',
            'Expected cash (PKR)', 'Counted cash (PKR)', 'Variance (counted minus expected, PKR)',
        ];
        $closings = DB::table('pos_cash_sessions')
            ->where('closed_at', '>=', $range->utcStart())->where('closed_at', '<', $range->utcEnd())
            ->select([
                'id', 'opened_at', 'closed_at', 'opener', 'closer', 'opening_minor', 'sales_minor',
                'refunds_minor', 'cash_in_minor', 'cash_out_minor', 'expected_minor', 'counted_minor', 'variance_minor',
            ])->lazyById(250);
        foreach ($closings as $shift) {
            yield [
                $shift->id, self::pkt($shift->opened_at), self::pkt($shift->closed_at), self::text($shift->opener), self::text($shift->closer),
                self::pkr($shift->opening_minor), self::pkr($shift->sales_minor), self::pkr($shift->refunds_minor),
                self::pkr($shift->cash_in_minor), self::pkr($shift->cash_out_minor), self::pkr($shift->expected_minor),
                self::pkr($shift->counted_minor), self::pkr($shift->variance_minor),
            ];
        }
    }

    private function priceChanges(PosReportRange $range): iterable
    {
        yield [
            'Order ID', 'Order reference', 'Order business date (PKT)', 'Finalized at (PKT)',
            'SKU', 'Product', 'Quantity', 'Catalog unit price at entry (PKR)', 'Applied unit price (PKR)',
            'Unit price change (PKR)', 'Explicit discount (%)', 'Price change recorded by', 'Reason', 'Classification',
        ];
        // No backfill: only lines that actually recorded a price audit are exported.
        $orders = PosOrder::query()->where('finalized_at', '>=', $range->utcStart())
            ->where('finalized_at', '<', $range->utcEnd())
            ->select(['id', 'business_date', 'daily_number', 'finalized_at', 'lines'])->lazyById(250);
        foreach ($orders as $order) {
            foreach ($order->lines as $line) {
                $audit = $line['price_audit'] ?? null;
                if ($audit === null) {
                    continue;
                }
                yield [
                    $order->id, $order->reference, $order->business_date ?? '', self::pkt($order->finalized_at),
                    self::text($line['sku']), self::text($line['name']), (string) $line['qty'],
                    self::pkr($audit['catalog_price_minor']), self::pkr($audit['applied_price_minor']),
                    self::pkr($audit['applied_price_minor'] - $audit['catalog_price_minor']), (string) $line['discount'],
                    self::text($audit['actor']), self::text($audit['reason']),
                    $audit['kind'] === 'manual' ? 'Manual override' : 'Unclassified price difference',
                ];
            }
        }
    }

    private static function pkt(\DateTimeInterface|string $value): string
    {
        return CarbonImmutable::parse($value, 'UTC')->setTimezone(PosOrderNumber::TIMEZONE)->format('Y-m-d H:i:s');
    }

    private static function pkr(int|string|null $minor): string
    {
        if ($minor === null) {
            return '';
        }
        $value = (int) $minor;
        $abs = abs($value);

        return sprintf('%s%d.%02d', $value < 0 ? '-' : '', intdiv($abs, 100), $abs % 100);
    }

    // CSV quotes protect delimiters, not spreadsheet formulas. Prefix untrusted text
    // that could be evaluated, including after spaces/format characters. Money remains numeric.
    private static function text(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        return preg_match('/^(?:[\x00-\x1F\x7F]|[\p{Z}\p{Cc}\p{Cf}]*[=+@－＋＝＠-])/u', $value) !== 0 ? "'".$value : $value;
    }
}
