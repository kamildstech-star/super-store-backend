<?php

namespace App\Http\Controllers;

use App\Services\StorefrontFulfillment;
use App\Services\StorefrontResolution;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class PosOnlineOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in([...array_keys(StorefrontFulfillment::NEXT), 'collection_missing'])],
            'reference' => ['nullable', 'regex:/\A[a-f0-9-]{1,36}\z/i'],
            'page' => ['nullable', 'integer', 'between:1,10000'],
        ]);
        $query = DB::table('store_orders')->select(['id', 'status', 'created_at', 'expires_at', 'total_minor']);
        $collection = DB::table('store_order_resolutions')->selectRaw('1')
            ->whereColumn('store_order_resolutions.store_order_id', 'store_orders.id')
            ->where('kind', 'collection');
        $query->selectRaw('exists ('.$collection->toSql().') as collection_recorded', $collection->getBindings());
        $at = now();
        $status = $filters['status'] ?? null;
        if ($status === 'collection_missing') {
            $query->where('status', 'delivered')->whereNotExists($collection);
        } elseif ($status === 'pending') {
            $query->where('status', 'pending')->where('expires_at', '>', $at);
        } elseif ($status === 'expired') {
            $query->where(fn ($q) => $q->where('status', 'expired')
                ->orWhere(fn ($pending) => $pending->where('status', 'pending')->where('expires_at', '<=', $at)));
        } elseif ($status) {
            $query->where('status', $status);
        }
        if (! empty($filters['reference'])) {
            $query->where('id', 'like', strtolower($filters['reference']).'%');
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(25);
        $page->through(fn (object $order): array => [
            'reference' => $order->id,
            'status' => StorefrontFulfillment::status($order),
            'total_minor' => (int) $order->total_minor,
            'collection_missing' => $order->status === 'delivered' && ! (bool) $order->collection_recorded,
            'created_at' => Carbon::parse($order->created_at)->toIso8601String(),
        ]);

        return response()->json($page)->header('Cache-Control', 'private, no-store');
    }

    public function show(string $order): JsonResponse
    {
        return $this->respond($order);
    }

    public function update(Request $request, string $order): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['confirmed', 'packed', 'dispatched', 'delivered', 'cancelled', 'failed_delivery'])],
            'tracking_verified' => ['prohibited_unless:status,dispatched', 'sometimes', 'boolean'],
            'courier' => ['prohibited_unless:status,dispatched', 'nullable', 'string', 'max:120'],
            'tracking_reference' => ['prohibited_unless:status,dispatched', 'nullable', 'string', 'max:120'],
            'reason' => ['required_if:status,cancelled,failed_delivery', 'prohibited_unless:status,cancelled,failed_delivery', 'nullable', 'string', 'max:240'],
        ]);
        if (! empty($data['tracking_verified']) && (! isset($data['tracking_reference']) ||
            ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._\/-]{0,79}\z/', $data['tracking_reference']))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['tracking_reference' => 'Enter the verified carrier tracking code, not a URL or note.']);
        }
        StorefrontFulfillment::transition($order, $data, $request->user());

        return $this->respond($order);
    }

    public function resolve(Request $request, string $order, string $kind): JsonResponse
    {
        $amount = ['required', 'integer', 'between:0,9000000000000000'];
        $reference = ['required', 'regex:/\A[a-z0-9][a-z0-9._\/-]{0,63}\z/i'];
        $rules = match ($kind) {
            'return' => [
                'reference' => $reference,
                'lines' => ['required', 'array', 'list', 'min:1', 'max:100'],
                'lines.*' => ['required', 'array:product_id,received,restock'],
                'lines.*.product_id' => ['required', 'integer', 'min:1', 'distinct'],
                'lines.*.received' => ['required', 'integer', 'between:1,99'],
                'lines.*.restock' => ['required', 'integer', 'between:0,99'],
            ],
            'collection' => ['collected_minor' => $amount],
            'refund' => ['reference' => $reference, 'refund_minor' => ['required', 'integer', 'between:1,9000000000000000'],
                'note' => ['required', 'string', 'max:240']],
            'settlement' => ['reference' => $reference, 'cash_minor' => $amount, 'fee_minor' => $amount, 'tax_minor' => $amount],
        };
        $data = $request->validate($rules + ['note' => ['nullable', 'string', 'max:240']]);
        StorefrontResolution::record($order, $kind, $data, $request->user());

        return $this->respond($order);
    }

    private function respond(string $order): JsonResponse
    {
        return response()->json(['order' => DB::transaction(fn () => StorefrontFulfillment::detail(StorefrontFulfillment::order($order)))])
            ->header('Cache-Control', 'private, no-store');
    }
}
