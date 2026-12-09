<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class PosStoreProfile
{
    public static function record(bool $lock = false): object
    {
        $query = DB::table('pos_store_settings')->where('id', 1);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public static function requireKhata(bool $lock = false): void
    {
        abort_unless((bool) (self::record($lock)->khata_enabled ?? true), 409,
            'Udhar Khata is off. Enable it in Store Settings to record new credit or manage the ledger.');
    }

    public static function branding(?object $record = null): array
    {
        $record ??= self::record();

        return [
            'name' => $record->name,
            'address' => $record->address,
            'phone' => $record->phone,
            'receipt_footer' => $record->receipt_footer,
            'logo_url' => isset($record->logo_digest) ? '/api/pos/settings/logos/'.$record->logo_digest : null,
        ];
    }

    public static function settings(?object $record = null): array
    {
        $record ??= self::record();

        return self::branding($record) + [
            'revision' => (int) $record->revision,
            'receipt_width_mm' => (int) $record->receipt_width_mm,
            'receipt_language' => $record->receipt_language,
            'khata_enabled' => (bool) ($record->khata_enabled ?? true),
            'currency' => 'PKR',
            'timezone' => PosOrderNumber::TIMEZONE,
        ];
    }
}
