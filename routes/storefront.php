<?php

use App\Http\Controllers\StorefrontCatalogController;
use App\Http\Controllers\StoreCustomerPasswordResetController;
use App\Services\StoreCustomerPasswordReset;
use App\Services\StorefrontDelivery;
use App\Http\Controllers\StorefrontFeaturedSlideController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/store')->group(function (): void {
    Route::get('featured-slides', [StorefrontFeaturedSlideController::class, 'publicIndex'])->middleware('throttle:120,1,store-featured-slides');
    Route::get('featured-slides/{slide}/image/{key}', [StorefrontFeaturedSlideController::class, 'publicImage'])
        ->where('slide', '[1-9][0-9]{0,14}')->where('key', '[a-f0-9]{64}')
        ->middleware('throttle:180,1,store-featured-images');
    Route::get('catalog', [StorefrontCatalogController::class, 'index'])->middleware('throttle:120,1,store-catalog');
    Route::get('images/{key}', [StorefrontCatalogController::class, 'image'])
        ->where('key', '[1-9][0-9]{0,14}-[a-f0-9]{32}\.jpg')
        ->middleware('throttle:180,1,store-images');
});

Route::prefix('api/store')->group(function (): void {
    Route::get('checkout/status', fn () => response()->json([
        ...StorefrontDelivery::publicStatus(),
        'password_reset_enabled' => StoreCustomerPasswordReset::enabled(),
    ])->header('Cache-Control', 'no-store'))->middleware('throttle:120,1,store-checkout-status');

    Route::middleware([\App\Http\Middleware\StorefrontPreviewOnly::class, \App\Http\Middleware\GuardPosBackupWrites::class])->group(function (): void {
        Route::get('customer/session', [\App\Http\Controllers\StorefrontAccountController::class, 'session'])->middleware('throttle:120,1,store-account-reads');
        Route::post('customer/register', [\App\Http\Controllers\StorefrontAccountController::class, 'register'])->middleware('throttle:10,1,store-register');
        Route::post('customer/login', [\App\Http\Controllers\StorefrontAccountController::class, 'login'])->middleware('throttle:15,1,store-login');
        Route::post('customer/forgot-password', [StoreCustomerPasswordResetController::class, 'requestLink'])->middleware('throttle:12,1,store-password-mail');
        Route::post('customer/reset-password', [StoreCustomerPasswordResetController::class, 'reset'])->middleware('throttle:20,1,store-password-reset');
        Route::post('customer/logout', [\App\Http\Controllers\StorefrontAccountController::class, 'logout'])->middleware('throttle:60,1,store-account-writes');
        Route::get('customer/wishlist', [\App\Http\Controllers\StorefrontWishlistController::class, 'index'])->middleware('throttle:120,1,store-wishlist-reads');
        Route::put('customer/wishlist/{product}', [\App\Http\Controllers\StorefrontWishlistController::class, 'update'])
            ->where('product', '[1-9][0-9]{0,14}')->middleware('throttle:90,1,store-wishlist-writes');
        Route::put('customer/address', [\App\Http\Controllers\StorefrontAccountController::class, 'address'])->middleware('throttle:60,1,store-account-writes');
        Route::post('checkout/quote', [\App\Http\Controllers\StorefrontCheckoutController::class, 'quote'])->middleware('throttle:60,1,store-checkout-quote');
        Route::post('orders', [\App\Http\Controllers\StorefrontCheckoutController::class, 'place'])->middleware('throttle:60,1,store-checkout-place');
        Route::get('orders', [\App\Http\Controllers\StorefrontCheckoutController::class, 'index'])->middleware('throttle:120,1,store-order-reads');
        Route::get('orders/attempts/{attempt}', [\App\Http\Controllers\StorefrontCheckoutController::class, 'recover'])->whereUuid('attempt')->middleware('throttle:120,1,store-order-reads');
        Route::get('orders/{order}', [\App\Http\Controllers\StorefrontCheckoutController::class, 'show'])->whereUuid('order')->middleware('throttle:120,1,store-order-reads');
    });
});
