<?php

namespace Tests\Feature;

use App\Models\PosProduct;
use App\Services\StoreCustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StorefrontWishlistTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private migrateIsolatedDatabase; }

    public function refreshDatabase(): void
    {
        $db = DB::connection();
        if (! ($db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:') &&
            ! ($db->getDriverName() === 'mysql' && str_ends_with($db->getDatabaseName(), '_test'))) {
            throw new \RuntimeException('Run this suite against an isolated test database.');
        }
        $this->migrateIsolatedDatabase();
    }

    private function customerToken(string $email): string
    {
        $id = DB::table('store_customers')->insertGetId(['name' => 'Shopper', 'email' => $email, 'password' => 'unused',
            'created_at' => now(), 'updated_at' => now()]);

        return StoreCustomerSession::issue((int) $id);
    }

    public function test_storefront_wishlist_is_private_idempotent_and_never_reserves_stock(): void
    {
        config(['storefront.checkout_enabled' => true]);
        $this->seed();
        $p = PosProduct::whereHas('unit', fn ($q) => $q->where('quantity_precision', 0))->firstOrFail();
        $p->forceFill(['is_active' => true, 'online_published' => true, 'stock_milli' => 0, 'reserved_milli' => 0, 'price_minor' => 25000])->save();
        $a = $this->customerToken('wish-a@example.test');
        $b = $this->customerToken('wish-b@example.test');
        $path = '/api/store/customer/wishlist';
        $this->getJson($path)->assertUnauthorized();
        $this->putJson($path.'/'.$p->id, ['saved' => true])->assertUnauthorized();
        $this->withToken($a)->putJson($path.'/'.$p->id, ['saved' => true])->assertOk()->assertJsonPath('saved', true);
        $this->withToken($a)->putJson($path.'/'.$p->id, ['saved' => true])->assertOk();
        $this->assertDatabaseCount('store_customer_wishlist', 1);
        $this->withToken($a)->getJson($path)->assertOk()->assertJsonPath('products.0.id', $p->id)
            ->assertJsonPath('products.0.available', false)->assertJsonPath('products.0.price_minor', 25000)
            ->assertJsonMissingPath('products.0.stock_milli');
        $this->withToken($b)->getJson($path)->assertOk()->assertExactJson(['ids' => [], 'products' => []]);
        $this->withToken($b)->putJson($path.'/'.$p->id, ['saved' => false])->assertOk();
        $this->assertDatabaseCount('store_customer_wishlist', 1);
        $p->forceFill(['price_minor' => 27000, 'stock_milli' => 1000])->save();
        $this->withToken($a)->getJson($path)->assertJsonPath('products.0.price_minor', 27000)->assertJsonPath('products.0.available', true);
        $this->assertDatabaseHas('pos_products', ['id' => $p->id, 'stock_milli' => 1000, 'reserved_milli' => 0]);
        $p->forceFill(['online_published' => false])->save();
        $this->withToken($b)->putJson($path.'/'.$p->id, ['saved' => true])->assertNotFound();
        $this->withToken($a)->getJson($path)->assertExactJson(['ids' => [$p->id], 'products' => []]);
        $this->withToken($a)->putJson($path.'/'.$p->id, ['saved' => false])->assertOk()->assertJsonPath('saved', false);
        $this->assertDatabaseCount('store_customer_wishlist', 0);
    }
}
