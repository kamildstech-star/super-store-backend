<?php

namespace App\Services;

use App\Models\PosProduct;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

final class PosOnlineStock
{
    /**
     * Internal foundation only. The future COD checkout must own the request UUID
     * and persist the order plus this hold in a single outer database transaction.
     *
     * @param array<int, int> $quantities Product IDs mapped to thousandths of a unit.
     */
    public static function reserve(string $id, array $quantities): void
    {
        self::validateId($id);
        if (count($quantities) < 1 || count($quantities) > 100) {
            self::invalid('Select between 1 and 100 products.');
        }
        foreach ($quantities as $productId => $quantity) {
            if (! is_int($productId) || $productId < 1 || ! is_int($quantity) || $quantity < 1000 || $quantity > 99000 || $quantity % 1000 !== 0) {
                self::invalid('Only whole sellable packs or pieces can be reserved.');
            }
        }
        ksort($quantities, SORT_NUMERIC);
        $encoded = json_encode($quantities, JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($id, $quantities, $encoded): void {
            $now = now();
            // Do not overwrite payload or release state on retry. The insert/upsert
            // owns the unique key before any product lock is acquired.
            DB::table('pos_online_stock_holds')->upsert([
                ['id' => strtolower($id), 'quantities' => '{}', 'created_at' => $now, 'updated_at' => $now],
            ], ['id'], ['id']);
            $hold = self::lockHold($id);
            $existing = json_decode($hold->quantities, true, flags: JSON_THROW_ON_ERROR);
            ksort($existing, SORT_NUMERIC);
            if ($hold->released_at !== null || ($existing && $existing !== $quantities)) {
                self::invalid('This stock reservation cannot be reused.');
            }
            if ($existing) {
                return;
            }

            $products = self::lockProducts($quantities);
            foreach ($quantities as $productId => $quantity) {
                $product = $products->get($productId);
                if (! $product || ! $product->isOnlineSellableUnit()) {
                    self::invalid('A product is no longer available online.');
                }
                if ($quantity > $product->sellableStockMilli()) {
                    self::invalid("Insufficient sellable stock for {$product->name}.");
                }
                $product->forceFill(['reserved_milli' => $product->reserved_milli + $quantity])->save();
            }
            DB::table('pos_online_stock_holds')->where('id', strtolower($id))
                ->update(['quantities' => $encoded, 'updated_at' => $now]);
        }, 3);
    }

    // Cancellation/expiry calls this inside the order transaction.
    public static function release(string $id): void
    {
        self::validateId($id);
        DB::transaction(function () use ($id): void {
            $hold = self::lockHold($id);
            if (! $hold || $hold->released_at !== null) {
                return;
            }
            $quantities = json_decode($hold->quantities, true, flags: JSON_THROW_ON_ERROR);
            $products = self::lockProducts($quantities);
            foreach ($quantities as $productId => $quantity) {
                $product = $products->get($productId);
                if (! $product || $product->reserved_milli < $quantity) {
                    throw new LogicException('Online stock reservation does not match the product balance.');
                }
                $product->forceFill(['reserved_milli' => $product->reserved_milli - $quantity])->save();
            }
            DB::table('pos_online_stock_holds')->where('id', strtolower($id))
                ->update(['released_at' => now(), 'updated_at' => now()]);
        }, 3);
    }

    // Caller owns the order lock and transaction; all paths lock hold before products.
    public static function requireActive(string $id, array $lines): array
    {
        $hold = self::lockHold($id);
        $expected = [];
        foreach ($lines as $line) {
            $expected[(int) $line['product_id']] = (int) $line['quantity'] * 1000;
        }
        $reserved = $hold ? json_decode($hold->quantities, true, flags: JSON_THROW_ON_ERROR) : [];
        ksort($expected, SORT_NUMERIC);
        ksort($reserved, SORT_NUMERIC);
        if (! $hold || $hold->released_at !== null || $hold->consumed_at !== null || ! $reserved || $reserved !== $expected) {
            self::invalid('This order does not have a matching active stock reservation.');
        }

        return $reserved;
    }

    public static function consume(string $id, array $lines, User $actor): void
    {
        $reserved = self::requireActive($id, $lines);
        $products = self::lockProducts($reserved);
        foreach ($reserved as $productId => $quantity) {
            $product = $products->get($productId);
            if (! $product || $product->stock_milli < $product->reserved_milli || $product->reserved_milli < $quantity) {
                self::invalid('Reserved stock is inconsistent. No items were dispatched.');
            }
            // Updating this field without saving lets move() validate and persist both
            // balances together, along with the original inventory cost allocation.
            $product->reserved_milli -= $quantity;
            PosInventory::move($product, $actor, 'online_dispatch', -$quantity, 'Online order dispatched', ['store_order_id' => $id]);
        }
        DB::table('pos_online_stock_holds')->where('id', $id)->update([
            'released_at' => now(), 'consumed_at' => now(), 'updated_at' => now(),
        ]);
    }

    private static function lockHold(string $id): ?object
    {
        return DB::table('pos_online_stock_holds')->where('id', strtolower($id))->lockForUpdate()->first();
    }

    private static function lockProducts(array $quantities): Collection
    {
        return PosProduct::query()->with('unit')->whereIn('id', array_keys($quantities))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    private static function validateId(string $id): void
    {
        if (! Str::isUuid($id)) {
            self::invalid('Invalid stock reservation reference.');
        }
    }

    private static function invalid(string $message): never
    {
        throw ValidationException::withMessages(['stock' => $message]);
    }
}
