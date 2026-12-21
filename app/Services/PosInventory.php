<?php

namespace App\Services;

use App\Models\PosProduct;
use App\Models\PosStockMovement;
use App\Models\User;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

final class PosInventory
{
    public const MAX_VALUE_MINOR = 9000000000000000;

    // Allocate exactly from a known pool; the remaining inventory retains the rounding residual.
    public static function share(int $value, int $part, int $whole): int
    {
        if ($part === $whole) {
            return $value;
        }

        return BigInteger::of($value)->multipliedBy($part)->dividedBy($whole, RoundingMode::HalfUp)->toInt();
    }

    public static function checkPrecision(PosProduct $product, int $quantity): void
    {
        if ($quantity % (10 ** (3 - $product->unit->quantity_precision)) !== 0) {
            throw ValidationException::withMessages(['quantity' => "Check the unit precision for {$product->name}."]);
        }
    }

    // The caller must hold the product row lock and an open transaction.
    public static function move(PosProduct $product, User $actor, string $type, int $delta, string $reason, array $links = [], ?int $incomingCost = null): PosStockMovement
    {
        self::checkPrecision($product, $delta);
        $balance = $product->stock_milli + $delta;
        if ($balance < 0) {
            throw ValidationException::withMessages(['quantity' => "Insufficient stock for {$product->name}."]);
        }
        if ($delta < 0 && $balance < (int) $product->reserved_milli) {
            throw ValidationException::withMessages(['quantity' => "Some stock for {$product->name} is reserved for online orders."]);
        }
        $oldQuantity = $product->stock_milli;
        $oldValue = $oldQuantity === 0 ? 0 : $product->stock_value_minor;
        if ($delta > 0) {
            $cost = $incomingCost;
            $value = $oldValue === null || $cost === null ? null : $oldValue + $cost;
        } else {
            $cost = $oldValue === null ? null : self::share($oldValue, -$delta, $oldQuantity);
            $value = $balance === 0 ? 0 : ($cost === null ? null : $oldValue - $cost);
        }
        if ($value !== null && $value > self::MAX_VALUE_MINOR) {
            throw ValidationException::withMessages(['cost' => 'The total inventory value exceeds the supported amount.']);
        }

        $revision = $product->cost_revision + 1;
        $product->forceFill(['stock_milli' => $balance, 'stock_value_minor' => $value, 'cost_revision' => $revision])->save();

        return PosStockMovement::create([
            'product_id' => $product->id, 'user_id' => $actor->id, 'actor' => $actor->name,
            'type' => $type, 'delta_milli' => $delta, 'balance_milli' => $balance, 'reason' => $reason,
            'cost_minor' => $cost, 'stock_value_after_minor' => $value, 'cost_revision_after' => $revision,
        ] + $links);
    }

    // Undo only the most recent stock event for this product and preserve the original valuation.
    // A mixed weighted-average pool cannot subtract the original invoice cost after later movements.
    // The caller holds the product lock and an open transaction.
    public static function reversePurchase(PosProduct $product, PosStockMovement $original, User $actor, string $reason): void
    {
        $remaining = $product->stock_milli - $original->delta_milli;
        if ($remaining < 0 || $remaining < (int) $product->reserved_milli) {
            throw ValidationException::withMessages(['lines' => "Not enough unreserved stock to reverse {$product->name}."]);
        }
        if ($original->cost_revision_after === null || (int) $product->cost_revision !== $original->cost_revision_after
            || $original->cost_minor === null || $original->balance_milli !== $product->stock_milli
            || $original->stock_value_after_minor !== $product->stock_value_minor) {
            throw ValidationException::withMessages(['lines' => "Stock or its valuation changed after this receipt for {$product->name}. Reversal cannot safely change its cost."]);
        }
        self::checkPrecision($product, -$original->delta_milli);
        $value = $remaining === 0 ? 0 : ($product->stock_value_minor === null ? null : $product->stock_value_minor - $original->cost_minor);
        if ($value !== null && $value < 0) {
            throw ValidationException::withMessages(['lines' => "The original stock value cannot be restored for {$product->name}."]);
        }
        $revision = $product->cost_revision + 1;
        $product->forceFill(['stock_milli' => $remaining, 'stock_value_minor' => $value, 'cost_revision' => $revision])->save();

        PosStockMovement::create([
            'product_id' => $product->id, 'user_id' => $actor->id, 'actor' => $actor->name,
            'type' => 'receipt_reversal', 'delta_milli' => -$original->delta_milli,
            'balance_milli' => $remaining, 'reason' => $reason,
            'supplier_id' => $original->supplier_id, 'supplier_name' => $original->supplier_name,
            'purchase_receipt_id' => $original->purchase_receipt_id,
            'cost_minor' => $original->cost_minor, 'stock_value_after_minor' => $value,
            'cost_revision_after' => $revision,
        ]);
    }

    // Establish a verified value for the existing counted quantity without changing stock or cash.
    public static function initializeValue(PosProduct $product, User $actor, int $value, string $reason, string $requestId): PosStockMovement
    {
        $revision = $product->cost_revision + 1;
        $product->forceFill(['stock_value_minor' => $value, 'cost_revision' => $revision])->save();

        return PosStockMovement::create([
            'product_id' => $product->id, 'user_id' => $actor->id, 'actor' => $actor->name,
            'type' => 'valuation', 'delta_milli' => 0, 'balance_milli' => $product->stock_milli, 'reason' => $reason,
            'request_id' => $requestId, 'cost_minor' => $value, 'stock_value_after_minor' => $value,
            'cost_revision_after' => $revision,
        ]);
    }
}
