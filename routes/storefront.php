<?php

use App\Http\Controllers\StorefrontCatalogController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/store')->group(function (): void {
    Route::get('catalog', [StorefrontCatalogController::class, 'index'])->middleware('throttle:120,1,store-catalog');
    Route::get('images/{key}', [StorefrontCatalogController::class, 'image'])
        ->where('key', '[1-9][0-9]{0,14}-[a-f0-9]{32}\.jpg')
        ->middleware('throttle:180,1,store-images');
});
