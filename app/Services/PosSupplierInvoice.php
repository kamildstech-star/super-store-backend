<?php

namespace App\Services;

final class PosSupplierInvoice
{
    // Preserve this normalization for stored keys; changing it requires a new backfill.
    public static function key(?string $reference): ?string
    {
        if ($reference === null) {
            return null;
        }

        $normalized = trim(preg_replace('/\s+/u', ' ', $reference));

        return $normalized === '' ? null : hash('sha256', mb_convert_case($normalized, MB_CASE_FOLD, 'UTF-8'));
    }
}
