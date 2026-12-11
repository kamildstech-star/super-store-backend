<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class StorefrontDelivery
{
    public static function zones(bool $activeOnly): array
    {
        return DB::table('store_delivery_zones')->when($activeOnly, fn ($q) => $q->where('active', true))
            ->orderBy('city')->orderBy('area')->orderBy('id')
            ->get()->map(fn (object $row) => self::zone($row) + ($activeOnly ? [] : ['active' => (bool) $row->active]))->all();
    }

    public static function zone(object $row): array
    {
        return ['id' => (int) $row->id, 'city' => $row->city, 'area' => $row->area,
            'fee_minor' => (int) $row->fee_minor, 'estimate' => $row->estimate];
    }

    public static function publicStatus(): array
    {
        $configured = \App\Http\Middleware\StorefrontPreviewOnly::enabled();
        if (! $configured) {
            return ['enabled' => false, 'accepting_orders' => false, 'delivery_zones' => []];
        }
        return DB::transaction(function (): array {
            $accepting = (bool) DB::table('store_checkout_settings')->where('id', 1)->sharedLock()->value('accepting_orders');
            $zones = self::zones(true);
            return ['enabled' => true, 'accepting_orders' => $accepting && (bool) $zones, 'delivery_zones' => $zones];
        });
    }

    // On placement, keep this shared lock through reservation and insertion.
    // Every management mutation takes the same lock exclusively before writing.
    public static function requireAccepting(bool $lock): void
    {
        $q = DB::table('store_checkout_settings')->where('id', 1);
        $accepting = ($lock ? $q->sharedLock() : $q)->value('accepting_orders');
        abort_unless($accepting, 409, 'New COD orders are paused. You can still see or recover an existing order.');
    }

    public static function activeZone(int $id, bool $lock = false): ?object
    {
        $query = DB::table('store_delivery_zones')->where('id', $id)->where('active', true);
        return ($lock ? $query->sharedLock() : $query)->first();
    }

    public static function addressTerms(object $zone): array
    {
        return ['zone_id' => (int) $zone->id, 'city' => $zone->city, 'area' => $zone->area,
            'delivery_estimate' => $zone->estimate];
    }
}
