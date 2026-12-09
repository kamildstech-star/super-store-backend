<?php

namespace App\Services;

use App\Models\PosOrder;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PosKhata
{
    // Hold the shared cash drawer lock before posting ledger entries, orders, or returns.
    public static function bills(int $customer): Builder
    {
        return DB::table('pos_khata_bills as b')
            ->join('pos_khata_entries as e', 'e.id', '=', 'b.entry_id')
            ->where('b.customer_id', $customer)
            ->select('b.*', 'e.reference')
            ->selectRaw('b.amount_minor + COALESCE((SELECT SUM(delta_minor) FROM pos_khata_allocations WHERE bill_id = b.id), 0) AS outstanding_minor');
    }

    public static function entry(int $customer, User $actor, string $kind, int $amount, array $extra = []): int
    {
        return DB::table('pos_khata_entries')->insertGetId($extra + [
            'customer_id' => $customer, 'user_id' => $actor->id, 'kind' => $kind,
            'amount_minor' => $amount, 'created_at' => now(),
        ]);
    }

    public static function bill(int $customer, int $entry, int $amount, ?string $due, ?int $order = null): void
    {
        DB::table('pos_khata_bills')->insert([
            'customer_id' => $customer, 'entry_id' => $entry, 'amount_minor' => $amount,
            'due_date' => $due, 'order_id' => $order, 'created_at' => now(),
        ]);
    }

    public static function sale(PosOrder $order, User $actor, int $amount, ?string $due): void
    {
        $id = self::entry($order->customer_id, $actor, 'sale', $amount, [
            'reference' => trim($order->business_date.' '.$order->reference),
        ]);
        self::bill($order->customer_id, $id, $amount, $due, $order->id);
    }

    public static function refundSplit(PosOrder $order, int $amount): array
    {
        $bill = $order->customer_id ? self::bills($order->customer_id)->where('b.order_id', $order->id)->first() : null;
        $credit = min($amount, (int) ($bill->outstanding_minor ?? 0));
        return ['cash_refund_minor' => $amount - $credit, 'credit_reduction_minor' => $credit, 'bill' => $bill];
    }

    public static function applyReturn(object $bill, User $actor, int $refund, int $amount): void
    {
        $id = self::entry((int) $bill->customer_id, $actor, 'return', -$amount, [
            'reference' => 'Return RF-'.str_pad((string) $refund, 3, '0', STR_PAD_LEFT).' · '.$bill->reference,
            'refund_id' => $refund,
        ]);
        self::allocate($id, (int) $bill->id, -$amount);
    }

    public static function collect(int $id, int $customer, int $amount): void
    {
        foreach (DB::query()->fromSub(self::bills($customer), 'balances')->where('outstanding_minor', '>', 0)
            ->lazyById(100, 'id') as $bill) {
            $delta = min($amount, (int) $bill->outstanding_minor);
            self::allocate($id, (int) $bill->id, -$delta);
            $amount -= $delta;
            if ($amount === 0) {
                return;
            }
        }

        throw ValidationException::withMessages(['amount_minor' => 'The payment exceeds this customer’s outstanding balance.']);
    }

    public static function reversal(int $customer, object $entry): array
    {
        if ($entry->kind === 'opening') {
            $bill = self::bills($customer)->where('e.id', $entry->id)->first();
            if (! $bill || (int) $bill->outstanding_minor !== (int) $entry->amount_minor) {
                throw ValidationException::withMessages(['entry_id' => 'Reverse any payments applied to this opening balance first.']);
            }
            return [(int) $bill->id => -(int) $entry->amount_minor];
        }

        $restored = [];
        foreach (DB::table('pos_khata_allocations')->where('entry_id', $entry->id)->get() as $allocation) {
            $bill = self::bills($customer)->where('b.id', $allocation->bill_id)->first();
            $delta = -(int) $allocation->delta_minor;
            if ($bill->order_id) {
                $order = PosOrder::query()->findOrFail($bill->order_id);
                $net = $order->total_minor - (int) DB::table('pos_refunds')->where('order_id', $order->id)->sum('total_minor');
                if ((int) $bill->outstanding_minor + $delta > $net) {
                    throw ValidationException::withMessages(['entry_id' => 'A later return already refunded part of this payment. Reversing it would reopen more than the remaining bill.']);
                }
            }
            $restored[(int) $bill->id] = $delta;
        }
        return $restored;
    }

    public static function allocate(int $entry, int $bill, int $delta): void
    {
        DB::table('pos_khata_allocations')->insert(['entry_id' => $entry, 'bill_id' => $bill, 'delta_minor' => $delta]);
    }
}
