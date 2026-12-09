<?php

namespace Tests\Feature;

use App\Models\PosOrder;
use App\Models\PosProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosCashOperationsTest extends TestCase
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

    private function cashier(string $email = 'counter@example.test'): User
    {
        return User::create(['name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => 'fixture-password']);
    }

    private function cashSale(int $price, int $qty = 1, int $discount = 0, ?int $shift = null): array
    {
        return [
            'request_id' => (string) Str::uuid(), 'payment_method' => 'cash', 'cash_session_id' => $shift,
            'cash_received_minor' => 100000,
            'lines' => [['sku' => 'MIN-01', 'qty' => $qty, 'price_minor' => $price, 'discount' => $discount]],
        ];
    }

    private function draftRefund(int $order, int $milli = 1000, bool $restock = false, ?int $shift = null): array
    {
        $lines = [['line' => 0, 'qty_milli' => $milli, 'restock' => $restock]];
        $quote = $this->postJson("/api/pos/orders/$order/refund-preview", compact('lines'))->assertOk()->json();

        return [[
            'request_id' => (string) Str::uuid(), 'reason' => 'Item returned', 'quote' => $quote['quote'],
            'cash_session_id' => $shift, 'lines' => $lines,
        ], $quote['total_minor']];
    }

    public function test_cash_recovery_locates_the_original_movement_and_preserves_exactly_one_balance_change(): void
    {
        $path = '/api/pos/cash-recovery';
        $this->getJson($path)->assertUnauthorized();
        $actor = $this->cashier();
        $other = $this->cashier('other@example.test');
        $this->actingAs($actor);
        $shift = $this->postJson('/api/pos/cash-drawer/open', [
            'request_id' => (string) Str::uuid(), 'opening_minor' => 100000,
        ])->assertCreated()->json('id');

        $key = (string) Str::uuid();
        $attempt = ['id' => $key, 'kind' => 'move', 'target_id' => $shift];
        $this->postJson($path, $attempt)->assertOk()->assertJsonPath('attempt.state', 'pending');
        $this->postJson($path, array_replace($attempt, ['id' => (string) Str::uuid()]))
            ->assertOk()->assertJsonPath('attempt.id', $key);
        $this->actingAs($other)->getJson($path.'/'.$key)->assertNotFound();
        $this->postJson($path.'/'.$key, ['action' => 'close'])->assertNotFound();
        $this->getJson($path)->assertJsonPath('attempt', null);

        $move = ['request_id' => $key, 'amount_minor' => 5000, 'kind' => 'in', 'reason' => 'Fixture change float'];
        $movements = "/api/pos/cash-drawer/$shift/movements";
        $id = $this->actingAs($actor)->postJson($movements, $move)->assertCreated()->json('id');
        $this->getJson($path)->assertJsonPath('attempt.state', 'committed')->assertJsonPath('attempt.result.id', $id);
        $this->postJson($path.'/'.$key, ['action' => 'close'])->assertJsonPath('attempt.result.id', $id);
        $this->postJson($movements, $move)->assertOk()->assertJsonPath('id', $id);
        $this->postJson($movements, array_replace($move, ['amount_minor' => 5100]))->assertConflict();
        $this->assertDatabaseCount('pos_cash_movements', 1);
        $this->getJson('/api/pos/cash-drawer')->assertJsonPath('active.expected_minor', '105000');
        $this->postJson($path.'/'.$key, ['action' => 'acknowledge'])->assertJsonPath('attempt.state', 'committed');
        $this->getJson($path)->assertJsonPath('attempt', null);
        $this->getJson($path.'/'.$key)->assertJsonPath('attempt.result.id', $id);
    }

    public function test_fenced_and_stale_cash_references_cannot_post_later(): void
    {
        $actor = $this->cashier();
        $this->actingAs($actor);
        $recovery = '/api/pos/cash-recovery';
        $opening = (string) Str::uuid();
        $this->postJson($recovery, ['id' => $opening, 'kind' => 'open', 'target_id' => null])
            ->assertOk()->assertJsonPath('attempt.state', 'pending');
        $this->postJson($recovery.'/'.$opening, ['action' => 'close'])->assertJsonPath('attempt.state', 'closed');
        $this->postJson('/api/pos/cash-drawer/open', ['request_id' => $opening, 'opening_minor' => 100000])->assertConflict();
        $this->postJson('/api/pos/cash-drawer/open', ['request_id' => strtoupper($opening), 'opening_minor' => 100000])->assertConflict();
        $this->assertDatabaseCount('pos_cash_sessions', 0);
        $shift = $this->postJson('/api/pos/cash-drawer/open', [
            'request_id' => (string) Str::uuid(), 'opening_minor' => 100000,
        ])->assertCreated()->json('id');
        $key = (string) Str::uuid();
        $this->postJson($recovery, ['id' => $key, 'kind' => 'close', 'target_id' => $shift])->assertOk();
        $this->postJson("/api/pos/cash-drawer/$shift/movements", [
            'request_id' => (string) Str::uuid(), 'kind' => 'in', 'amount_minor' => 5000, 'reason' => 'Fixture change float',
        ])->assertCreated();
        $payload = ['request_id' => $key, 'counted_minor' => 100000, 'revision' => 0];
        $this->postJson("/api/pos/cash-drawer/$shift/close", $payload)->assertConflict();
        $this->getJson($recovery.'/'.$key)->assertJsonPath('attempt.state', 'closed')
            ->assertJsonPath('attempt.message', 'Cash activity changed the expected balance. Review the refreshed drawer and count again.');
        $this->getJson($recovery)->assertJsonPath('attempt', null);
        $this->postJson("/api/pos/cash-drawer/$shift/close", array_replace($payload, ['revision' => 1]))->assertConflict();
        $this->getJson('/api/pos/cash-drawer')->assertJsonPath('active.expected_minor', '105000');
    }

    public function test_refund_recovery_keeps_the_original_receipt_and_rejects_stale_drawer(): void
    {
        $this->seed();
        $this->actingAs($this->cashier());
        PosProduct::where('sku', 'MIN-01')->firstOrFail()->forceFill(['stock_milli' => 9000])->save();
        $open = fn () => $this->postJson('/api/pos/cash-drawer/open', [
            'request_id' => (string) Str::uuid(), 'opening_minor' => 100000,
        ])->assertCreated()->json('id');
        $firstShift = $open();
        $id = $this->postJson('/api/pos/checkout', $this->cashSale(10000, 2, 0, $firstShift))->assertCreated()->json('id');
        [$stale] = $this->draftRefund($id, 1000, false, $firstShift);
        $path = '/api/pos/cash-recovery';
        $this->postJson($path, ['id' => $stale['request_id'], 'kind' => 'refund', 'target_id' => $id])->assertOk();
        $this->postJson("/api/pos/cash-drawer/$firstShift/close", [
            'request_id' => (string) Str::uuid(), 'counted_minor' => 120000, 'revision' => 1,
        ])->assertOk();
        $shift = $open();
        $this->postJson("/api/pos/orders/$id/refunds", $stale)->assertConflict();
        $this->getJson($path.'/'.$stale['request_id'])->assertJsonPath('attempt.state', 'closed');
        $this->assertDatabaseCount('pos_refunds', 0);
        [$fresh] = $this->draftRefund($id, 1000, true, $shift);
        $key = $fresh['request_id'];
        $this->postJson($path, ['id' => $key, 'kind' => 'refund', 'target_id' => $id])->assertOk();
        $refund = $this->postJson("/api/pos/orders/$id/refunds", $fresh)->assertCreated()->json();
        $this->getJson($path)->assertJsonPath('attempt.state', 'committed')->assertJsonPath('attempt.result.id', $refund['id'])
            ->assertJsonPath('attempt.result.lines.0.restock', true)
            ->assertJsonPath('attempt.result.cash_session_id', $shift);
        $this->postJson($path.'/'.$key, ['action' => 'close'])->assertJsonPath('attempt.result.id', $refund['id']);
        $this->postJson("/api/pos/orders/$id/refunds", $fresh)->assertOk()->assertExactJson($refund);
        $this->assertDatabaseCount('pos_refunds', 1);
        $this->getJson('/api/pos/cash-drawer')->assertJsonPath('active.refunds_minor', '10000');
    }

    public function test_order_references_reset_at_pakistan_midnight_and_remain_stable(): void
    {
        $this->seed();
        $first = $this->cashier();
        $second = $this->cashier('other@example.test');
        $product = PosProduct::where('sku', 'MIN-01')->firstOrFail();
        $product->forceFill(['stock_milli' => 10000])->save();
        $path = '/api/pos/orders';
        $legacy = PosOrder::create([
            'user_id' => $first->id, 'request_id' => (string) Str::uuid(), 'cashier' => $first->name,
            'line_count' => 0, 'total_minor' => 0, 'lines' => [],
        ]);
        $this->actingAs($first)->getJson($path.'/'.$legacy->id)
            ->assertJsonPath('reference', '#001')->assertJsonPath('business_date', null);

        $this->travelTo(now()->parse('2026-11-27 18:59:59', 'UTC'));
        $opened = $this->cashSale(10000);
        $sale = $this->postJson('/api/pos/checkout', $opened)->assertCreated()
            ->assertJsonPath('reference', '#0001')->assertJsonPath('daily_number', 1)
            ->assertJsonPath('business_date', '2026-11-27')->json();
        $park = ['request_id' => (string) Str::uuid(), 'lines' => $opened['lines']];
        $draft = $this->actingAs($second)->postJson($path, $park)->assertCreated()
            ->assertJsonPath('reference', '#0002')->assertJsonPath('business_date', '2026-11-27')->json();

        $this->travelTo(now()->parse('2026-11-27 19:00:00', 'UTC'));
        $this->actingAs($first)->postJson('/api/pos/checkout', $opened)->assertOk()
            ->assertJsonPath('id', $sale['id'])->assertJsonPath('reference', '#0001')
            ->assertJsonPath('business_date', '2026-11-27');
        $this->actingAs($second)->postJson($path, $park)->assertOk()
            ->assertJsonPath('id', $draft['id'])->assertJsonPath('reference', '#0002');

        // Validation rolls back the order and its counter together.
        $bad = $this->cashSale(10000);
        $bad['cash_received_minor'] = 1;
        $this->postJson('/api/pos/checkout', $bad)->assertUnprocessable();
        $today = $this->postJson('/api/pos/checkout', $this->cashSale(10000))->assertCreated()
            ->assertJsonPath('reference', '#0001')->assertJsonPath('business_date', '2026-11-28')->json();
        $this->assertNotSame($sale['id'], $today['id']);
        $checkout = $this->cashSale(10000) + ['checkout_id' => (string) Str::uuid(), 'revision' => $draft['revision']];
        $this->postJson($path.'/'.$draft['id'].'/checkout', $checkout)->assertOk()
            ->assertJsonPath('reference', '#0002')->assertJsonPath('business_date', '2026-11-27');
        $this->postJson($path, ['request_id' => (string) Str::uuid(), 'lines' => $opened['lines']])
            ->assertCreated()->assertJsonPath('reference', '#0002')->assertJsonPath('business_date', '2026-11-28');
        $this->assertDatabaseHas('pos_order_counters', ['business_date' => '2026-11-27', 'last_number' => 2]);
        $this->assertDatabaseHas('pos_order_counters', ['business_date' => '2026-11-28', 'last_number' => 2]);

        $this->getJson($path.'?q='.urlencode('2026-11-28 #0001'))->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $today['id']);
        $this->getJson($path.'?q='.urlencode('Order#0001'))->assertJsonPath('meta.total', 3);
        $this->getJson('/api/pos/reports/sales')->assertJsonPath('summary.order_count', 2)
            ->assertJsonPath('data.1.reference', '#0002')->assertJsonPath('data.1.business_date', '2026-11-27');
        [$refund] = $this->draftRefund($sale['id']);
        $this->postJson($path.'/'.$sale['id'].'/refunds', $refund)->assertCreated()
            ->assertJsonPath('order_reference', '#0001')->assertJsonPath('order_business_date', '2026-11-27');
        $this->getJson('/api/pos/reports/sales?kind=refunds')->assertJsonPath('data.0.order_reference', '#0001')
            ->assertJsonPath('data.0.order_business_date', '2026-11-27');
        $this->getJson('/api/pos/inventory/'.$product->id.'/movements')->assertOk()
            ->assertJsonPath('data.0.order.reference', '#0002')->assertJsonPath('data.0.order.business_date', '2026-11-27');
    }

    public function test_discounted_refunds_with_cumulative_rounding_and_independent_reporting(): void
    {
        $this->seed();
        $this->getJson('/api/pos/cash-drawer')->assertUnauthorized();
        $this->getJson('/api/pos/refunds/1')->assertUnauthorized();
        $cashier = $this->cashier();
        $second = $this->cashier('other@example.test');
        $product = PosProduct::where('sku', 'MIN-01')->firstOrFail();
        $product->forceFill(['stock_milli' => 9000])->save();

        $this->travelTo(now()->parse('2026-11-27 18:59:00', 'UTC'));
        $sale = $this->actingAs($cashier)->postJson('/api/pos/checkout', $this->cashSale(10001, 3, 50))
            ->assertCreated()->assertJsonPath('total_minor', 15002)->json();
        $id = $sale['id'];
        $path = "/api/pos/orders/$id";
        $original = PosOrder::find($id)->getRawOriginal();
        $this->travelTo(now()->parse('2026-11-27 19:01:00', 'UTC'));
        $this->actingAs($second)->getJson($path.'/return-options')
            ->assertJsonPath('lines.0.remaining_milli', 3000)->assertJsonPath('lines.0.step_milli', 1000)
            ->assertJsonPath('lines.0.can_restock', true);
        $this->postJson($path.'/refund-preview', ['lines' => [['line' => 0, 'qty_milli' => 500, 'restock' => false]]])->assertUnprocessable();
        [$first, $a] = $this->draftRefund($id, 1000, true);
        [$stale] = $this->draftRefund($id);
        $this->assertSame('5001', $a);
        $receipt = $this->postJson($path.'/refunds', $first)->assertCreated()->assertJsonPath('total_minor', '5001')->json();
        $this->postJson($path.'/refunds', $first)->assertOk()->assertExactJson($receipt);
        $this->postJson($path.'/refunds', array_replace($first, ['reason' => 'Different']))->assertConflict();
        $this->postJson($path.'/refunds', $stale)->assertConflict();
        $this->assertDatabaseHas('pos_stock_movements', ['refund_id' => $receipt['id'], 'type' => 'return', 'delta_milli' => 1000]);
        $this->assertSame(7000, $product->refresh()->stock_milli);
        $product->forceFill(['is_active' => false])->save();
        $this->postJson($path.'/refund-preview', ['lines' => [['line' => 0, 'qty_milli' => 1000, 'restock' => true]]])->assertUnprocessable();
        foreach (['5000', '5001'] as $amount) {
            [$body, $quote] = $this->draftRefund($id);
            $this->assertSame($amount, $quote);
            $this->postJson($path.'/refunds', $body)->assertCreated()->assertJsonPath('total_minor', $amount);
        }
        $this->assertSame(7000, $product->refresh()->stock_milli);
        $this->getJson($path.'/return-options')->assertJsonPath('lines.0.remaining_milli', 0);
        $this->postJson($path.'/refund-preview', ['lines' => [['line' => 0, 'qty_milli' => 1000, 'restock' => false]]])->assertUnprocessable();
        $this->getJson('/api/pos/refunds/'.$receipt['id'])->assertOk()->assertExactJson($receipt);
        $this->getJson($path.'/refunds')->assertJsonPath('total', 3);
        $this->assertSame($original, PosOrder::find($id)->getRawOriginal());
        $this->assertDatabaseCount('pos_stock_movements', 2);
        $report = '/api/pos/reports/sales';
        $this->getJson($report.'?period=yesterday')->assertJsonPath('summary.net_sales_minor', '15002');
        $this->getJson($report.'?kind=refunds&per_page=1&page=2&cashier_id='.$second->id)
            ->assertJsonPath('summary.order_count', 0)->assertJsonPath('summary.refunds_minor', '15002')
            ->assertJsonPath('summary.net_sales_minor', '-15002')->assertJsonPath('summary.refund_count', 3)
            ->assertJsonPath('meta.total', 3)->assertJsonPath('data.0.total_minor', '5000');
        $this->getJson($report.'?cashier_id='.$cashier->id)->assertJsonPath('summary.net_sales_minor', '0');
        $this->assertDatabaseCount('pos_refunds', 3);

        $draft = $this->postJson('/api/pos/orders', [
            'request_id' => (string) Str::uuid(), 'lines' => [['sku' => 'APL-13', 'qty' => 1, 'price_minor' => 100, 'discount' => 0]],
        ])->assertCreated()->json();
        $this->getJson('/api/pos/orders/'.$draft['id'].'/return-options')->assertUnprocessable();
        PosOrder::find($id)->forceFill(['payment_method' => 'card'])->save();
        $this->getJson($path.'/return-options')->assertUnprocessable();
    }

    public function test_shift_reconciles_sessions_across_pakistan_midnight_and_safe_retries(): void
    {
        $this->seed();
        $first = $this->cashier();
        $second = $this->cashier('other@example.test');
        PosProduct::where('sku', 'MIN-01')->update(['stock_milli' => 9000]);
        $base = '/api/pos/cash-drawer';
        $this->actingAs($first)->getJson($base)->assertExactJson(['active' => null, 'tracking_enabled' => false, 'requires_open_shift' => false]);

        $this->travelTo(now()->parse('2026-11-27 18:59:00', 'UTC'));
        $open = ['request_id' => (string) Str::uuid(), 'opening_minor' => 200000];
        $shift = $this->postJson($base.'/open', $open)->assertCreated()->assertJsonPath('expected_minor', '200000')->json('id');
        $this->postJson($base.'/open', $open)->assertOk()->assertJsonPath('id', $shift);
        $this->postJson($base.'/open', array_replace($open, ['request_id' => (string) Str::uuid()]))->assertConflict();
        $this->postJson('/api/pos/checkout', $this->cashSale(10000))->assertConflict();

        $a = $this->cashSale(30000, shift: $shift);
        $sale = $this->postJson('/api/pos/checkout', $a)->assertCreated()->assertJsonPath('change_minor', 70000)->json('id');
        $b = $this->cashSale(40000, shift: $shift);
        $draft = $this->postJson('/api/pos/orders', ['request_id' => $b['request_id'], 'lines' => $b['lines']])
            ->assertCreated()->assertJsonPath('cash_session_id', null)->json();
        $this->getJson($base)->assertJsonPath('active.sales_minor', '30000');
        $before = $this->getJson($base)->json('active.revision');

        $this->travelTo(now()->parse('2026-11-27 19:01:00', 'UTC'));
        $this->actingAs($second)->postJson('/api/pos/orders/'.$draft['id'].'/checkout', $b + [
            'revision' => $draft['revision'], 'checkout_id' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('cash_session_id', $shift)->assertJsonPath('finalized_by', $second->id);
        $this->getJson($base)->assertJsonPath('active.expected_minor', '270000');
        $report = '/api/pos/reports/sales';
        $this->getJson($report.'?period=yesterday')->assertJsonPath('summary.net_sales_minor', '30000');
        $this->getJson($report)->assertJsonPath('summary.net_sales_minor', '40000');

        $moves = $base."/$shift/movements";
        $cashIn = ['request_id' => (string) Str::uuid(), 'kind' => 'in', 'amount_minor' => 50000, 'reason' => 'Added float'];
        $move = $this->postJson($moves, $cashIn)->assertCreated()->json();
        $this->postJson($moves, $cashIn)->assertOk()->assertExactJson($move);
        $this->postJson($moves, array_replace($cashIn, ['request_id' => (string) Str::uuid(), 'kind' => 'out', 'amount_minor' => 10000]))->assertCreated();
        [$refund, $quote] = $this->draftRefund($sale, 1000, false, $shift);
        $this->assertSame('30000', $quote);
        $this->postJson("/api/pos/orders/$sale/refunds", $refund)->assertCreated()->assertJsonPath('cash_session_id', $shift);
        $this->getJson($report)->assertJsonPath('summary.net_sales_minor', '10000');
        $snapshot = $this->getJson($base)->assertJsonPath('active.expected_minor', '280000')
            ->assertJsonPath('active.refunds_minor', '30000')->json('active');
        $close = ['request_id' => (string) Str::uuid(), 'counted_minor' => 278000, 'revision' => $snapshot['revision']];
        $this->postJson($base."/$shift/close", array_replace($close, ['revision' => $before]))->assertConflict();
        $proof = $this->postJson($base."/$shift/close", $close)->assertOk()
            ->assertJsonPath('expected_minor', '280000')->assertJsonPath('variance_minor', '-2000')->assertJsonPath('closed_by', $second->id)->json();
        $this->getJson($base)->assertExactJson(['active' => null, 'tracking_enabled' => true, 'requires_open_shift' => true]);
        $this->getJson($base.'/history')->assertJsonPath('data.0.variance_minor', '-2000');
        $this->getJson($moves)->assertJsonPath('total', 2);
        $this->postJson($moves, $cashIn)->assertOk()->assertExactJson($move);
        $this->postJson("/api/pos/orders/$sale/refunds", $refund)->assertOk();
        $this->postJson($moves, array_replace($cashIn, ['request_id' => (string) Str::uuid()]))->assertConflict();

        $newShift = $this->postJson($base.'/open', ['request_id' => (string) Str::uuid(), 'opening_minor' => 0])->assertCreated()->json('id');
        $this->postJson($base."/$shift/close", $close)->assertOk()->assertExactJson($proof);
        $this->postJson('/api/pos/checkout', $this->cashSale(20000, shift: $shift))->assertConflict();
        $this->actingAs($first)->postJson('/api/pos/checkout', $a)->assertOk()->assertJsonPath('id', $sale);
        $this->postJson('/api/pos/checkout', array_replace($a, ['cash_session_id' => $newShift]))->assertConflict();
        $this->postJson('/api/pos/checkout', $this->cashSale(20000, shift: $newShift))->assertCreated();
        $this->getJson($base)->assertJsonPath('active.expected_minor', '20000');
        $this->assertDatabaseCount('pos_stock_movements', 3);
        $this->assertDatabaseCount('pos_refunds', 1);
    }
    public function test_tracked_payouts_cannot_overdraw_and_exact_successful_replays_still_work(): void
    {
        $this->seed();
        $product = PosProduct::where('sku', 'MIN-01')->firstOrFail();
        $product->forceFill(['stock_milli' => 2000])->save();
        $this->actingAs($this->cashier());
        $sale = $this->postJson('/api/pos/checkout', $this->cashSale(50000))->assertCreated()->json('id');
        $base = '/api/pos/cash-drawer';
        $shift = $this->postJson($base.'/open', [
            'request_id' => (string) Str::uuid(), 'opening_minor' => 10000,
        ])->assertCreated()->json('id');
        $move = ['request_id' => (string) Str::uuid(), 'kind' => 'out', 'amount_minor' => 10001, 'reason' => 'Store expense'];
        $this->postJson("$base/$shift/movements", $move)->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
        [$refund] = $this->draftRefund($sale, 1000, true, $shift);
        $path = "/api/pos/orders/$sale/refunds";
        $this->postJson($path, $refund)->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
        $this->assertDatabaseCount('pos_cash_movements', 0);
        $this->assertDatabaseCount('pos_refunds', 0);
        $this->assertSame(1000, $product->refresh()->stock_milli);
        $this->getJson($base)->assertJsonPath('active.expected_minor', '10000');

        $move['amount_minor'] = 10000;
        $this->postJson("$base/$shift/movements", $move)->assertCreated();
        $this->postJson("$base/$shift/movements", [
            'request_id' => (string) Str::uuid(), 'kind' => 'in', 'amount_minor' => 50000, 'reason' => 'Added refund float',
        ])->assertCreated();
        $original = $this->postJson($path, $refund)->assertCreated()->json();
        $this->assertSame(2000, $product->refresh()->stock_milli);
        $revision = $this->getJson($base)->assertJsonPath('active.expected_minor', '0')->json('active.revision');
        $this->postJson("$base/$shift/close", [
            'request_id' => (string) Str::uuid(), 'revision' => $revision, 'counted_minor' => 0,
        ])->assertOk()->assertJsonPath('variance_minor', '0');
        $this->postJson("$base/$shift/movements", $move)->assertOk();
        $this->postJson($path, $refund)->assertOk()->assertExactJson($original);
        $this->assertDatabaseCount('pos_refunds', 1);
        $this->assertDatabaseCount('pos_cash_movements', 2);
        $this->assertSame(2000, $product->refresh()->stock_milli);
    }

    public function test_committed_checkout_survives_login_change_without_duplicate_sale_or_stock(): void
    {
        $this->seed();
        $actor = $this->cashier();
        $other = $this->cashier('other-counter@example.test');
        PosProduct::where('sku', 'MIN-01')->update(['stock_milli' => 4000]);
        $recovery = '/api/pos/checkout-recovery';
        $this->getJson($recovery)->assertUnauthorized();
        $this->actingAs($actor);
        $shift = $this->postJson('/api/pos/cash-drawer/open', [
            'request_id' => (string) Str::uuid(), 'opening_minor' => 10000,
        ])->assertCreated()->json('id');
        $body = $this->cashSale(50000, shift: $shift) + ['recoverable' => true, 'customer' => null, 'customer_id' => null, 'note' => null];
        $id = $body['request_id'];
        $this->postJson('/api/pos/checkout', $body)->assertConflict();
        $this->postJson($recovery, ['id' => $id])->assertCreated()->assertJsonPath('attempt.state', 'pending');
        $this->postJson($recovery."/$id", ['action' => 'acknowledge'])->assertJsonPath('attempt.state', 'pending');
        $sale = $this->postJson('/api/pos/checkout', $body)->assertCreated()->assertJsonPath('change_minor', 50000)->json();
        $this->postJson('/api/pos/auth/logout')->assertOk();
        $this->getJson($recovery)->assertUnauthorized();
        $this->postJson('/api/pos/auth/login', ['email' => $actor->email, 'password' => 'fixture-password'])->assertOk();
        $this->getJson($recovery)->assertJsonPath('attempt.sale_id', $sale['id'])
            ->assertJsonPath('attempt.state', 'committed')->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson($recovery."/$id", ['action' => 'close'])->assertJsonPath('attempt.state', 'committed');
        $this->getJson('/api/pos/orders/'.$sale['id'])->assertExactJson($sale);
        $this->postJson('/api/pos/checkout', $body)->assertOk()->assertExactJson($sale);
        $this->postJson('/api/pos/checkout', $this->cashSale(10000, shift: $shift))->assertConflict();
        $this->actingAs($other)->getJson($recovery)->assertJsonPath('attempt', null);
        $this->getJson($recovery."/$id")->assertNotFound();
        $this->postJson($recovery."/$id", ['action' => 'acknowledge'])->assertNotFound();
        $this->actingAs($actor)->postJson($recovery."/$id", ['action' => 'acknowledge'])->assertJsonPath('attempt.state', 'acknowledged');
        $this->getJson($recovery)->assertJsonPath('attempt', null);
        $this->getJson('/api/pos/cash-drawer')->assertJsonPath('active.expected_minor', '60000');
        $this->assertDatabaseCount('pos_orders', 1);
        $this->assertDatabaseCount('pos_stock_movements', 1);
        $this->assertSame(3000, PosProduct::where('sku', 'MIN-01')->firstOrFail()->stock_milli);
    }

    public function test_live_mode_requires_first_open_shift_without_rewriting_old_sales_or_replays(): void
    {
        $this->seed();
        $this->actingAs($this->cashier());
        $product = PosProduct::where('sku', 'MIN-01')->firstOrFail();
        $product->forceFill(['stock_milli' => 4000])->save();
        $drawer = '/api/pos/cash-drawer';
        $path = '/api/pos/checkout';
        $old = $this->cashSale(10000);
        $legacy = $this->postJson($path, $old)->assertCreated()->assertJsonPath('cash_session_id', null)->json('id');

        config(['pos.require_open_cash_shift' => true]);
        $this->getJson($drawer)->assertExactJson(['tracking_enabled' => false, 'requires_open_shift' => true, 'active' => null]);
        $this->postJson($path, $old)->assertOk()->assertJsonPath('id', $legacy);
        [$refund] = $this->draftRefund($legacy);
        $this->postJson("/api/pos/orders/$legacy/refunds", $refund)->assertConflict();
        $attempt = $this->cashSale(10000);
        $this->postJson($path, $attempt)->assertConflict();
        $this->assertDatabaseCount('pos_orders', 1);
        $this->assertDatabaseCount('pos_refunds', 0);
        $this->assertSame(3000, $product->refresh()->stock_milli);

        $start = $this->postJson($drawer.'/open', [
            'request_id' => (string) Str::uuid(), 'opening_minor' => 50000,
        ])->assertCreated()->json('id');
        $this->postJson($path, array_replace($attempt, ['cash_session_id' => $start]))
            ->assertCreated()->assertJsonPath('cash_session_id', $start);
        $this->getJson($drawer)->assertJsonPath('active.sales_minor', '10000');
        $this->assertDatabaseHas('pos_orders', ['id' => $legacy, 'cash_session_id' => null]);
    }

    public function test_stock_rejection_can_be_closed_before_retrying_the_same_cart(): void
    {
        $this->seed();
        $this->actingAs($this->cashier());
        $product = PosProduct::where('sku', 'MIN-01')->firstOrFail();
        $product->forceFill(['stock_milli' => 0])->save();
        $body = $this->cashSale(50000) + ['recoverable' => true];
        $id = $body['request_id'];
        $recovery = '/api/pos/checkout-recovery';

        $this->postJson($recovery, ['id' => $id])->assertCreated();
        $this->postJson('/api/pos/checkout', $body)->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseCount('pos_orders', 0);
        $this->assertDatabaseCount('pos_stock_movements', 0);
        $this->postJson($recovery."/$id", ['action' => 'close'])->assertJsonPath('attempt.state', 'closed');
        $this->getJson($recovery)->assertJsonPath('attempt', null);

        $product->forceFill(['stock_milli' => 2000])->save();
        $next = (string) Str::uuid();
        $this->postJson($recovery, ['id' => $next])->assertCreated();
        $this->postJson('/api/pos/checkout', $body)->assertConflict();
        $this->postJson('/api/pos/checkout', array_replace($body, ['request_id' => $next]))
            ->assertCreated()->assertJsonPath('change_minor', 50000);
        $this->assertDatabaseCount('pos_orders', 1);
        $this->assertDatabaseCount('pos_stock_movements', 1);
        $this->assertSame(1000, $product->refresh()->stock_milli);
    }

    public function test_closing_unrecorded_draft_checkout_fences_delayed_submit_and_allows_a_new_attempt(): void
    {
        $this->seed();
        $this->actingAs($this->cashier());
        PosProduct::where('sku', 'MIN-01')->update(['stock_milli' => 2000]);
        $body = $this->cashSale(50000) + ['recoverable' => true];
        $draft = $this->postJson('/api/pos/orders', $body)->assertCreated()->json();
        $path = '/api/pos/orders/'.$draft['id'].'/checkout';
        $id = (string) Str::uuid();
        $recovery = '/api/pos/checkout-recovery';
        $body += ['revision' => $draft['revision'], 'checkout_id' => $id];
        $this->postJson($recovery, ['id' => $id, 'draft_id' => $draft['id']])->assertCreated();
        $this->postJson($recovery, ['id' => $id])->assertConflict();
        $this->postJson($recovery."/$id", ['action' => 'close'])->assertJsonPath('attempt.state', 'closed');
        $this->postJson($path, $body)->assertConflict();
        $this->getJson('/api/pos/orders/'.$draft['id'])->assertJsonPath('finalized_at', null);
        $this->assertDatabaseCount('pos_stock_movements', 0);

        $next = (string) Str::uuid();
        $this->postJson($recovery, ['id' => $next, 'draft_id' => $draft['id']])->assertCreated();
        $this->postJson($path, array_replace($body, ['checkout_id' => $next]))->assertOk()->assertJsonPath('id', $draft['id']);
        $this->getJson($recovery)->assertJsonPath('attempt.sale_id', $draft['id']);
        $this->assertDatabaseCount('pos_stock_movements', 1);
    }
}
