<?php

namespace App\Http\Controllers;

use App\Models\PosProduct;
use App\Services\PosOnlineStock;
use App\Services\StoreCustomerSession;
use App\Services\StorefrontAddress;
use App\Services\StorefrontDelivery;
use App\Services\StorefrontOrders;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StorefrontCheckoutController extends Controller
{
    public function quote(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $data = $request->validate([
            'delivery_address' => ['sometimes', 'required', 'array:recipient,phone,address_line,zone_id', 'prohibits:address_revision'],
            ...StorefrontAddress::rules('delivery_address'),
            'save_as_default' => ['exclude_without:delivery_address', 'boolean'],
            'address_revision' => ['sometimes', 'required', 'regex:/\A[a-f0-9]{64}\z/'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'items.*' => ['required', 'array:product_id,quantity,expected_price_minor'],
            'items.*.product_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'between:1,99'],
            'items.*.expected_price_minor' => ['nullable', 'integer', 'between:0,99999999'],
        ]);
        $items = array_map(fn ($i) => [
            'product_id' => (int) $i['product_id'], 'quantity' => (int) $i['quantity'],
            'expected_price_minor' => isset($i['expected_price_minor']) ? (int) $i['expected_price_minor'] : null,
        ], $data['items']);
        usort($items, fn ($a, $b) => $a['product_id'] <=> $b['product_id']);
        if (isset($data['address_revision']) && ! hash_equals(
            StoreCustomerSession::addressRevision(StoreCustomerSession::profile($customer)['address']) ?? '',
            $data['address_revision']
        )) {
            abort(409, 'Your saved address was changed in another session. Review and save the intended address again.');
        }
        $orderAddress = $data['delivery_address'] ?? null;
        $saveAsDefault = (bool) ($data['save_as_default'] ?? false);
        $quote = $this->snapshot($customer, $items, false, $orderAddress);
        $token = null;
        if ($quote['ready']) {
            $token = Crypt::encryptString(json_encode([
                'purpose' => $orderAddress === null ? 'storefront-checkout-v2' : 'storefront-checkout-v3',
                'customer' => (int) $customer->id,
                'expires' => now()->addMinutes(10)->timestamp, 'items' => $items, 'digest' => $this->digest($quote),
                ...($orderAddress === null ? [] : [
                    'delivery_address' => $orderAddress,
                    'save_as_default' => $saveAsDefault,
                    'default_revision' => $saveAsDefault
                        ? StoreCustomerSession::addressRevision(StoreCustomerSession::profile($customer)['address'])
                        : null,
                ]),
            ], JSON_THROW_ON_ERROR));
        }

        return response()->json($quote + ['quote_token' => $token, 'address_mode' => $orderAddress === null ? 'saved' : 'order']);
    }

    public function place(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $data = $request->validate([
            'attempt_id' => ['required', 'uuid'],
            'quote_token' => ['required', 'string', 'max:24000'],
        ]);
        $attempt = strtolower($data['attempt_id']);
        $requestHash = hash('sha256', $data['quote_token']);

        return DB::transaction(function () use ($customer, $data, $attempt, $requestHash): JsonResponse {
            // Same account + key serializes placement; a matching committed retry is
            // resolved before checking prices, publication or quote expiration.
            $locked = DB::table('store_customers')->where('id', $customer->id)->lockForUpdate()->first();
            abort_unless($locked, 401);
            $existing = $this->owned($customer)->where('attempt_id', $attempt)->first();
            if ($existing) {
                abort_unless(hash_equals($existing->request_hash, $requestHash), 409, 'This checkout attempt already has different terms.');
                StorefrontOrders::expire($existing->id);

                return response()->json([
                    'order' => StorefrontOrders::project($this->owned($customer)->where('id', $existing->id)->first()),
                    'customer' => StoreCustomerSession::profile($locked),
                ]);
            }
            try {
                $signed = json_decode(Crypt::decryptString($data['quote_token']), true, flags: JSON_THROW_ON_ERROR);
            } catch (DecryptException|\JsonException) {
                $this->stale();
            }
            $orderScoped = ($signed['purpose'] ?? null) === 'storefront-checkout-v3';
            if ((! $orderScoped && ($signed['purpose'] ?? null) !== 'storefront-checkout-v2') ||
                ($signed['customer'] ?? null) !== (int) $customer->id ||
                ($signed['expires'] ?? 0) <= now()->timestamp) {
                $this->stale();
            }

            $saveAsDefault = $orderScoped && ($signed['save_as_default'] ?? false) === true;
            if ($saveAsDefault && $signed['default_revision'] !== StoreCustomerSession::addressRevision(StoreCustomerSession::profile($locked)['address'])) {
                abort(409, 'Your default address changed in another session. Review the delivery address again.');
            }
            $quote = $this->snapshot($locked, $signed['items'], true, $orderScoped ? $signed['delivery_address'] : null);
            if (! $quote['ready'] || ! hash_equals($signed['digest'], $this->digest($quote))) {
                $this->stale();
            }
            $id = (string) Str::uuid();
            $holds = [];
            foreach ($quote['lines'] as $line) {
                $holds[$line['product_id']] = $line['quantity'] * 1000;
            }
            PosOnlineStock::reserve($id, $holds);
            DB::table('store_orders')->insert([
                'id' => $id, 'customer_id' => $customer->id, 'attempt_id' => $attempt, 'request_hash' => $requestHash,
                'status' => 'pending', 'address' => json_encode($quote['address'], JSON_THROW_ON_ERROR),
                'lines' => json_encode($quote['lines'], JSON_THROW_ON_ERROR), 'subtotal_minor' => $quote['subtotal_minor'],
                'delivery_fee_minor' => $quote['delivery_fee_minor'], 'total_minor' => $quote['total_minor'],
                'expires_at' => now()->addMinutes(config('storefront.hold_minutes')), 'created_at' => now(), 'updated_at' => now(),
            ]);

            if ($saveAsDefault) {
                // This write is part of the same transaction and is never replayed on an order retry.
                $locked->address = json_encode($quote['address'], JSON_THROW_ON_ERROR);
                DB::table('store_customers')->where('id', $customer->id)->update(['address' => $locked->address, 'updated_at' => now()]);
            }

            return response()->json([
                'order' => StorefrontOrders::project($this->owned($customer)->where('id', $id)->first()),
                'customer' => StoreCustomerSession::profile($locked),
            ], 201);
        }, 3);
    }

    public function index(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000']]);
        $page = $this->owned($customer)->orderByDesc('created_at')->orderByDesc('id')
            ->simplePaginate(20, page: (int) ($data['page'] ?? 1));

        return response()->json(['orders' => array_map(fn ($order) => $this->projectCurrent($order), $page->items()), 'has_more' => $page->hasMorePages()]);
    }

    public function recover(Request $request, string $attempt): JsonResponse
    {
        $customer = $this->customer($request);
        $order = $this->owned($customer)->where('attempt_id', strtolower($attempt))->first();

        return response()->json(['order' => $order ? $this->projectCurrent($order) : null]);
    }

    public function show(Request $request, string $order): JsonResponse
    {
        $customer = $this->customer($request);
        $record = $this->owned($customer)->where('id', strtolower($order))->first();
        abort_unless($record, 404);

        $dispatch = DB::table('store_order_events')->where('store_order_id', $record->id)
            ->where('status', 'dispatched')->first(['created_at', 'tracking_reference', 'tracking_verified']);
        $refunded = DB::table('store_order_resolutions')->where('store_order_id', $record->id)
            ->where('kind', 'refund')->pluck('payload')
            ->sum(fn (string $payload): int => (int) json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['refund_minor']);

        return response()->json(['order' => $this->projectCurrent($record) + [
            'shipment' => $dispatch ? [
                'handed_over_at' => \Illuminate\Support\Carbon::parse($dispatch->created_at)->toIso8601String(),
                'tracking_reference' => $dispatch->tracking_verified ? $dispatch->tracking_reference : null,
            ] : null,
            'refunded_minor' => (int) $refunded,
        ]])->header('Cache-Control', 'private, no-store');
    }

    private function snapshot(object $customer, array $items, bool $lock, ?array $orderAddress = null): array
    {
        StorefrontDelivery::requireAccepting($lock);
        $address = $orderAddress ?? StoreCustomerSession::profile($customer)['address'];
        $zone = StorefrontDelivery::activeZone((int) ($address['zone_id'] ?? 0), $lock);
        if (! $address || ! $zone) {
            if ($lock) {
                $this->stale();
            }
            throw ValidationException::withMessages(['address' => 'Select an available delivery area before reviewing your order.']);
        }
        // Snapshot canonical terms and normalize MySQL JSON key order before signing.
        $address = array_replace($address, StorefrontDelivery::addressTerms($zone));
        ksort($address);
        $query = PosProduct::query()->with('unit')->whereIn('id', array_column($items, 'product_id'))->orderBy('id');
        $products = ($lock ? $query->lockForUpdate() : $query)->get()->keyBy('id');
        $lines = $issues = $changes = [];
        foreach ($items as $item) {
            $id = $item['product_id'];
            $qty = $item['quantity'];
            $p = $products->get($id);
            if (! $p || ! $p->isOnlineSellableUnit()) {
                $issues[] = ['product_id' => $id, 'reason' => 'unavailable'];
                continue;
            }
            if ($p->sellableStockMilli() < $qty * 1000) {
                $issues[] = ['product_id' => $id, 'name' => $p->name, 'reason' => 'insufficient_stock'];
                continue;
            }
            if ($item['expected_price_minor'] !== null && $item['expected_price_minor'] !== $p->price_minor) {
                $changes[] = ['product_id' => $id, 'name' => $p->name, 'old_minor' => $item['expected_price_minor'], 'new_minor' => $p->price_minor];
            }
            $lines[] = ['product_id' => $id, 'name' => $p->name, 'quantity' => $qty,
                'unit_price_minor' => $p->price_minor, 'line_total_minor' => $qty * $p->price_minor];
        }
        $subtotal = array_sum(array_column($lines, 'line_total_minor'));
        $fee = $lines ? (int) $zone->fee_minor : 0;

        return ['lines' => $lines, 'issues' => $issues, 'changes' => $changes, 'ready' => ! $issues && (bool) $lines,
            'address' => $address, 'subtotal_minor' => $subtotal, 'delivery_fee_minor' => $fee, 'total_minor' => $subtotal + $fee];
    }

    private function digest(array $quote): string
    {
        return hash('sha256', json_encode([$quote['lines'], $quote['address'], $quote['delivery_fee_minor'], $quote['total_minor']], JSON_THROW_ON_ERROR));
    }

    private function projectCurrent(object $order): array
    {
        if ($order->status === 'pending' && $order->expires_at <= now()->toDateTimeString()) {
            // Reads stay read-only; the scheduler releases the corresponding hold.
            $order->status = 'expired';
        }

        return StorefrontOrders::project($order);
    }

    private function owned(object $customer)
    {
        return DB::table('store_orders')->where('customer_id', $customer->id);
    }

    private function customer(Request $request): object
    {
        $customer = StoreCustomerSession::customer($request);
        abort_unless($customer, 401);

        return $customer;
    }

    private function stale(): never
    {
        abort(409, 'Checkout details changed or the quote expired. Review an updated total before placing your order.');
    }
}
