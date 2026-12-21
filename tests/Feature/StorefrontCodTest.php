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
        config(['storefront.checkout_enabled' => true]);
        DB::table('store_delivery_zones')->insert([
            'id' => 1, 'city' => 'Test City', 'area' => 'Fixture Area', 'name_key' => hash('sha256', 'fixture'),
            'fee_minor' => 5000, 'estimate' => '1 to 2 days', 'active' => true,
        ]);
        DB::table('store_checkout_settings')->where('id', 1)->update(['accepting_orders' => true]);
    }

    private function shop(string $name = 'shopper'): string
    {
        $data = ['name' => ucfirst($name), 'email' => $name.'@example.test', 'password' => 'fixture-pass-1234'];
        $token = $this->postJson('/api/store/customer/register', $data)->assertCreated()->json('token');
        $this->withToken($token)->putJson('/api/store/customer/address', [
            'recipient' => ucfirst($name), 'phone' => '03000000000', 'address_line' => 'Fixture Lane 12', 'zone_id' => 1,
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

    public function test_storefront_order_address_keeps_the_default_until_explicit_successful_confirmation(): void
    {
        $this->enable();
        $p = $this->item();
        $p->forceFill(['stock_milli' => 2000])->save();
        $token = $this->shop();
        DB::table('store_delivery_zones')->insert([
            'id' => 2, 'city' => 'Test City', 'area' => 'Second Area', 'name_key' => hash('sha256', 'second-fixture'),
            'fee_minor' => 3000, 'estimate' => 'Tomorrow', 'active' => true,
        ]);
        $address = ['recipient' => 'Other Receiver', 'phone' => '03000000001', 'address_line' => 'Other Street 44', 'zone_id' => 2];
        $input = ['delivery_address' => $address, 'items' => [['product_id' => $p->id, 'quantity' => 1]]];
        $preview = '/api/store/checkout/quote';
        $orders = '/api/store/orders';
        $profile = '/api/store/customer/session';

        $this->withToken($token)->postJson($preview, array_replace($input, ['delivery_address' => $address + ['city' => 'Untrusted']]))
            ->assertUnprocessable();
        $this->postJson($preview, array_replace($input, ['delivery_address' => array_replace($address, ['zone_id' => 999])]))
            ->assertUnprocessable();
        $first = $this->postJson($preview, $input)->assertOk()->assertJsonPath('address_mode', 'order')
            ->assertJsonPath('address.city', 'Test City')->assertJsonPath('address.area', 'Second Area')
            ->assertJsonPath('delivery_fee_minor', 3000)->json('quote_token');
        $this->getJson($profile)->assertJsonPath('customer.address.address_line', 'Fixture Lane 12');
        $this->assertDatabaseCount('pos_online_stock_holds', 0);
        DB::table('store_delivery_zones')->where('id', 2)->update(['fee_minor' => 4500]);
        $this->postJson($orders, ['attempt_id' => (string) Str::uuid(), 'quote_token' => $first])->assertConflict();
        $this->assertDatabaseCount('store_orders', 0);
        $this->assertDatabaseCount('pos_online_stock_holds', 0);

        $once = $this->postJson($preview, $input)->assertOk()->assertJsonPath('total_minor', 28500)->json('quote_token');
        $order = $this->postJson($orders, ['attempt_id' => (string) Str::uuid(), 'quote_token' => $once])->assertCreated()
            ->assertJsonPath('order.address.address_line', 'Other Street 44')
            ->assertJsonPath('customer.address.address_line', 'Fixture Lane 12')->json('order.reference');
        $this->getJson($profile)->assertJsonPath('customer.address.zone_id', 1);

        $opted = $this->postJson($preview, $input + ['save_as_default' => true])->assertOk()->assertJsonPath('ready', true)->json('quote_token');
        $this->getJson($profile)->assertJsonPath('customer.address.zone_id', 1);
        $this->putJson('/api/store/customer/address', array_replace($address, ['zone_id' => 1, 'address_line' => 'Changed in account']))
            ->assertOk();
        $this->postJson($orders, ['attempt_id' => (string) Str::uuid(), 'quote_token' => $opted])->assertConflict();
        $this->getJson($profile)->assertJsonPath('customer.address.address_line', 'Changed in account');

        $updated = array_replace($input, ['delivery_address' => array_replace($address, ['address_line' => 'New default 55'])]);
        $opted = $this->postJson($preview, $updated + ['save_as_default' => true])->assertOk()->assertJsonPath('ready', true)->json('quote_token');
        $payload = ['attempt_id' => (string) Str::uuid(), 'quote_token' => $opted];
        $this->postJson($orders, $payload)->assertCreated()->assertJsonPath('customer.address.address_line', 'New default 55');
        $this->getJson($orders.'/'.$order)->assertOk()->assertJsonPath('order.address.address_line', 'Other Street 44')
            ->assertJsonPath('order.delivery_fee_minor', 4500);
        $this->putJson('/api/store/customer/address', $address)->assertOk();
        $this->postJson($orders, $payload)->assertOk()->assertJsonPath('customer.address.address_line', 'Other Street 44')
            ->assertJsonPath('order.address.address_line', 'New default 55');
        $this->assertDatabaseCount('store_orders', 2);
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
    public function test_storefront_fulfillment_moves_stock_once_and_never_posts_cash(): void
    {
        $this->enable();
        $p = $this->item();
        $p->forceFill(['stock_milli' => 2000, 'stock_value_minor' => 30000])->save();
        $token = $this->shop();
        $quote = $this->quote($token, $p);
        $reference = $this->postJson('/api/store/orders', ['attempt_id' => (string) Str::uuid(), 'quote_token' => $quote['quote_token']])
            ->assertCreated()->json('order.reference');
        $path = '/api/pos/online-orders/'.$reference;
        $this->getJson($path)->assertUnauthorized();
        $this->postJson($path.'/status', ['status' => 'confirmed'])->assertUnauthorized();
        $this->putJson('/api/store/customer/address', [
            'recipient' => 'Different recipient', 'phone' => '03000000000', 'address_line' => 'New address', 'zone_id' => 1,
        ])->assertOk();
        $this->flushHeaders();
        $staff = User::create(['name' => 'Manager', 'email' => 'fulfillment@example.test', 'password' => 'staff-only-secret']);
        $this->actingAs($staff);
        $this->getJson('/api/pos/online-orders?status=pending&reference='.substr($reference, 0, 8))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.address');
        $this->getJson($path)->assertOk()->assertJsonPath('order.address.address_line', 'Fixture Lane 12');
        $this->postJson($path.'/status', ['status' => 'dispatched'])->assertConflict();
        $this->postJson($path.'/status', ['status' => 'confirmed'])->assertOk()->assertJsonPath('order.status', 'confirmed');
        $this->travel(61)->minutes();
        $this->artisan('storefront:expire')->assertSuccessful();
        $this->assertDatabaseHas('pos_products', ['id' => $p->id, 'stock_milli' => 2000, 'reserved_milli' => 1000]);
        $this->postJson($path.'/status', ['status' => 'packed'])->assertOk();
        $dispatch = ['status' => 'dispatched', 'courier' => 'Example Rider', 'tracking_reference' => 'TEST-0001'];
        $this->postJson($path.'/status', $dispatch)->assertOk()->assertJsonPath('order.events.2.tracking_reference', 'TEST-0001');
        $this->postJson($path.'/status', $dispatch)->assertOk()->assertJsonCount(3, 'order.events');
        $this->postJson($path.'/status', array_replace($dispatch, ['tracking_reference' => 'different']))->assertConflict();
        $this->postJson($path.'/status', ['status' => 'cancelled', 'reason' => 'Do not restock'])->assertConflict();
        $this->assertDatabaseHas('pos_products', ['id' => $p->id, 'stock_milli' => 1000, 'reserved_milli' => 0, 'stock_value_minor' => 15000]);
        $this->assertDatabaseHas('pos_stock_movements', ['store_order_id' => $reference, 'product_id' => $p->id, 'delta_milli' => -1000, 'cost_minor' => 15000]);
        $this->assertSame(1, DB::table('pos_stock_movements')->where('store_order_id', $reference)->count());
        $this->postJson($path.'/status', ['status' => 'delivered'])->assertOk();
        $this->withToken($token)->getJson('/api/store/orders/'.$reference)->assertOk()
            ->assertJsonPath('order.status', 'delivered')->assertJsonMissingPath('order.events');
        $this->assertDatabaseCount('pos_cash_movements', 0);
        $this->assertDatabaseCount('pos_orders', 0);
    }

    public function test_storefront_fulfillment_cancels_once_and_rejects_late_confirmation(): void
    {
        $this->enable();
        $p = $this->item();
        $token = $this->shop();
        $staff = User::create(['name' => 'Manager', 'email' => 'cancel@example.test', 'password' => 'staff-only-secret']);
        $place = function () use ($token, $p): string {
            $quote = $this->quote($token, $p);
            return $this->postJson('/api/store/orders', ['attempt_id' => (string) Str::uuid(), 'quote_token' => $quote['quote_token']])
                ->assertCreated()->json('order.reference');
        };
        $first = $place();
        $this->flushHeaders();
        $path = '/api/pos/online-orders/'.$first.'/status';
        $this->actingAs($staff)->postJson($path, ['status' => 'cancelled'])->assertUnprocessable();
        $body = ['status' => 'cancelled', 'reason' => 'Customer requested cancellation'];
        $this->postJson($path, $body)->assertOk()->assertJsonPath('order.status', 'cancelled');
        $this->postJson($path, $body)->assertOk()->assertJsonCount(1, 'order.events');
        $this->assertDatabaseHas('pos_products', ['id' => $p->id, 'stock_milli' => 1000, 'reserved_milli' => 0]);
        $second = $place();
        $this->flushHeaders();
        DB::table('store_orders')->where('id', $second)->update(['expires_at' => now()]);
        $this->getJson('/api/pos/online-orders?status=expired')->assertOk()->assertJsonPath('data.0.reference', $second);
        $this->postJson('/api/pos/online-orders/'.$second.'/status', ['status' => 'confirmed'])->assertConflict();
        $this->artisan('storefront:expire')->assertSuccessful();
        $this->assertDatabaseHas('store_orders', ['id' => $second, 'status' => 'expired']);
        $this->assertDatabaseHas('pos_products', ['id' => $p->id, 'stock_milli' => 1000, 'reserved_milli' => 0]);
        $this->assertSame(0, DB::table('pos_stock_movements')->whereNotNull('store_order_id')->count());
    }

    private function resolutionOrder(PosProduct $p, string $token, int $qty = 1): string
    {
        $quote = $this->withToken($token)->postJson('/api/store/checkout/quote', [
            'items' => [['product_id' => $p->id, 'quantity' => $qty, 'expected_price_minor' => 24000]],
        ])->assertOk()->json();
        $ref = $this->postJson('/api/store/orders', ['attempt_id' => (string) Str::uuid(), 'quote_token' => $quote['quote_token']])
            ->assertCreated()->json('order.reference');
        $this->withToken($token)->postJson('/api/pos/online-orders/'.$ref.'/resolutions/collection', ['collected_minor' => 24000])->assertUnauthorized();
        $this->flushHeaders();
        $this->actingAs(User::create(['name' => 'Manager', 'email' => 'manager-resolution@example.test', 'password' => 'staff-only-secret']));
        foreach (['confirmed', 'packed', 'dispatched'] as $status) {
            $this->postJson('/api/pos/online-orders/'.$ref.'/status', ['status' => $status])->assertOk();
        }

        return $ref;
    }

    public function test_storefront_failed_delivery_and_partial_physical_returns_restore_only_sellable_stock(): void
    {
        $this->enable();
        $p = $this->item();
        $p->forceFill(['stock_milli' => 3000, 'stock_value_minor' => 30001])->save();
        $token = $this->shop();
        $ref = $this->resolutionOrder($p, $token, 3);
        $path = '/api/pos/online-orders/'.$ref;
        $p1 = ['product_id' => $p->id, 'received' => 1, 'restock' => 1];
        $first = ['reference' => 'RET/001', 'lines' => [$p1]];
        $this->postJson($path.'/resolutions/return', $first)->assertConflict();
        $this->postJson($path.'/status', ['status' => 'failed_delivery'])->assertUnprocessable();
        $this->postJson($path.'/status', ['status' => 'failed_delivery', 'reason' => 'Customer refused parcel'])->assertOk();
        $this->assertDatabaseHas('pos_products', ['id' => $p->id, 'stock_milli' => 0, 'reserved_milli' => 0]);
        $this->postJson($path.'/resolutions/collection', ['collected_minor' => 0])->assertConflict();
        $this->postJson($path.'/resolutions/return', $first)->assertOk()
            ->assertJsonPath('order.status', 'failed_delivery')->assertJsonPath('order.resolution.returns.0.due', 2);
        $this->postJson($path.'/resolutions/return', array_replace($first, ['reference' => 'ret/001']))->assertOk();
        $this->postJson($path.'/resolutions/return', $first + ['note' => 'Changed on retry'])->assertConflict();
        $tooMany = ['reference' => 'RET/002', 'lines' => [array_replace($p1, ['received' => 3, 'restock' => 1])]];
        $this->postJson($path.'/resolutions/return', $tooMany)->assertUnprocessable();
        $second = ['reference' => 'RET/002', 'lines' => [array_replace($p1, ['received' => 2, 'restock' => 1])]];
        $this->postJson($path.'/resolutions/return', $second)->assertUnprocessable()->assertJsonValidationErrors('note');
        $second['note'] = 'One box crushed; not sellable';
        $this->postJson($path.'/resolutions/return', $second)->assertOk()
            ->assertJsonPath('order.status', 'returned')
            ->assertJsonPath('order.resolution.returns.0.restocked', 2);
        $this->postJson($path.'/resolutions/return', $second)->assertOk();
        $this->postJson($path.'/resolutions/return', array_replace($second, ['reference' => 'RET/003']))->assertConflict();
        $this->assertDatabaseHas('pos_products', ['id' => $p->id, 'stock_milli' => 2000, 'reserved_milli' => 0, 'stock_value_minor' => 20001]);
        $this->assertSame(2, DB::table('pos_stock_movements')->where('type', 'online_return')->count());
        $this->withToken($token)->getJson('/api/store/orders/'.$ref)->assertOk()
            ->assertJsonPath('order.status', 'returned')->assertJsonMissingPath('order.resolution');
        $this->assertDatabaseCount('pos_cash_movements', 0);
    }

    public function test_storefront_cod_settlement_is_separate_and_supports_partial_remittance_without_double_counting(): void
    {
        $this->enable();
        $p = $this->item();
        $ref = $this->resolutionOrder($p, $this->shop());
        $path = '/api/pos/online-orders/'.$ref;
        $settlement = ['reference' => 'COURIER-1', 'cash_minor' => 14000, 'fee_minor' => 1000, 'tax_minor' => 0];
        $this->postJson($path.'/resolutions/collection', ['collected_minor' => 29000])->assertConflict();
        $this->postJson($path.'/status', ['status' => 'delivered'])->assertOk()
            ->assertJsonPath('order.resolution.cod.collected_minor', null);
        $this->postJson($path.'/resolutions/settlement', $settlement)->assertConflict();
        $this->postJson($path.'/resolutions/collection', ['collected_minor' => 28000])->assertUnprocessable();
        $collection = ['collected_minor' => 28000, 'note' => 'Rider reported short collection'];
        $this->postJson($path.'/resolutions/collection', $collection)->assertOk()
            ->assertJsonPath('order.resolution.cod.order_short_minor', 1000);
        $this->postJson($path.'/resolutions/collection', $collection)->assertOk();
        $this->postJson($path.'/resolutions/collection', ['collected_minor' => 29000])->assertConflict();
        $this->postJson($path.'/resolutions/settlement', $settlement)->assertOk()->assertJsonPath('order.resolution.cod.due_minor', 13000);
        $this->postJson($path.'/resolutions/settlement', $settlement)->assertOk()->assertJsonPath('order.resolution.cod.received_minor', 14000);
        $tooMuch = array_replace($settlement, ['reference' => 'COURIER-2']);
        $this->postJson($path.'/resolutions/settlement', $tooMuch)->assertUnprocessable();
        $last = array_replace($tooMuch, ['cash_minor' => 12600, 'fee_minor' => 0, 'tax_minor' => 400]);
        $this->postJson($path.'/resolutions/settlement', $last)->assertOk()
            ->assertJsonPath('order.resolution.cod.received_minor', 26600)
            ->assertJsonPath('order.resolution.cod.fee_minor', 1000)
            ->assertJsonPath('order.resolution.cod.tax_minor', 400)
            ->assertJsonPath('order.resolution.cod.due_minor', 0)
            ->assertJsonCount(3, 'order.resolution.entries');
        $this->postJson($path.'/resolutions/settlement', array_replace($last, ['reference' => 'COURIER-3']))->assertUnprocessable();
        $this->assertDatabaseCount('pos_cash_movements', 0);
        $this->assertDatabaseCount('pos_orders', 0);
        $this->assertDatabaseCount('store_order_resolutions', 3);
    }

    public function test_storefront_collection_queue_excludes_dispatched_orders_and_treats_verified_zero_as_recorded(): void
    {
        $this->enable();
        $ref = $this->resolutionOrder($this->item(), $this->shop());
        $orders = '/api/pos/online-orders';
        $order = $orders.'/'.$ref;
        $queue = $orders.'?status=collection_missing';
        $this->getJson($queue)->assertOk()->assertJsonPath('total', 0);

        $this->postJson($order.'/status', ['status' => 'delivered'])->assertOk();
        DB::table('store_orders')->where('id', $ref)->update(['created_at' => now()->subDays(20)]);
        $this->getJson($queue.'&reference='.substr($ref, 0, 8))->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.reference', $ref)
            ->assertJsonPath('data.0.status', 'delivered')
            ->assertJsonPath('data.0.collection_missing', true);
        $this->assertDatabaseCount('store_order_resolutions', 0);

        $this->postJson($order.'/resolutions/collection', ['collected_minor' => 0])->assertUnprocessable();
        $this->postJson($order.'/resolutions/collection', ['collected_minor' => 0, 'note' => 'Rider confirmed no cash was collected.'])
            ->assertOk()->assertJsonPath('order.resolution.cod.collected_minor', 0);
        $this->getJson($queue)->assertOk()->assertJsonPath('total', 0);
        $this->getJson($orders.'?status=delivered&reference='.$ref)
            ->assertOk()->assertJsonPath('data.0.collection_missing', false);
        $this->assertDatabaseCount('store_order_resolutions', 1);
        $this->assertDatabaseCount('pos_cash_movements', 0);
    }

    public function test_storefront_delivery_revision_rejects_same_zone_address_replacement_before_quote(): void
    {
        $this->enable();
        $p = $this->item();
        $token = $this->shop();
        $address = ['recipient' => 'Test buyer', 'phone' => '03000000000', 'address_line' => 'Street A', 'zone_id' => 1];
        $route = '/api/store/customer/address';
        $a = $this->withToken($token)->putJson($route, $address)->assertOk()->json('address_revision');
        $b = $this->putJson($route, array_replace($address, ['address_line' => 'Street B']))->assertOk()->json('address_revision');
        $items = [['product_id' => $p->id, 'quantity' => 1]];
        $this->postJson('/api/store/checkout/quote', ['address_revision' => $a, 'items' => $items])->assertConflict();
        $quote = $this->postJson('/api/store/checkout/quote', ['address_revision' => $b, 'items' => $items])
            ->assertOk()->assertJsonPath('address.address_line', 'Street B')->json('quote_token');
        $this->putJson($route, $address)->assertOk();
        $this->postJson('/api/store/orders', ['attempt_id' => (string) Str::uuid(), 'quote_token' => $quote])->assertConflict();
        $this->assertDatabaseCount('pos_online_stock_holds', 0);
    }

    public function test_storefront_delivery_tracking_and_cod_close_keep_customer_refunds_separate(): void
    {
        $this->enable();
        $p = $this->item();
        $token = $this->shop();
        $other = $this->shop('other');
        $quote = $this->quote($token, $p);
        $place = ['attempt_id' => (string) Str::uuid(), 'quote_token' => $quote['quote_token']];
        $ref = $this->postJson('/api/store/orders', $place)->assertCreated()->json('order.reference');
        $report = '/api/pos/online-orders/cod-close?from=2026-12-17&to=2026-12-17';
        $this->getJson($report)->assertUnauthorized();
        $buyer = '/api/store/orders/'.$ref;
        $this->getJson($buyer)->assertJsonPath('order.shipment', null);
        $this->flushHeaders();
        $this->actingAs(User::create(['name' => 'Test manager', 'email' => 'close@example.test', 'password' => 'staff-only-secret']));
        $path = '/api/pos/online-orders/'.$ref;
        foreach (['confirmed', 'packed'] as $status) {
            $this->postJson($path.'/status', ['status' => $status])->assertOk();
        }
        $dispatch = ['status' => 'dispatched', 'courier' => 'Internal dispatch name', 'tracking_reference' => 'ABC-42', 'tracking_verified' => true];
        $this->postJson($path.'/status', array_replace($dispatch, ['tracking_reference' => 'https://example.test']))->assertUnprocessable();
        $this->postJson($path.'/status', $dispatch)->assertOk();
        $this->postJson($path.'/status', $dispatch)->assertOk();
        $this->postJson($path.'/status', array_replace($dispatch, ['tracking_reference' => 'WRONG']))->assertConflict();
        $this->postJson($path.'/status', ['status' => 'delivered'])->assertOk();
        $refund = ['refund_minor' => 10000, 'note' => 'Transfer for verified refund', 'reference' => 'REPAY-1'];
        $this->postJson($path.'/resolutions/refund', $refund)->assertUnprocessable();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-16 18:59:59', 'UTC'), function () use ($path) {
            $this->postJson($path.'/resolutions/collection', ['collected_minor' => 29000])->assertOk();
        });
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-16 19:00:00', 'UTC'), function () use ($path, $refund) {
            $this->postJson($path.'/resolutions/settlement', ['cash_minor' => 28000, 'fee_minor' => 800, 'tax_minor' => 200, 'reference' => 'PAYOUT-1'])->assertOk();
            $this->postJson($path.'/resolutions/refund', $refund)->assertOk()->assertJsonPath('order.resolution.cod.refunded_minor', 10000);
            $this->postJson($path.'/resolutions/refund', $refund)->assertOk();
            $this->postJson($path.'/resolutions/refund', array_replace($refund, ['refund_minor' => 20000, 'reference' => 'REPAY-2']))->assertUnprocessable();
        });
        $this->getJson('/api/pos/online-orders/cod-close?from=2026-12-18&to=2026-12-17')
            ->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson('/api/pos/online-orders/cod-close?to=2026-12-17')
            ->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getJson($report)->assertOk()->assertJsonPath('opening_due_minor', 29000)
            ->assertJsonPath('closing_due_minor', 0)->assertJsonPath('totals.collected_minor', 0)
            ->assertJsonPath('totals.received_minor', 28000)->assertJsonPath('totals.fee_minor', 800)
            ->assertJsonPath('totals.tax_minor', 200)->assertJsonPath('totals.refunded_minor', 10000);
        $this->withToken($token)->getJson($buyer)->assertOk()->assertJsonPath('order.shipment.tracking_reference', 'ABC-42')
            ->assertJsonMissingPath('order.shipment.courier')->assertJsonPath('order.refunded_minor', 10000);
        $this->withToken($other)->getJson($buyer)->assertNotFound();
        $this->assertDatabaseCount('pos_cash_movements', 0);
        $this->assertDatabaseCount('pos_orders', 0);
        $this->assertDatabaseHas('pos_products', ['id' => $p->id, 'stock_milli' => 0, 'reserved_milli' => 0]);
    }

    public function test_storefront_delivery_settings_are_staff_only_versioned_and_default_paused(): void
    {
        config(['storefront.checkout_enabled' => true]);
        $path = '/api/pos/online-checkout';
        $make = ['city' => 'Test City', 'area' => 'Example East', 'fee_minor' => 12550, 'estimate' => '1 to 2 days', 'active' => true];
        $this->getJson('/api/store/checkout/status')->assertOk()->assertJsonPath('enabled', true)
            ->assertJsonPath('accepting_orders', false)->assertJsonCount(0, 'delivery_zones');
        $this->postJson($path.'/zones', $make + ['revision' => 1])->assertUnauthorized();
        $staff = User::create(['name' => 'Test Manager', 'email' => 'zones@example.test', 'password' => 'fixture-staff-secret']);
        $this->actingAs($staff)->putJson($path.'/settings', ['revision' => 1, 'accepting_orders' => true])->assertUnprocessable();
        $zone = $this->postJson($path.'/zones', $make + ['revision' => 1])->assertOk()->assertJsonPath('revision', 2)->json('zones.0.id');
        $this->postJson($path.'/zones', $make + ['revision' => 2])->assertUnprocessable();
        $this->putJson($path.'/settings', ['revision' => 1, 'accepting_orders' => true])->assertConflict();
        $this->putJson($path.'/settings', ['revision' => 2, 'accepting_orders' => true])->assertOk()->assertJsonPath('accepting_orders', true);
        $this->getJson('/api/store/checkout/status')->assertJsonPath('delivery_zones.0.fee_minor', 12550)->assertJsonPath('delivery_zones.0.id', $zone);
        $this->putJson($path.'/zones/'.$zone, array_replace($make, ['revision' => 3, 'active' => false]))
            ->assertOk()->assertJsonPath('accepting_orders', false);
        $this->getJson('/api/store/checkout/status')->assertJsonCount(0, 'delivery_zones')->assertJsonPath('accepting_orders', false);
        $this->app->instance('env', 'production');
        $this->getJson('/api/store/checkout/status')->assertJsonPath('enabled', false);
    }

    public function test_storefront_delivery_zone_reprices_before_stock_and_pause_preserves_original_order(): void
    {
        $this->enable();
        $p = $this->item();
        $p->forceFill(['stock_milli' => 2000])->save();
        $token = $this->shop();
        $this->withToken($token)->putJson('/api/store/customer/address', [
            'recipient' => 'Buyer', 'phone' => '03000000000', 'address_line' => '12 Fixture Lane', 'zone_id' => 1000,
        ])->assertUnprocessable()->assertJsonValidationErrors('zone_id');
        $quote = $this->quote($token, $p);
        $old = ['attempt_id' => (string) Str::uuid(), 'quote_token' => $quote['quote_token']];
        $staff = User::create(['name' => 'Test Manager', 'email' => 'pause@example.test', 'password' => 'fixture-staff-secret']);
        $settings = '/api/pos/online-checkout/settings';
        $store = '/api/store/orders';
        $this->actingAs($staff)->putJson('/api/pos/online-checkout/zones/1', [
            'revision' => 1, 'city' => 'Test City', 'area' => 'Fixture Area', 'fee_minor' => 15000,
            'estimate' => 'Next day', 'active' => true,
        ])->assertOk();
        $this->postJson($store, $old)->assertConflict();
        $this->assertDatabaseCount('store_orders', 0);
        $this->assertDatabaseCount('pos_online_stock_holds', 0);
        $quote = $this->quote($token, $p);
        $this->assertSame(15000, $quote['delivery_fee_minor']);
        $this->assertSame('Next day', $quote['address']['delivery_estimate']);
        $body = ['attempt_id' => (string) Str::uuid(), 'quote_token' => $quote['quote_token']];
        $id = $this->postJson($store, $body)->assertCreated()->json('order.reference');
        $fresh = $this->quote($token, $p);
        $this->putJson($settings, ['revision' => 2, 'accepting_orders' => false])->assertOk();
        $this->getJson('/api/store/checkout/status')->assertJsonPath('enabled', true)->assertJsonPath('accepting_orders', false);
        $this->getJson('/api/store/customer/session')->assertJsonPath('customer.name', 'Shopper');
        $this->postJson($store, $body)->assertOk()->assertJsonPath('order.reference', $id)->assertJsonPath('order.delivery_fee_minor', 15000);
        $this->getJson($store.'/attempts/'.$body['attempt_id'])->assertJsonPath('order.reference', $id);
        $this->postJson($store, ['attempt_id' => (string) Str::uuid(), 'quote_token' => $fresh['quote_token']])->assertConflict();
        $this->postJson('/api/store/checkout/quote', ['items' => [
            ['product_id' => $p->id, 'quantity' => 1, 'expected_price_minor' => 24000],
        ]])->assertConflict();
        $this->assertDatabaseCount('pos_online_stock_holds', 1);
        $this->getJson($store)->assertJsonCount(1, 'orders');
        $this->postJson('/api/pos/online-orders/'.$id.'/status', ['status' => 'confirmed'])->assertOk();
        $this->postJson('/api/pos/online-orders/'.$id.'/status', ['status' => 'packed'])->assertOk();
        $this->postJson('/api/pos/online-orders/'.$id.'/status', ['status' => 'dispatched'])->assertOk();
        $this->assertDatabaseHas('pos_products', ['id' => $p->id, 'stock_milli' => 1000, 'reserved_milli' => 0]);
    }

    public function test_storefront_delivery_disabled_area_cannot_create_a_hold_and_saved_quote_terms_do_not_mutate(): void
    {
        $this->enable();
        $p = $this->item();
        $p->forceFill(['stock_milli' => 2000])->save();
        $token = $this->shop();
        $quote = $this->quote($token, $p);
        $body = ['attempt_id' => (string) Str::uuid(), 'quote_token' => $quote['quote_token']];
        $id = $this->postJson('/api/store/orders', $body)->assertCreated()->json('order.reference');
        $next = $this->quote($token, $p);
        DB::table('store_delivery_zones')->where('id', 1)->update(['active' => false, 'fee_minor' => 999, 'area' => 'Renamed']);
        $this->postJson('/api/store/orders', ['attempt_id' => (string) Str::uuid(), 'quote_token' => $next['quote_token']])->assertConflict();
        $this->getJson('/api/store/orders/'.$id)->assertJsonPath('order.address.area', 'Fixture Area')->assertJsonPath('order.delivery_fee_minor', 5000);
        $this->assertDatabaseCount('pos_online_stock_holds', 1);
    }

    public function test_storefront_release_rehearsal_last_pack_reaches_courier_settlement(): void
    {
        $this->enable();
        $product = $this->item();
        $buyer = $this->shop();
        $quote = $this->quote($buyer, $product);
        $request = ['attempt_id' => (string) Str::uuid(), 'quote_token' => $quote['quote_token']];
        $reference = $this->postJson('/api/store/orders', $request)->assertCreated()
            ->assertJsonPath('order.total_minor', 29000)->json('order.reference');
        $this->postJson('/api/store/orders', $request)->assertOk()->assertJsonPath('order.reference', $reference);
        $this->assertDatabaseCount('store_orders', 1);
        $this->assertDatabaseHas('pos_products', ['id' => $product->id, 'stock_milli' => 1000, 'reserved_milli' => 1000]);

        $this->flushHeaders();
        $this->actingAs(User::create(['name' => 'QA manager', 'email' => 'qa-manager@example.test', 'password' => 'fixture-manager-only']));
        $path = '/api/pos/online-orders/'.$reference;
        $sale = ['request_id' => (string) Str::uuid(), 'payment_method' => 'cash', 'cash_received_minor' => 24000,
            'lines' => [['sku' => $product->sku, 'qty' => 1, 'price_minor' => 24000, 'discount' => 0]]];
        $this->postJson('/api/pos/checkout', $sale)->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->getJson('/api/pos/online-orders?status=pending&reference='.substr($reference, 0, 8))
            ->assertOk()->assertJsonPath('data.0.reference', $reference);
        foreach (['confirmed', 'packed'] as $status) {
            $this->postJson($path.'/status', ['status' => $status])->assertOk()->assertJsonPath('order.status', $status);
        }
        $this->assertDatabaseHas('pos_products', ['id' => $product->id, 'stock_milli' => 1000, 'reserved_milli' => 1000]);
        $dispatch = ['status' => 'dispatched', 'courier' => 'QA courier', 'tracking_reference' => 'STAGING-ONLY-42', 'tracking_verified' => true];
        $this->postJson($path.'/status', $dispatch)->assertOk();
        $this->postJson($path.'/status', $dispatch)->assertOk();
        $this->assertDatabaseHas('pos_products', ['id' => $product->id, 'stock_milli' => 0, 'reserved_milli' => 0]);
        $this->assertSame(1, DB::table('pos_stock_movements')->where('store_order_id', $reference)->count());
        $this->postJson($path.'/status', ['status' => 'delivered'])->assertOk()->assertJsonPath('order.status', 'delivered');
        $this->postJson($path.'/resolutions/collection', ['collected_minor' => 29000])->assertOk();
        $remittance = ['reference' => 'QA-REMIT-1', 'cash_minor' => 28000, 'fee_minor' => 1000, 'tax_minor' => 0];
        foreach ([1, 2] as $_retry) {
            $this->postJson($path.'/resolutions/settlement', $remittance)->assertOk()
                ->assertJsonPath('order.resolution.cod.received_minor', 28000)
                ->assertJsonPath('order.resolution.cod.fee_minor', 1000)
                ->assertJsonPath('order.resolution.cod.due_minor', 0);
        }
        $this->assertDatabaseCount('store_order_resolutions', 2);
        $this->assertDatabaseCount('pos_orders', 0);
        $this->assertDatabaseCount('pos_cash_movements', 0);
        $this->withToken($buyer)->getJson('/api/store/orders/'.$reference)->assertOk()
            ->assertJsonPath('order.status', 'delivered')->assertJsonPath('order.shipment.tracking_reference', 'STAGING-ONLY-42');
        fwrite(STDOUT, "\n[QA] One pack, one order, one dispatch movement; PKR 290 collected, 280 received, 10 fee, 0 due; counter cash untouched.\n");
    }
}
