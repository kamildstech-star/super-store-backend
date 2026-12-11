<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class StorefrontOrders
{
    public static function expire(?string $id = null): int
    {
        $due = DB::table('store_orders')->where('status', 'pending')->where('expires_at', '<=', now());
        if ($id !== null) {
            $due->where('id', $id);
        }

        return $due->orderBy('expires_at')->limit(100)->pluck('id')->sum(fn (string $key): int =>
            DB::transaction(function () use ($key): int {
                $order = DB::table('store_orders')->where('id', $key)->lockForUpdate()->first();
                if (! $order || $order->status !== 'pending' || $order->expires_at > now()->toDateTimeString()) {
                    return 0;
                }
                PosOnlineStock::release($key);
                DB::table('store_orders')->where('id', $key)->update(['status' => 'expired', 'updated_at' => now()]);

                return 1;
            }, 3)
        );
    }

    public static function project(object $order): array
    {
        return [
            'reference' => $order->id, 'status' => $order->status, 'payment_method' => 'cash_on_delivery',
            'subtotal_minor' => (int) $order->subtotal_minor, 'delivery_fee_minor' => (int) $order->delivery_fee_minor,
            'total_minor' => (int) $order->total_minor,
            'address' => json_decode($order->address, true, flags: JSON_THROW_ON_ERROR),
            'lines' => json_decode($order->lines, true, flags: JSON_THROW_ON_ERROR),
            'created_at' => \Illuminate\Support\Carbon::parse($order->created_at)->toIso8601String(),
            'expires_at' => \Illuminate\Support\Carbon::parse($order->expires_at)->toIso8601String(),
        ];
    }
}
