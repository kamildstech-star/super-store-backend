<?php

namespace App\Http\Controllers;

use App\Services\StoreCustomerSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StorefrontWishlistController extends Controller
{
    public function index(Request $request, StorefrontCatalogController $catalog): JsonResponse
    {
        $customer = StoreCustomerSession::customer($request);
        abort_unless($customer, 401);
        $ids = DB::table('store_customer_wishlist')->where('customer_id', $customer->id)
            ->orderBy('product_id')->limit(100)->pluck('product_id')->map(fn ($id) => (int) $id)->all();

        return response()->json(['ids' => $ids, 'products' => $catalog->wishlistProducts($ids)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, int $product, StorefrontCatalogController $catalog): JsonResponse
    {
        $customer = StoreCustomerSession::customer($request);
        abort_unless($customer, 401);
        $saved = (bool) $request->validate(['saved' => ['required', 'boolean']])['saved'];

        DB::transaction(function () use ($customer, $product, $saved, $catalog): void {
            $owner = DB::table('store_customers')->where('id', $customer->id)->lockForUpdate()->first(['id']);
            abort_unless($owner, 401);
            $rows = DB::table('store_customer_wishlist')->where('customer_id', $owner->id);
            $row = (clone $rows)->where('product_id', $product);
            if (! $saved) {
                $row->delete();

                return;
            }
            if ($row->exists()) {
                return;
            }
            abort_unless(count($catalog->wishlistProducts([$product])) === 1, 404);
            if ($rows->count() >= 100) {
                throw ValidationException::withMessages(['wishlist' => 'Your wishlist is full. Remove an item before saving another.']);
            }
            DB::table('store_customer_wishlist')->insert(['customer_id' => $owner->id, 'product_id' => $product]);
        }, 3);

        return response()->json(['id' => $product, 'saved' => $saved])->header('Cache-Control', 'private, no-store');
    }
}
