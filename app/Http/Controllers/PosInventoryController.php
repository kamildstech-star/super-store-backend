<?php

namespace App\Http\Controllers;

use App\Models\PosProduct;
use App\Models\PosStockMovement;
use App\Models\PosSupplier;
use App\Services\PosInventory;
use App\Services\PosListing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PosInventoryController extends Controller
{
    // Match sellableStockMilli(); guard the subtraction for unsigned MySQL columns.
    private const AVAILABLE_SQL = 'CASE WHEN stock_milli > reserved_milli THEN stock_milli - reserved_milli ELSE 0 END';

    public function alerts(): JsonResponse
    {
        // Include zero stock even when the reorder threshold is zero.
        $available = self::AVAILABLE_SQL;
        $counts = PosProduct::query()->where('is_active', true)
            ->whereRaw("($available) <= low_stock_milli")
            ->selectRaw("COUNT(*) AS alert_count, SUM(CASE WHEN ($available) = 0 THEN 1 ELSE 0 END) AS out_of_stock_count")
            ->first();

        return response()->json([
            'alert_count' => (int) $counts->alert_count,
            'out_of_stock_count' => (int) $counts->out_of_stock_count,
        ])->header('Cache-Control', 'no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $filters = PosListing::filters($request);
        $request->validate(['low_stock' => ['sometimes', 'boolean'], 'status' => ['sometimes', 'in:active,archived']]);
        $available = self::AVAILABLE_SQL;
        $products = PosProduct::with('unit:id,code,quantity_precision')
            ->select(['id', 'sku', 'name', 'internal_code', 'barcode', 'unit_id', 'supplier_id', 'stock_milli', 'reserved_milli', 'low_stock_milli', 'stock_value_minor', 'cost_revision', 'is_active'])
            ->selectRaw("($available) AS available_milli")
            ->withCasts(['available_milli' => 'integer'])
            ->orderBy('name')->orderBy('id');
        if (($term = $filters['q'] ?? '') !== '') {
            $products->where(fn ($query) => PosListing::whereContains($query, ['name', 'sku', 'internal_code', 'barcode'], $term));
        }
        if ($request->filled('status')) {
            $products->where('is_active', $request->input('status') === 'active');
        }
        if ($request->boolean('low_stock')) {
            $products->whereRaw("($available) <= low_stock_milli");
        }

        return PosListing::response($products, $filters)->header('Cache-Control', 'no-store');
    }

    public function movements(Request $request, int $product): JsonResponse
    {
        PosProduct::findOrFail($product);

        return PosListing::response(PosStockMovement::with('order:id,business_date,daily_number')->where('product_id', $product)->orderByDesc('id'), PosListing::filters($request));
    }

    public function record(Request $request, int $product): JsonResponse
    {
        $body = $request->validate([
            'request_id' => ['required', 'uuid'],
            'type' => ['required', 'in:opening,receipt,adjustment,damage'],
            'quantity' => ['required', 'numeric', 'decimal:0,3', 'between:-1000000,1000000'],
            'supplier_id' => ['nullable', 'integer', 'required_if:type,receipt', 'prohibited_unless:type,receipt', 'exists:pos_suppliers,id'],
            'reason' => ['required', 'string', 'max:240'],
        ]);
        $delta = (int) round($body['quantity'] * 1000);
        $type = $body['type'];
        if ($delta === 0 || ($type !== 'adjustment' && $delta < 0)) {
            throw ValidationException::withMessages(['quantity' => $type === 'adjustment' ? 'Enter a nonzero adjustment.' : 'Enter a positive quantity.']);
        }

        $delta = $type === 'damage' ? -$delta : $delta;
        $supplierId = isset($body['supplier_id']) ? (int) $body['supplier_id'] : null;

        return DB::transaction(function () use ($request, $product, $body, $type, $delta, $supplierId) {
            $item = PosProduct::lockForUpdate()->findOrFail($product);
            $existing = PosStockMovement::where('product_id', $product)->where('request_id', $body['request_id'])->first();
            if ($existing) {
                abort_unless($existing->user_id === $request->user()->id
                    && $existing->type === $type
                    && $existing->delta_milli === $delta
                    && $existing->supplier_id === $supplierId
                    && $existing->reason === $body['reason'],
                    409, 'This request reference was used for different stock data. Check movement history before making another entry.');

                return response()->json($existing);
            }
            if (!$item->is_active && !($type === 'damage' || ($type === 'adjustment' && $delta < 0))) {
                throw ValidationException::withMessages(['type' => 'Archived products only allow stock reductions. Reactivate the product before adding stock.']);
            }
            if ($type === 'opening' && PosStockMovement::where('product_id', $product)->exists()) {
                throw ValidationException::withMessages(['type' => 'Opening stock is only for the first movement. Use an adjustment instead.']);
            }
            $supplier = $supplierId !== null ? PosSupplier::findOrFail($supplierId) : null;
            $movement = PosInventory::move($item, $request->user(), $type, $delta, $body['reason'], [
                'request_id' => $body['request_id'], 'supplier_id' => $supplier?->id, 'supplier_name' => $supplier?->name,
            ]);

            return response()->json($movement, 201);
        }, 3);
    }

    public function initializeCost(Request $request, int $product): JsonResponse
    {
        $body = $request->validate([
            'request_id' => ['required', 'uuid'],
            'expected_revision' => ['required', 'integer', 'between:0,9000000000000000'],
            'total_minor' => ['required', 'integer', 'between:0,'.PosInventory::MAX_VALUE_MINOR],
            'evidence' => ['required', 'string', 'max:240'],
            'verified' => ['accepted'],
        ]);

        return DB::transaction(function () use ($request, $product, $body) {
            $item = PosProduct::query()->lockForUpdate()->findOrFail($product);
            $actor = $request->user();
            $value = (int) $body['total_minor'];
            $revision = (int) $body['expected_revision'];
            $existing = PosStockMovement::where('product_id', $product)->where('request_id', $body['request_id'])->first();
            if ($existing) {
                abort_unless($existing->user_id === $actor->id && $existing->type === 'valuation'
                    && $existing->cost_minor === $value && $existing->reason === $body['evidence']
                    && $existing->cost_revision_after === $revision + 1, 409, 'This request reference was used for different stock data.');

                return response()->json($existing);
            }
            abort_unless($item->cost_revision === $revision, 409, 'Stock changed. Refresh Inventory and verify the current quantity and cost.');
            if ($item->stock_milli <= 0 || $item->stock_value_minor !== null) {
                throw ValidationException::withMessages(['total_minor' => 'A value can only be set for on-hand stock without a verified cost.']);
            }
            $valuation = PosInventory::initializeValue($item, $actor, $value, $body['evidence'], $body['request_id']);

            return response()->json($valuation, 201);
        }, 3);
    }

    public function threshold(Request $request, int $product): JsonResponse
    {
        $body = $request->validate(['quantity' => ['required', 'numeric', 'decimal:0,3', 'between:0,1000000']]);
        $quantity = (int) round($body['quantity'] * 1000);

        return DB::transaction(function () use ($product, $quantity) {
            $item = PosProduct::where('is_active', true)->lockForUpdate()->findOrFail($product);
            PosInventory::checkPrecision($item, $quantity);
            $item->forceFill(['low_stock_milli' => $quantity])->save();

            return response()->json(['low_stock_milli' => $quantity]);
        }, 3);
    }
}
