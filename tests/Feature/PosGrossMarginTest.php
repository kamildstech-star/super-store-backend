<?php

namespace Tests\Feature;

use App\Models\PosOrder;
use App\Models\PosProduct;
use App\Models\PosSupplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosGrossMarginTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as private runTestMigrations;
    }

    public function refreshDatabase(): void
    {
        $database = $this->app['db']->connection()->getDatabaseName();
        $driver = config('database.default');
        if (! ($driver === 'sqlite' && $database === ':memory:')
            && ! ($driver === 'mysql' && str_ends_with($database, '_test'))) {
            throw new \RuntimeException('Use in-memory SQLite or a dedicated MySQL database ending in _test.');
        }
        $this->runTestMigrations();
    }

    private function loginForStock(): PosProduct
    {
        $this->seed();
        $this->actingAs(User::create(['name' => 'Cost test operator', 'email' => 'cost@example.test', 'password' => 'fixture-password']));
        $this->travelTo(CarbonImmutable::parse('2026-11-29 18:59:59', 'UTC'));

        return PosProduct::where('sku', 'MIN-01')->firstOrFail();
    }

    private function receiveStock(PosProduct $product, int $quantity, int $unitCost): void
    {
        $supplier = PosSupplier::firstOrCreate(['name' => 'Test supplier']);
        $this->postJson('/api/pos/purchases', [
            'request_id' => (string) Str::uuid(), 'supplier_id' => $supplier->id,
            'lines' => [['product_id' => $product->id, 'unit_id' => $product->unit_id,
                'quantity_milli' => $quantity, 'unit_cost_minor' => $unitCost]],
        ])->assertCreated();
    }

    private function sale(PosProduct $product, int $qty, int $price = 5000): array
    {
        return [
            'request_id' => (string) Str::uuid(), 'payment_method' => 'cash', 'cash_received_minor' => $qty * $price,
            'lines' => [['sku' => $product->sku, 'qty' => $qty, 'price_minor' => $price, 'discount' => 0]],
        ];
    }

    private function refund(int $order, bool $restock): array
    {
        $path = "/api/pos/orders/$order";
        $lines = [['line' => 0, 'qty_milli' => 1000, 'restock' => $restock]];
        $quote = $this->postJson("$path/refund-preview", compact('lines'))->assertOk()->json('quote');
        $request = ['reason' => 'Fixture return', 'request_id' => (string) Str::uuid(), 'quote' => $quote, 'lines' => $lines];

        return [$this->postJson("$path/refunds", $request)->assertCreated()->json(), $request];
    }

    public function test_weighted_cost_pools_snapshots_and_partial_refunds_reconcile_across_midnight(): void
    {
        $product = $this->loginForStock();
        $this->receiveStock($product, 1000, 1002);
        $this->receiveStock($product, 2000, 2000);
        $this->assertSame(5002, $product->fresh()->stock_value_minor);

        $draft = $this->postJson('/api/pos/orders', $this->sale($product, 1))->assertCreated()->json();
        $this->assertArrayNotHasKey('cost_minor', $draft['lines'][0]);
        $sale = $this->sale($product, 3);
        $placed = $this->postJson('/api/pos/checkout', $sale)->assertCreated()->assertJsonPath('lines.0.cost_minor', 5002)->json();
        $this->assertSame(0, $product->fresh()->stock_value_minor);

        $this->travelTo(CarbonImmutable::parse('2026-11-29 19:00:00', 'UTC'));
        $this->receiveStock($product, 1000, 9000);
        $this->postJson('/api/pos/checkout', $sale)->assertOk()
            ->assertJsonPath('lines.0.cost_minor', 5002)->assertJsonPath('id', $placed['id']);
        $this->assertSame(9000, $product->fresh()->stock_value_minor);

        [$refund, $request] = $this->refund($placed['id'], true);
        $this->assertSame(1667, $refund['lines'][0]['cost_reversal_minor']);
        $this->assertSame(10667, $product->fresh()->stock_value_minor);
        $this->postJson('/api/pos/orders/'.$placed['id'].'/refunds', $request)->assertOk()->assertJsonPath('id', $refund['id']);
        $this->assertSame(10667, $product->fresh()->stock_value_minor);
        [$bad] = $this->refund($placed['id'], false);
        $this->assertSame(0, $bad['lines'][0]['cost_reversal_minor']);
        [$last] = $this->refund($placed['id'], true);
        $this->assertSame(1668, $last['lines'][0]['cost_reversal_minor']);
        $this->assertSame(12335, $product->fresh()->stock_value_minor);

        $this->getJson('/api/pos/reports/sales?period=yesterday')->assertOk()->assertJsonPath('margin.complete', true)
            ->assertJsonPath('margin.costed_net_revenue_minor', '15000')->assertJsonPath('margin.net_cogs_minor', '5002')
            ->assertJsonPath('margin.gross_margin_minor', '9998')->assertJsonPath('margin.gross_margin_bps', '6665')->assertJsonPath('summary.order_count', 1);
        $this->getJson('/api/pos/reports/sales?kind=refunds')->assertOk()->assertJsonPath('margin.complete', true)
            ->assertJsonPath('margin.costed_net_revenue_minor', '-15000')->assertJsonPath('margin.net_cogs_minor', '-3335')
            ->assertJsonPath('margin.gross_margin_minor', '-11665');
        $this->getJson('/api/pos/reports/sales?period=custom&from=2026-11-29&to=2026-11-30')
            ->assertOk()->assertJsonPath('margin.gross_margin_minor', '-1667');
    }

    public function test_unknown_stock_needs_verified_baseline_and_never_rewrites_earlier_sales(): void
    {
        $product = $this->loginForStock();
        $product->forceFill(['stock_milli' => 4000])->save();
        $path = '/api/pos/inventory/'.$product->id.'/cost-baseline';
        $body = ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'total_minor' => 12001,
            'evidence' => 'Count sheet 55 + invoices 101/102', 'verified' => true];
        $this->postJson($path, array_replace($body, ['verified' => false]))->assertUnprocessable();
        $previous = $this->postJson('/api/pos/checkout', $this->sale($product, 1))
            ->assertCreated()->assertJsonPath('lines.0.cost_minor', null)->json('id');
        $this->receiveStock($product, 1000, 1000);
        $this->assertNull($product->fresh()->stock_value_minor);
        $this->postJson($path, $body)->assertConflict();
        $body['expected_revision'] = $product->fresh()->cost_revision;
        $valuation = $this->postJson($path, $body)->assertCreated()->assertJsonPath('type', 'valuation')
            ->assertJsonPath('delta_milli', 0)->assertJsonPath('cost_minor', 12001)->json('id');
        $this->assertSame(4000, $product->fresh()->stock_milli);
        $this->postJson($path, $body)->assertOk()->assertJsonPath('id', $valuation);
        $this->postJson($path, array_replace($body, ['total_minor' => 10000]))->assertConflict();
        $this->postJson('/api/pos/checkout', $this->sale($product, 2))->assertCreated()->assertJsonPath('lines.0.cost_minor', 6001);
        $this->assertSame(6000, $product->fresh()->stock_value_minor);
        [$legacyRefund] = $this->refund($previous, true);
        $this->assertNull($legacyRefund['lines'][0]['cost_reversal_minor']);
        $this->assertNull($product->fresh()->stock_value_minor);
        $this->postJson('/api/pos/checkout', $this->sale($product, 3))->assertCreated()->assertJsonPath('lines.0.cost_minor', null);
        $this->assertSame(0, $product->fresh()->stock_value_minor);
        $this->receiveStock($product, 1000, 0);
        $this->postJson('/api/pos/checkout', $this->sale($product, 1))->assertCreated()->assertJsonPath('lines.0.cost_minor', 0);
        $this->getJson('/api/pos/reports/sales')->assertOk()->assertJsonPath('margin.complete', false)
            ->assertJsonPath('margin.unresolved_events', 3)->assertJsonPath('margin.unresolved_net_revenue_minor', '15000')
            ->assertJsonPath('margin.costed_net_revenue_minor', '15000')->assertJsonPath('margin.gross_margin_minor', '8999');
        $this->assertNull(PosOrder::findOrFail($previous)->lines[0]['cost_minor']);
        $this->assertDatabaseHas('pos_stock_movements', ['id' => $valuation, 'reason' => $body['evidence']]);
    }

    public function test_draft_finalization_costs_known_lines_only_after_damage_and_later_receiving(): void
    {
        $product = $this->loginForStock();
        $unknown = PosProduct::where('sku', 'COL-02')->firstOrFail();
        $unknown->forceFill(['stock_milli' => 3000])->save();
        $this->receiveStock($product, 2000, 1000);
        $sale = $this->sale($product, 1);
        $sale['lines'][] = ['sku' => $unknown->sku, 'qty' => 1, 'price_minor' => 7000, 'discount' => 50];
        $sale['cash_received_minor'] = 8500;
        $draft = $this->postJson('/api/pos/orders', ['request_id' => $sale['request_id'], 'lines' => $sale['lines']])
            ->assertCreated()->json();
        $this->receiveStock($product, 2000, 2000);
        $this->postJson('/api/pos/inventory/'.$product->id.'/movements', [
            'request_id' => (string) Str::uuid(), 'type' => 'damage', 'quantity' => 1, 'reason' => 'Fixture damage',
        ])->assertCreated()->assertJsonPath('cost_minor', 1500)->assertJsonPath('stock_value_after_minor', 4500);
        $this->postJson('/api/pos/orders/'.$draft['id'].'/checkout', $sale + [
            'checkout_id' => (string) Str::uuid(), 'revision' => $draft['revision'],
        ])->assertOk()->assertJsonPath('lines.0.cost_minor', 1500)->assertJsonPath('lines.1.cost_minor', null);
        $this->assertSame(3000, $product->fresh()->stock_value_minor);
        $this->getJson('/api/pos/reports/sales')->assertOk()
            ->assertJsonPath('margin.unresolved_events', 1)->assertJsonPath('margin.costed_net_revenue_minor', '5000')
            ->assertJsonPath('margin.unresolved_net_revenue_minor', '3500')->assertJsonPath('margin.gross_margin_minor', '3500');
    }

    public function test_historical_sales_without_snapshots_are_not_reported_with_zero_cost(): void
    {
        $product = $this->loginForStock();
        $this->receiveStock($product, 2000, 1500);
        $order = $this->postJson('/api/pos/checkout', $this->sale($product, 1))->assertCreated()->json('id');
        $saved = PosOrder::findOrFail($order);
        $lines = $saved->lines;
        unset($lines[0]['cost_minor']);
        $saved->forceFill(['lines' => $lines, 'costed_revenue_minor' => null, 'cogs_minor' => null, 'uncosted_lines' => null])->save();
        $this->getJson('/api/pos/reports/sales')->assertOk()->assertJsonPath('margin.complete', false)
            ->assertJsonPath('margin.unresolved_events', 1)->assertJsonPath('margin.costed_net_revenue_minor', '0')
            ->assertJsonPath('margin.unresolved_net_revenue_minor', '5000')->assertJsonPath('summary.net_sales_minor', '5000');
    }
}
