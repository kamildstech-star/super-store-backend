<?php

use App\Http\Controllers\PosAuthController;
use App\Http\Controllers\PosBackupController;
use App\Http\Middleware\GuardPosBackupWrites;
use App\Http\Controllers\PosCashDrawerController;
use App\Http\Controllers\PosCashRecoveryController;
use App\Http\Controllers\PosCheckoutRecoveryController;
use App\Http\Controllers\PosRefundController;
use App\Http\Controllers\PosCatalogController;
use App\Http\Controllers\PosManagementController;
use App\Http\Controllers\PosKhataController;
use App\Http\Controllers\PosInventoryController;
use App\Http\Controllers\PosOrderController;
use App\Http\Controllers\PosOnlineOrderController;
use App\Http\Controllers\PosStorefrontDeliveryController;
use App\Http\Controllers\PosPurchaseReceiptController;
use App\Http\Controllers\PosSalesReportController;
use App\Http\Controllers\PosReportExportController;
use App\Http\Controllers\PosSettingsController;
use App\Http\Controllers\PosProductImageController;
use App\Http\Controllers\PosSupplierPaymentController;
use App\Http\Controllers\StorefrontFeaturedSlideController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json(['service' => 'Super Store POS API']));

Route::prefix('api/pos')->group(function (): void {
    Route::get('/auth/session', [PosAuthController::class, 'session']);
    Route::post('/auth/login', [PosAuthController::class, 'login'])->middleware('throttle:10,1');

    Route::get('/product-images/{product}/{filename}', PosProductImageController::class)
        ->whereNumber('product')->where('filename', '[A-Za-z0-9]{40}\.(?:jpe?g|png|webp)')
        ->middleware(['auth', 'throttle:300,1'])->name('pos.product-image');

    Route::get('/settings/backup', [PosBackupController::class, 'status'])->middleware(['auth', 'throttle:30,1,pos-backup-status']);
    Route::post('/settings/backup/sql', [PosBackupController::class, 'downloadSql'])->middleware(['auth', 'throttle:3,1,pos-backup-sql']);
    Route::post('/settings/backup', [PosBackupController::class, 'store'])->middleware(['auth', 'throttle:5,1,pos-backup-create']);

    Route::middleware(['auth', 'throttle:120,1', GuardPosBackupWrites::class])->group(function (): void {
        Route::post('/auth/logout', [PosAuthController::class, 'logout']);
        Route::get('/settings', [PosSettingsController::class, 'show']);
        Route::get('/settings/logos/{digest}', [PosSettingsController::class, 'logo'])->where('digest', '[a-f0-9]{64}');
        Route::put('/settings', [PosSettingsController::class, 'update']);
        Route::get('/settings/featured-slides', [StorefrontFeaturedSlideController::class, 'index']);
        Route::get('/settings/featured-slides/{slide}/image/{key}', [StorefrontFeaturedSlideController::class, 'image'])
            ->where('slide', '[1-9][0-9]{0,14}')->where('key', '[a-f0-9]{64}');
        Route::post('/settings/featured-slides/{slide?}', [StorefrontFeaturedSlideController::class, 'save'])->where('slide', '[1-9][0-9]{0,14}');
        Route::delete('/settings/featured-slides/{slide}', [StorefrontFeaturedSlideController::class, 'destroy'])->where('slide', '[1-9][0-9]{0,14}');
        Route::get('/catalog', PosCatalogController::class)->name('pos.catalog');
        Route::get('/purchases', [PosPurchaseReceiptController::class, 'index']);
        Route::get('/purchases/products', [PosPurchaseReceiptController::class, 'products']);
        Route::get('/purchases/{receipt}', [PosPurchaseReceiptController::class, 'show'])->whereNumber('receipt');
        Route::post('/purchases', [PosPurchaseReceiptController::class, 'store']);
        Route::get('/purchases/{receipt}/payments', [PosSupplierPaymentController::class, 'index'])->whereNumber('receipt');
        Route::post('/purchases/{receipt}/payments', [PosSupplierPaymentController::class, 'store'])->whereNumber('receipt');
        Route::post('/purchases/{receipt}/reconcile', [PosSupplierPaymentController::class, 'reconcile'])->whereNumber('receipt');
        Route::get('/suppliers/{supplier}/payments', [PosSupplierPaymentController::class, 'supplier'])->whereNumber('supplier');
        Route::get('/inventory', [PosInventoryController::class, 'index']);
        Route::get('/inventory/alerts', [PosInventoryController::class, 'alerts']);
        Route::get('/khata', [PosKhataController::class, 'index']);
        Route::get('/khata/{customer}', [PosKhataController::class, 'show'])->whereNumber('customer');
        Route::get('/khata/{customer}/statement', [PosKhataController::class, 'statement'])->whereNumber('customer');
        Route::get('/khata/{customer}/entries/{uuid}', [PosKhataController::class, 'status'])->whereNumber('customer')->whereUuid('uuid');
        Route::post('/khata/{customer}/entries', [PosKhataController::class, 'store'])->whereNumber('customer');
        Route::get('/reports/sales', PosSalesReportController::class);
        Route::get('/reports/export/{kind}', PosReportExportController::class)->whereIn('kind', ['sales', 'refunds', 'drawer-closings']);
        Route::get('/orders/{order}/return-options', [PosRefundController::class, 'options'])->whereNumber('order');
        Route::get('/orders/{order}/refunds', [PosRefundController::class, 'index'])->whereNumber('order');
        Route::post('/orders/{order}/refund-preview', [PosRefundController::class, 'preview'])->whereNumber('order');
        Route::post('/orders/{order}/refunds', [PosRefundController::class, 'store'])->whereNumber('order');
        Route::get('/refunds/{refund}', [PosRefundController::class, 'show'])->whereNumber('refund');
        Route::get('/cash-recovery', [PosCashRecoveryController::class, 'active']);
        Route::post('/cash-recovery', [PosCashRecoveryController::class, 'prepare']);
        Route::get('/cash-recovery/{id}', [PosCashRecoveryController::class, 'show'])->whereUuid('id');
        Route::post('/cash-recovery/{id}', [PosCashRecoveryController::class, 'resolve'])->whereUuid('id');
        Route::get('/cash-drawer', [PosCashDrawerController::class, 'status']);
        Route::get('/cash-drawer/history', [PosCashDrawerController::class, 'history']);
        Route::post('/cash-drawer/open', [PosCashDrawerController::class, 'open']);
        Route::get('/cash-drawer/{session}/movements', [PosCashDrawerController::class, 'movements'])->whereNumber('session');
        Route::post('/cash-drawer/{session}/movements', [PosCashDrawerController::class, 'move'])->whereNumber('session');
        Route::post('/cash-drawer/{session}/close', [PosCashDrawerController::class, 'close'])->whereNumber('session');
        Route::get('/inventory/{product}/movements', [PosInventoryController::class, 'movements'])->whereNumber('product');
        Route::post('/inventory/{product}/movements', [PosInventoryController::class, 'record'])->whereNumber('product');
        Route::post('/inventory/{product}/cost-baseline', [PosInventoryController::class, 'initializeCost'])->whereNumber('product');
        Route::put('/inventory/{product}/threshold', [PosInventoryController::class, 'threshold'])->whereNumber('product');
        Route::get('/checkout-recovery', [PosCheckoutRecoveryController::class, 'active']);
        Route::post('/checkout-recovery', [PosCheckoutRecoveryController::class, 'prepare']);
        Route::get('/checkout-recovery/{id}', [PosCheckoutRecoveryController::class, 'show'])->whereUuid('id');
        Route::post('/checkout-recovery/{id}', [PosCheckoutRecoveryController::class, 'resolve'])->whereUuid('id');
        Route::post('/checkout', [PosOrderController::class, 'checkout']);
        Route::post('/orders/{order}/checkout', [PosOrderController::class, 'checkout'])->whereNumber('order');
        Route::get('/online-checkout/settings', [PosStorefrontDeliveryController::class, 'show']);
        Route::put('/online-checkout/settings', [PosStorefrontDeliveryController::class, 'settings']);
        Route::post('/online-checkout/zones', [PosStorefrontDeliveryController::class, 'zone']);
        Route::put('/online-checkout/zones/{zone}', [PosStorefrontDeliveryController::class, 'zone'])->whereNumber('zone');
        Route::get('/online-orders/cod-close', \App\Http\Controllers\PosOnlineCodCloseController::class);
        Route::get('/online-orders', [PosOnlineOrderController::class, 'index']);
        Route::get('/online-orders/{order}', [PosOnlineOrderController::class, 'show'])->whereUuid('order');
        Route::post('/online-orders/{order}/status', [PosOnlineOrderController::class, 'update'])->whereUuid('order');
        Route::post('/online-orders/{order}/resolutions/{kind}', [PosOnlineOrderController::class, 'resolve'])->whereUuid('order')->whereIn('kind', ['return', 'collection', 'settlement', 'refund']);
        Route::get('/orders', [PosOrderController::class, 'index']);
        Route::post('/orders', [PosOrderController::class, 'store']);
        Route::put('/orders/{order}', [PosOrderController::class, 'update'])->whereNumber('order');
        Route::get('/orders/{order}', [PosOrderController::class, 'show'])->whereNumber('order');
        Route::prefix('management')->group(function (): void {
            $resources = ['products', 'categories', 'units', 'suppliers', 'customers'];
            Route::get('/options', [PosManagementController::class, 'options']);
            Route::get('/{resource}', [PosManagementController::class, 'index'])->whereIn('resource', $resources);
            Route::post('/{resource}', [PosManagementController::class, 'store'])->whereIn('resource', $resources);
            Route::put('/{resource}/{id}', [PosManagementController::class, 'update'])->whereIn('resource', $resources)->whereNumber('id');
            Route::delete('/{resource}/{id}', [PosManagementController::class, 'destroy'])->whereIn('resource', $resources)->whereNumber('id');
        });
    });
});
