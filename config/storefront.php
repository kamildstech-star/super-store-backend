<?php

return [
    // This milestone is for local/test rehearsal only. Leave disabled in production.
    'checkout_enabled' => env('STORE_CHECKOUT_ENABLED', false),
    'hold_minutes' => 60,
    'password_reset_enabled' => env('STORE_PASSWORD_RESET_ENABLED', false),
    'password_reset_origin' => env('STORE_PASSWORD_RESET_ORIGIN'),
];
