<?php

namespace Tests\Feature;

use App\Models\PosProduct;
use App\Models\User;
use App\Services\PosOnlineStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StorefrontCatalogTest extends TestCase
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

    public function test_storefront_publish_uses_sale_price_and_only_public_fields(): void
    {
        $this->seed();
        $actor = User::create(['name' => 'Catalog manager', 'email' => 'catalog-manager@example.test', 'password' => 'fixture-password']);
        $path = '/api/store/catalog';
        $product = PosProduct::whereHas('unit', fn ($q) => $q->where('quantity_precision', 0))->firstOrFail();
        $weighted = PosProduct::whereHas('unit', fn ($q) => $q->where('quantity_precision', '>', 0))->firstOrFail();
        $body = ['name' => $product->name, 'category_id' => $product->category_id, 'unit_id' => $product->unit_id,
            'internal_code' => $product->internal_code, 'price_minor' => 45900, 'retail_price_minor' => 50000,
            'online_published' => true, 'online_description' => 'A customer-facing description.'];
        $manage = '/api/pos/management/products/'.$product->id;
        $this->getJson($path)->assertOk()->assertJsonCount(0, 'products')->assertHeaderMissing('Set-Cookie');
        $this->putJson($manage, $body)->assertUnauthorized();
        $this->actingAs($actor)->putJson('/api/pos/management/products/'.$weighted->id, array_replace($body, [
            'internal_code' => $weighted->internal_code, 'unit_id' => $weighted->unit_id,
        ]))->assertUnprocessable()->assertJsonValidationErrors('online_published');
        $this->actingAs($actor)->putJson($manage, $body)->assertOk()->assertJsonPath('online_published', true);
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'products')->assertExactJson(['products' => [[
            'id' => $product->id, 'name' => $product->name, 'category' => $product->category->name, 'unit' => $product->unit->name,
            'description' => 'A customer-facing description.', 'price_minor' => 45900, 'available' => $product->stock_milli >= 1000,
            'image_url' => null,
        ]]]);
        $this->putJson($manage, array_replace($body, ['online_published' => false]))->assertOk();
        $this->getJson($path)->assertJsonCount(0, 'products');
    }

    public function test_storefront_browse_and_item_lookup_are_bounded_and_use_published_stock(): void
    {
        $this->seed();
        $rows = PosProduct::whereHas('unit', fn ($q) => $q->where('quantity_precision', 0))->orderBy('id')->take(4)->get();
        [$first, $second, $third, $hidden] = $rows->all();
        foreach ([$first, $second, $third, $hidden] as $i => $product) {
            $product->forceFill([
                'name' => ['QA Daal 10% Pack', 'QA Daal 100 Pack', 'QA Rice', 'QA Daal Hidden'][$i],
                'category_id' => $first->category_id,
                'online_published' => $i < 3,
                'is_active' => true,
                'sort_order' => $i,
                'stock_milli' => 1000,
                'reserved_milli' => $i === 0 ? 1000 : 0,
            ])->save();
        }
        $path = '/api/store/catalog';
        $this->getJson($path.'?view=browse&q=daal&limit=1&page=2')->assertOk()
            ->assertJsonPath('total', 2)->assertJsonPath('pages', 2)->assertJsonPath('page', 2)
            ->assertJsonPath('products.0.id', $second->id)->assertJsonPath('categories.0.count', 3);
        $this->getJson($path.'?'.http_build_query(['view' => 'browse', 'q' => '10% Pack']))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('products.0.available', false)
            ->assertJsonMissingPath('products.0.reserved_milli');
        $this->getJson($path.'?view=items&ids='.$first->id.','.$hidden->id)
            ->assertOk()->assertJsonCount(1, 'products')->assertJsonPath('products.0.id', $first->id);
        $this->getJson($path.'?view=items')->assertOk()->assertJsonCount(0, 'products');
        $this->getJson($path.'?view=browse&limit=49')->assertUnprocessable();
    }

    public function test_storefront_holds_do_not_move_physical_stock_and_block_register_and_adjustments(): void
    {
        $this->seed();
        $actor = User::create(['name' => 'Stock manager', 'email' => 'stock-manager@example.test', 'password' => 'fixture-password']);
        $this->actingAs($actor);
        $product = PosProduct::whereHas('unit', fn ($q) => $q->where('quantity_precision', 0))->firstOrFail();
        $product->forceFill(['online_published' => true, 'stock_milli' => 5000, 'stock_value_minor' => null])->save();
        $hold = (string) Str::uuid();
        PosOnlineStock::reserve($hold, [$product->id => 2000]);
        PosOnlineStock::reserve($hold, [$product->id => 2000]);
        $this->assertDatabaseHas('pos_products', ['id' => $product->id, 'stock_milli' => 5000, 'reserved_milli' => 2000]);
        $this->assertDatabaseCount('pos_online_stock_holds', 1);
        $row = collect($this->getJson('/api/pos/catalog')->assertOk()->json('products'))->firstWhere('sku', $product->sku);
        $this->assertSame(3000, $row['stock_milli']);
        $this->assertDatabaseMissing('pos_stock_movements', ['product_id' => $product->id, 'type' => 'sale']);

        $this->deleteJson('/api/pos/management/products/'.$product->id)->assertUnprocessable();
        $this->postJson('/api/pos/inventory/'.$product->id.'/movements', [
            'type' => 'adjustment', 'request_id' => (string) Str::uuid(), 'quantity' => -4, 'reason' => 'Fixture count',
        ])->assertUnprocessable()->assertJsonValidationErrors('quantity');

        $sale = ['request_id' => (string) Str::uuid(), 'payment_method' => 'cash', 'cash_received_minor' => 999999,
            'lines' => [['sku' => $product->sku, 'qty' => 4, 'price_minor' => $product->price_minor, 'discount' => 0]]];
        $this->postJson('/api/pos/checkout', $sale)->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $sale['lines'][0]['qty'] = 3;
        $sale['request_id'] = (string) Str::uuid();
        $this->postJson('/api/pos/checkout', $sale)->assertSuccessful();
        $this->assertDatabaseHas('pos_products', ['id' => $product->id, 'stock_milli' => 2000, 'reserved_milli' => 2000]);
        $this->getJson('/api/store/catalog')->assertJsonPath('products.0.available', false);

        PosOnlineStock::release($hold);
        PosOnlineStock::release($hold);
        $this->assertDatabaseHas('pos_products', ['id' => $product->id, 'stock_milli' => 2000, 'reserved_milli' => 0]);
        $this->getJson('/api/store/catalog')->assertJsonPath('products.0.available', true);
        $this->expectException(ValidationException::class);
        PosOnlineStock::reserve($hold, [$product->id => 2000]);
    }

    public function test_storefront_serves_only_reencoded_published_product_images(): void
    {
        if (! function_exists('imagejpeg')) {
            $this->markTestSkipped('PHP GD is unavailable.');
        }
        $this->seed();
        Storage::fake('local');
        $file = 'pos-product-images/'.str_repeat('a', 40).'.png';
        $canvas = imagecreatetruecolor(900, 640);
        ob_start();
        imagepng($canvas);
        $original = ob_get_clean()."\nprivate-metadata-fixture";
        Storage::disk('local')->put($file, $original);
        $product = PosProduct::whereHas('unit', fn ($q) => $q->where('quantity_precision', 0))->firstOrFail();
        $product->forceFill(['image_path' => $file, 'online_published' => true])->save();
        $public = $this->getJson('/api/store/catalog')->assertOk()->json('products.0.image_url');
        $this->assertNotNull($public);
        $image = $this->get($public)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->getContent();
        $this->assertStringNotContainsString('private-metadata-fixture', $image);
        $this->assertSame(640, getimagesizefromstring($image)[0]);
        $this->getJson($product->image_url)->assertUnauthorized();
        $product->update(['online_published' => false]);
        $this->get($public)->assertNotFound();
    }
}
