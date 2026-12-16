<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class StorefrontFulfillment
{
    public const NEXT = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['packed', 'cancelled'],
        'packed' => ['dispatched', 'cancelled'],
        'dispatched' => ['delivered', 'failed_delivery'],
        'failed_delivery' => [],
        'returned' => [],
        'delivered' => [],
        'cancelled' => [],
        'expired' => [],
    ];

    public static function order(string $reference): object
    {
        $order = DB::table('store_orders')->where('id', strtolower($reference))->first();
        abort_unless($order, 404);

        return $order;
    }

    public static function status(object $order): string
    {
        return $order->status === 'pending' && $order->expires_at <= now()->toDateTimeString() ? 'expired' : $order->status;
    }

    public static function detail(object $order): array
    {
        $status = self::status($order);

        $project = StorefrontOrders::project($order);
        $records = StorefrontResolution::records($order->id);

        return array_replace($project, [
            'resolution' => StorefrontResolution::summary($order, $project['lines'], $records),
            'status' => $status,
            'actions' => self::NEXT[$status],
            'events' => DB::table('store_order_events')->where('store_order_id', $order->id)
                ->orderBy('id')->get(['status', 'actor', 'courier', 'tracking_reference', 'reason', 'created_at'])
                ->map(fn (object $entry): array => [
                    ...(array) $entry,
                    'created_at' => \Illuminate\Support\Carbon::parse($entry->created_at)->toIso8601String(),
                ])->all(),
        ]);
    }

    public static function transition(string $reference, array $command, User $actor): void
    {
        DB::transaction(function () use ($reference, $command, $actor): void {
            // Same lock used by expiry; check the deadline only after acquiring it.
            $order = DB::table('store_orders')->where('id', strtolower($reference))->lockForUpdate()->first();
            abort_unless($order, 404);
            $next = $command['status'];
            $previous = self::status($order);
            $metadata = [
                'courier' => $command['courier'] ?? null,
                'tracking_reference' => $command['tracking_reference'] ?? null,
                'reason' => $command['reason'] ?? null,
                'tracking_verified' => (bool) ($command['tracking_verified'] ?? false),
            ];
            if ($previous === $next) {
                $event = DB::table('store_order_events')->where('store_order_id', $order->id)->where('status', $next)->first();
                abort_unless($event && $event->courier === $metadata["courier"] && $event->tracking_reference === $metadata["tracking_reference"] && $event->reason === $metadata["reason"] && (bool) $event->tracking_verified === $metadata['tracking_verified'], 409, 'This action was already recorded with different details.');
                return;
            }
            abort_unless(in_array($next, self::NEXT[$previous], true), 409,
                $previous === 'expired' ? 'This reservation has expired and cannot be confirmed.' : 'The order status changed. Refresh it before continuing.');
            $lines = json_decode($order->lines, true, flags: JSON_THROW_ON_ERROR);
            if ($next === 'dispatched') {
                PosOnlineStock::consume($order->id, $lines, $actor);
            } elseif ($next === 'cancelled') {
                PosOnlineStock::requireActive($order->id, $lines);
                PosOnlineStock::release($order->id);
            } elseif (in_array($next, ['confirmed', 'packed'], true)) {
                PosOnlineStock::requireActive($order->id, $lines);
            }

            $now = now();
            DB::table('store_order_events')->insert($metadata + [
                'store_order_id' => $order->id, 'user_id' => $actor->id, 'actor' => $actor->name,
                'status' => $next, 'created_at' => $now,
            ]);
            DB::table('store_orders')->where('id', $order->id)->update(['status' => $next, 'updated_at' => $now]);
        }, 3);
    }
}
