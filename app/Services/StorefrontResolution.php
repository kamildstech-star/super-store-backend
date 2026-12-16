<?php

namespace App\Services;

use App\Models\PosProduct;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StorefrontResolution
{
    private const LIMIT = 100;

    public static function records(string $id): array
    {
        return DB::table('store_order_resolutions')->where('store_order_id', $id)->orderBy('id')
            ->get(['id', 'kind', 'record_key', 'request_hash', 'actor', 'created_at', 'payload'])
            ->map(function (object $event): array {
                return array_replace((array) $event, [
                    'payload' => json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR),
                    'created_at' => Carbon::parse($event->created_at)->toIso8601String(),
                ]);
            })->all();
    }

    public static function summary(object $order, array $lines, array $records): array
    {
        $received = $restocked = [];
        $collected = null;
        $payout = $fees = $tax = $refunded = 0;
        foreach ($records as $event) {
            $body = $event['payload'];
            if ($event['kind'] === 'return') {
                foreach ($body['lines'] as $line) {
                    $id = $line['product_id'];
                    $received[$id] = ($received[$id] ?? 0) + $line['received'];
                    $restocked[$id] = ($restocked[$id] ?? 0) + $line['restock'];
                }
            } elseif ($event['kind'] === 'collection') {
                $collected = $body['collected_minor'];
            } elseif ($event['kind'] === 'refund') {
                $refunded += $body['refund_minor'];
            } elseif ($event['kind'] === 'settlement') {
                $payout += $body['cash_minor'];
                $fees += $body['fee_minor'];
                $tax += $body['tax_minor'];
            }
        }
        $items = [];
        if (in_array($order->status, ['failed_delivery', 'returned'], true)) {
            foreach ($lines as $line) {
                $id = $line['product_id'];
                $items[] = [
                    'product_id' => $id, 'name' => $line['name'], 'ordered' => $line['quantity'],
                    'received' => $received[$id] ?? 0, 'restocked' => $restocked[$id] ?? 0,
                    'due' => $line['quantity'] - ($received[$id] ?? 0),
                ];
            }
        }

        return [
            'returns' => $items,
            'cod' => $order->status === 'delivered' ? [
                'collected_minor' => $collected,
                'order_short_minor' => $collected === null ? null : (int) $order->total_minor - $collected,
                'refunded_minor' => $refunded, 'refund_remaining_minor' => max(0, ($collected ?? 0) - $refunded),
                'received_minor' => $payout, 'fee_minor' => $fees, 'tax_minor' => $tax,
                'due_minor' => $collected === null ? null : $collected - $payout - $fees - $tax,
            ] : null,
            'entries' => array_map(static fn (array $event): array => array_diff_key($event, array_flip(['id', 'request_hash'])), $records),
        ];
    }

    public static function record(string $reference, string $kind, array $data, User $actor): void
    {
        $key = $kind === 'collection' ? 'courier-collection' : strtolower($data['reference']);
        $payload = ['note' => $data['note'] ?? null];
        if ($kind === 'return') {
            $payload['lines'] = array_map(static fn (array $line): array => [
                'product_id' => (int) $line['product_id'], 'received' => (int) $line['received'], 'restock' => (int) $line['restock'],
            ], $data['lines']);
            usort($payload['lines'], static fn (array $a, array $b): int => $a['product_id'] <=> $b['product_id']);
        } elseif ($kind === 'collection') {
            $payload['collected_minor'] = (int) $data['collected_minor'];
        } elseif ($kind === 'refund') {
            $payload['refund_minor'] = (int) $data['refund_minor'];
        } else {
            $payload += ['cash_minor' => (int) $data['cash_minor'], 'fee_minor' => (int) $data['fee_minor'], 'tax_minor' => (int) $data['tax_minor']];
        }
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $encoded);

        DB::transaction(function () use ($reference, $kind, $key, $payload, $encoded, $hash, $actor): void {
            $order = DB::table('store_orders')->where('id', strtolower($reference))->lockForUpdate()->first();
            abort_unless($order, 404);
            $records = self::records($order->id);
            $prior = array_values(array_filter($records, static fn (array $r): bool => $r['kind'] === $kind));
            foreach ($prior as $record) {
                if ($record['record_key'] === $key) {
                    abort_unless(hash_equals($record['request_hash'], $hash), 409, 'This reference already has a different record.');
                    return;
                }
            }
            abort_if(count($prior) >= self::LIMIT, 409, 'This order has reached its entry limit. Review its history before continuing.');

            $lines = json_decode($order->lines, true, flags: JSON_THROW_ON_ERROR);
            $summary = self::summary($order, $lines, $records);
            $now = now();
            $event = [
                'store_order_id' => $order->id, 'kind' => $kind, 'record_key' => $key,
                'request_hash' => $hash, 'payload' => $encoded, 'user_id' => $actor->id, 'actor' => $actor->name,
                'created_at' => $now,
            ];
            if ($kind === 'return') {
                abort_unless($order->status === 'failed_delivery', 409, 'Only failed deliveries awaiting physical stock can be received here.');
                self::receive($order, $summary['returns'], $payload, $event, $actor);
                return;
            }

            abort_unless($summary['cod'] !== null, 409, 'COD records are only available after delivery.');
            $cod = $summary['cod'];
            if ($kind === 'collection') {
                $amount = $payload['collected_minor'];
                if ($amount > $order->total_minor) {
                    self::invalid('collected_minor', 'Collected cash cannot exceed the order total.');
                }
                if ($amount < $order->total_minor && ! $payload['note']) {
                    self::invalid('note', 'Explain why the courier collected less than the order total.');
                }
            } elseif ($kind === 'refund') {
                if ($cod['collected_minor'] === null || $payload['refund_minor'] > $cod['refund_remaining_minor']) {
                    self::invalid('refund_minor', 'Refunds must not exceed the collected COD still refundable.');
                }
            } else {
                abort_if($cod['collected_minor'] === null, 409, 'Record what the courier actually collected first.');
                $accounted = $payload['cash_minor'] + $payload['fee_minor'] + $payload['tax_minor'];
                if ($accounted < 1 || $accounted > $cod['due_minor']) {
                    self::invalid('cash_minor', 'Cash plus withheld fee and tax must be positive and cannot exceed the remaining courier balance.');
                }
            }
            DB::table('store_order_resolutions')->insert($event);
        }, 3);
    }

    private static function receive(object $order, array $remaining, array $payload, array $event, User $actor): void
    {
        $items = array_column($remaining, null, 'product_id');
        $moving = [];
        $units = 0;
        foreach ($payload['lines'] as $line) {
            $id = $line['product_id'];
            if (! isset($items[$id]) || $line['received'] > $items[$id]['due'] || $line['restock'] > $line['received']) {
                self::invalid('lines', 'Each item must belong to this order, and received/restock quantities must fit the remaining quantities.');
            }
            if ($line['restock'] < $line['received'] && ! $payload['note']) {
                self::invalid('note', 'Explain why some received items are not sellable.');
            }
            if ($line['restock'] > 0) {
                $moving[$id] = $line['restock'];
            }
            $units += $line['received'];
        }

        // All operations take the same order lock first, then product locks in ascending ID.
        $products = PosProduct::query()->with('unit')->whereIn('id', array_keys($moving))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $dispatch = DB::table('pos_stock_movements')->where('store_order_id', $order->id)->where('type', 'online_dispatch')
            ->whereIn('product_id', array_keys($moving))->get(['product_id', 'cost_minor', 'delta_milli'])->keyBy('product_id');
        $recordId = DB::table('store_order_resolutions')->insertGetId($event);
        foreach ($moving as $id => $quantity) {
            $original = $dispatch->get($id);
            if (! $products->has($id) || ! $original || (int) $original->delta_milli !== -1000 * $items[$id]['ordered']) {
                self::invalid('lines', 'The original dispatch movement is missing or does not match. No stock was returned.');
            }
            $before = $items[$id]['restocked'];
            $cost = $original->cost_minor === null ? null :
                PosInventory::share((int) $original->cost_minor, $before + $quantity, $items[$id]['ordered'])
                - PosInventory::share((int) $original->cost_minor, $before, $items[$id]['ordered']);
            PosInventory::move($products->get($id), $actor, 'online_return', $quantity * 1000,
                'Online return · '.$order->id, ['store_resolution_id' => $recordId], $cost);
        }
        if ($units === array_sum(array_column($remaining, 'due'))) {
            DB::table('store_orders')->where('id', $order->id)->update(['status' => 'returned', 'updated_at' => $event['created_at']]);
            DB::table('store_order_events')->insert([
                'store_order_id' => $order->id, 'status' => 'returned', 'user_id' => $actor->id, 'actor' => $actor->name,
                'created_at' => $event['created_at'], 'reason' => 'All dispatched items recorded as physically received.',
            ]);
        }
    }

    private static function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
