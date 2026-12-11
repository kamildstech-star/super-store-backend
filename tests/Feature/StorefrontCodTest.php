<?php

namespace Tests\Feature;

use App\Models\PosProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StorefrontCodTest extends TestCase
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

    private function enable(): void
    {
        config(['storefront.checkout_enabled' => true, 'storefront.delivery_city' => 'Test City', 'storefront.delivery_fee_minor' => 5000]);
    }

    private function shop(string $name = 'shopper'): string
    {
        $data = ['name' => ucfirst($name), 'email' => $name.'@example.test', 'password' => 'fixture-pass-1234'];
        $token = $this->postJson('/api/store/customer/register', $data)->assertCreated()->json('token');
        $this->withToken($token)->putJson('/api/store/customer/address', [
            'recipient' => ucfirst($name), 'phone' => '03000000000', 'address_line' => 'Fixture Lane 12', 'city' => 'Test City',
        ])->assertOk();
        $this->flushHeaders();

        return $token;
    }

    private function item(): PosProduct
    {
        $this->seed();
        $p = PosProduct::whereHas('unit', fn ($q) => $q->where('quantity_precision', 0))->firstOrFail();
        $p->forceFill(['online_published' => true, 'stock_milli' => 1000, 'price_minor' => 24000, 'stock_value_minor' => null])->save();

        return $p;
    }

    private function quote(string $token, PosProduct $p): array
    {
        return $this->withToken($token)->postJson('/api/store/checkout/quote', [
            'items' => [['product_id' => $p->id, 'quantity' => 1, 'expected_price_minor' => 24000]],
        ])->assertOk()->json();
    }

    public function test_storefront_cod_defaults_off_and_customer_login_is_not_staff_login(): void
    {
        $this->getJson('/api/store/checkout/status')->assertJsonPath('enabled', false);
        $this->postJson('/api/store/customer/register', [])->assertNotFound();
        $this->enable();
        $this->getJson('/api/store/checkout/status')->assertJsonPath('enabled', true);
        $token = $this->shop('same-address');
        $this->withToken($token)->getJson('/api/pos/catalog')->assertUnauthorized();
        $this->flushHeaders();
        $this->postJson('/api/store/customer/login', ['email' => 'none@example.test', 'password' => 'invalid'])->assertUnprocessable();

        $staff = User::create(['name' => 'Staff', 'email' => 'same-address@example.test', 'password' => 'separate-staff-secret']);
        $this->actingAs($staff)->getJson('/api/store/orders')->assertUnauthorized();
        $this->withToken($token)->postJson('/api/store/customer/logout')->assertOk();
        $this->getJson('/api/pos/catalog')->assertOk();
        $this->getJson('/api/store/customer/session')->assertJsonPath('customer', null);
        $this->flushHeaders();
        $this->postJson('/api/store/customer/login', ['email' => 'SAME-ADDRESS@example.test', 'password' => 'fixture-pass-1234'])
            ->assertOk()->assertJsonPath('customer.address.city', 'Test City');
        $this->app->instance('env', 'production');
        $this->getJson('/api/store/checkout/status')->assertJsonPath('enabled', false);
    }

    public function test_storefront_cod_reprices_blocks_duplicates_and_recovers_original_after_unpublish(): void
    {
        $this->enable();
        $p = $this->item();
        $token = $this->shop();
        $other = $this->shop('other');
        $originalQuote = $this->quote($token, $p);
        $attempt = (string) Str::uuid();
        $p->update(['price_minor' => 26000]);
        $this->postJson('/api/store/orders', ['attempt_id' => $attempt, 'quote_token' => $originalQuote['quote_token']])->assertConflict();
        $this->assertDatabaseCount('pos_online_stock_holds', 0);
        $review = $this->quote($token, $p);
        $this->assertSame(31000, $review['total_minor']);
        $this->assertSame(26000, $review['changes'][0]['new_minor']);
        $body = ['attempt_id' => $attempt, 'quote_token' => $review['quote_token']];
        $this->withToken($other)->postJson('/api/store/orders', $body)->assertConflict();
        $reference = $this->withToken($token)->postJson('/api/store/orders', $body)->assertCreated()
            ->assertJsonPath('order.total_minor', 31000)->assertJsonPath('order.payment_method', 'cash_on_delivery')->json('order.reference');
        $this->assertDatabaseHas('pos_products', ['id' => $p->id, 'stock_milli' => 1000, 'reserved_milli' => 1000]);
        $p->update(['online_published' => false, 'price_minor' => 30000]);
        $this->postJson('/api/store/orders', $body)->assertOk()->assertJsonPath('order.reference', $reference)->assertJsonPath('order.total_minor', 31000);
        $this->getJson('/api/store/orders/attempts/'.$attempt)->assertJsonPath('order.reference', $reference);
        $this->getJson('/api/store/orders')->assertJsonCount(1, 'orders');
        $this->assertFalse($this->quote($token, $p)['ready']);
        $this->withToken($other)->getJson('/api/store/orders/'.$reference)->assertNotFound();
        $this->getJson('/api/store/orders/attempts/'.$attempt)->assertJsonPath('order', null);
        $this->assertDatabaseCount('pos_online_stock_holds', 1);
        $this->assertDatabaseCount('pos_orders', 0);
        $this->assertDatabaseCount('store_orders', 1);
        $this->assertDatabaseCount('pos_cash_sessions', 0);
        $this->assertDatabaseCount('pos_cash_movements', 0);
        DB::table('store_orders')->where('id', $reference)->update(['expires_at' => now()->subMinute()]);
        $this->artisan('storefront:expire')->assertSuccessful();
        $this->artisan('storefront:expire')->assertSuccessful();
        $this->assertDatabaseHas('pos_products', ['id' => $p->id, 'stock_milli' => 1000, 'reserved_milli' => 0]);
        $this->withToken($token)->getJson('/api/store/orders/'.$reference)->assertJsonPath('order.status', 'expired');
    }

    public function test_storefront_cod_and_counter_cannot_both_take_the_last_pack(): void
    {
        $this->enable();
        $p = $this->item();
        $token = $this->shop();
        $staff = User::create(['name' => 'Test cashier', 'email' => 'cashier@example.test', 'password' => 'separate-staff-secret']);
        $sale = ['payment_method' => 'cash', 'cash_received_minor' => 24000,
            'lines' => [['sku' => $p->sku, 'qty' => 1, 'price_minor' => 24000, 'discount' => 0]]];
        $quote = $this->quote($token, $p);
        $this->actingAs($staff)->postJson('/api/pos/checkout', $sale + ['request_id' => (string) Str::uuid()])->assertCreated();
        $this->withToken($token)->postJson('/api/store/orders', ['attempt_id' => (string) Str::uuid(), 'quote_token' => $quote['quote_token']])->assertConflict();
        $this->assertDatabaseCount('pos_online_stock_holds', 0);
        $this->assertDatabaseCount('store_orders', 0);

        $p->refresh()->forceFill(['stock_milli' => 1000, 'stock_value_minor' => null])->save();
        $quote = $this->quote($token, $p);
        $this->postJson('/api/store/orders', ['attempt_id' => (string) Str::uuid(), 'quote_token' => $quote['quote_token']])->assertCreated();
        $this->postJson('/api/pos/checkout', $sale + ['request_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseCount('pos_orders', 1);
        $this->assertDatabaseHas('pos_products', ['id' => $p->id, 'stock_milli' => 1000, 'reserved_milli' => 1000]);
    }
}
