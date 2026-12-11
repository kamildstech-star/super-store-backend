<?php

return [
    // This milestone is for local/test rehearsal only. Leave disabled in production.
    'checkout_enabled' => env('STORE_CHECKOUT_ENABLED', false),
    'delivery_city' => env('STORE_DELIVERY_CITY'),
    'delivery_fee_minor' => env('STORE_DELIVERY_FEE_MINOR'),
    'hold_minutes' => 60,
];
