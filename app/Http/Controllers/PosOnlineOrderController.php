<?php

namespace App\Http\Controllers;

use App\Services\StorefrontFulfillment;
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
            'status' => ['nullable', Rule::in(array_keys(StorefrontFulfillment::NEXT))],
            'reference' => ['nullable', 'regex:/\A[a-f0-9-]{1,36}\z/i'],
            'page' => ['nullable', 'integer', 'between:1,10000'],
        ]);
        $query = DB::table('store_orders')->select(['id', 'status', 'created_at', 'expires_at', 'total_minor']);
        $at = now();
        $status = $filters['status'] ?? null;
        if ($status === 'pending') {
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
            'status' => ['required', Rule::in(['confirmed', 'packed', 'dispatched', 'delivered', 'cancelled'])],
            'courier' => ['prohibited_unless:status,dispatched', 'nullable', 'string', 'max:120'],
            'tracking_reference' => ['prohibited_unless:status,dispatched', 'nullable', 'string', 'max:120'],
            'reason' => ['required_if:status,cancelled', 'prohibited_unless:status,cancelled', 'nullable', 'string', 'max:240'],
        ]);
        StorefrontFulfillment::transition($order, $data, $request->user());

        return $this->respond($order);
    }

    private function respond(string $order): JsonResponse
    {
        return response()->json(['order' => StorefrontFulfillment::detail(StorefrontFulfillment::order($order))])
            ->header('Cache-Control', 'private, no-store');
    }
}
