<?php

namespace Tests\Feature;

use App\Models\PosCustomer;
use App\Models\PosOrder;
use App\Models\PosProduct;
use App\Models\PosSupplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PosReportExportTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as private runTestMigrations;
    }

    public function refreshDatabase(): void
    {
        $driver = config('database.default');
        $database = $this->app['db']->connection()->getDatabaseName();
        if (! ($driver === 'sqlite' && $database === ':memory:')
            && ! ($driver === 'mysql' && str_ends_with($database, '_test'))) {
            throw new \RuntimeException('Use in-memory SQLite or a dedicated MySQL database ending in _test.');
        }
        $this->runTestMigrations();
    }

    private function csv(string $kind, string $query = ''): TestResponse
    {
        return $this->getJson('/api/pos/reports/export/'.$kind.($query === '' ? '' : '?'.$query));
    }

    private function rows(TestResponse $response): array
    {
        $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $content = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $this->assertStringEndsWith("\r\n", $content);
        $handle = fopen('php://temp', 'w+b');
        fwrite($handle, substr($content, 3));
        rewind($handle);
        $header = fgetcsv($handle, null, ',', '"', '');
        $rows = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $rows[] = array_combine($header, $row);
        }
        fclose($handle);

        return $rows;
    }

    public function test_manual_price_audit_survives_catalog_changes_and_uses_a_separate_csv(): void
    {
        $this->seed();
        $this->travelTo(now()->parse('2026-11-27 17:00:00', 'UTC'));
        $product = PosProduct::where('sku', 'MIN-01')->firstOrFail();
        $product->forceFill(['price_minor' => 100000, 'stock_milli' => 1000])->save();
        $operator = User::create(['name' => 'Price operator', 'email' => 'price@example.test', 'password' => 'sample-password']);
        $closer = User::create(['name' => 'Checkout operator', 'email' => 'checkout@example.test', 'password' => 'sample-password']);
        $lines = [[
            'sku' => $product->sku, 'qty' => 1, 'price_minor' => 80000, 'discount' => 10,
            'price_override_reason' => '= Shelf price correction',
        ]];
        $draft = $this->actingAs($operator)->postJson('/api/pos/orders', [
            'request_id' => (string) Str::uuid(), 'lines' => $lines,
        ])->assertCreated()->assertJsonPath('lines.0.price_audit.catalog_price_minor', 100000)
            ->assertJsonPath('lines.0.price_audit.actor_id', $operator->id)->json();
        $this->getJson('/api/pos/orders/'.$draft['id'])->assertOk()->assertJsonPath('revision', $draft['revision']);

        $product->forceFill(['price_minor' => 120000])->save();
        $shift = $this->actingAs($closer)->postJson('/api/pos/cash-drawer/open', [
            'request_id' => (string) Str::uuid(), 'opening_minor' => 0,
        ])->assertCreated()->json('id');
        $payload = [
            'checkout_id' => (string) Str::uuid(), 'revision' => $draft['revision'], 'payment_method' => 'cash',
            'cash_session_id' => $shift, 'cash_received_minor' => 75000, 'lines' => $lines,
        ];
        $checkout = '/api/pos/orders/'.$draft['id'].'/checkout';
        $this->postJson($checkout, $payload)->assertOk()
            ->assertJsonPath('lines.0.price_audit.catalog_price_minor', 100000)
            ->assertJsonPath('lines.0.price_audit.applied_price_minor', 80000)
            ->assertJsonPath('lines.0.price_audit.actor_id', $operator->id)
            ->assertJsonPath('lines.0.price_audit.reason', '= Shelf price correction')
            ->assertJsonPath('change_minor', 3000);
        $this->postJson($checkout, $payload)->assertOk();
        $payload['lines'][0]['price_override_reason'] = 'A different reason';
        $this->postJson($checkout, $payload)->assertConflict();

        $export = $this->rows($this->csv('price-changes'));
        $this->assertCount(1, $export);
        $this->assertSame('1000.00', $export[0]['Catalog unit price at entry (PKR)']);
        $this->assertSame('800.00', $export[0]['Applied unit price (PKR)']);
        $this->assertSame('-200.00', $export[0]['Unit price change (PKR)']);
        $this->assertSame('10', $export[0]['Explicit discount (%)']);
        $this->assertSame('Price operator', $export[0]['Price change recorded by']);
        $this->assertSame("'= Shelf price correction", $export[0]['Reason']);
        $this->assertSame('Manual override', $export[0]['Classification']);
        $this->assertSame([], $this->rows($this->csv('price-changes', 'period=yesterday')));
        $this->getJson('/api/pos/reports/sales')->assertOk()
            ->assertJsonPath('summary.gross_minor', '80000')
            ->assertJsonPath('summary.discount_minor', '8000')
            ->assertJsonPath('summary.net_sales_minor', '72000');
    }

    public function test_exports_use_event_dates_and_keep_whole_shift_totals(): void
    {
        $this->seed();
        $opener = User::create(['name' => 'مدیر, "A"', 'email' => 'opener@example.test', 'password' => 'sample-password']);
        $closer = User::create(['name' => ' ＠Operator', 'email' => 'closer@example.test', 'password' => 'sample-password']);
        $supplier = PosSupplier::create(['name' => 'Sample supplier']);
        $product = PosProduct::where('sku', 'MIN-01')->firstOrFail();
        $drawer = '/api/pos/cash-drawer';
        $this->travelTo(now()->parse('2026-11-27 18:58:00', 'UTC'));
        $shift = $this->actingAs($opener)->postJson($drawer.'/open', [
            'request_id' => (string) Str::uuid(), 'opening_minor' => 100000,
        ])->assertCreated()->json('id');
        $receipt = $this->postJson('/api/pos/purchases', [
            'request_id' => (string) Str::uuid(), 'supplier_id' => $supplier->id,
            'lines' => [['product_id' => $product->id, 'unit_id' => $product->unit_id, 'quantity_milli' => 2000, 'unit_cost_minor' => 15000]],
            'payment' => ['amount_minor' => 20000, 'source' => 'drawer', 'cash_session_id' => $shift],
        ])->assertCreated()->json('id');
        $this->postJson("/api/pos/purchases/$receipt/payments", [
            'request_id' => (string) Str::uuid(), 'amount_minor' => 10000, 'source' => 'external',
        ])->assertCreated();
        $this->travelTo(now()->parse('2026-11-27 18:59:59', 'UTC'));
        $lines = [['sku' => 'MIN-01', 'qty' => 2, 'price_minor' => 50000, 'discount' => 50]];
        $sale = $this->postJson('/api/pos/checkout', [
            'request_id' => (string) Str::uuid(), 'payment_method' => 'cash', 'cash_session_id' => $shift,
            'cash_received_minor' => 60000, 'customer' => '=1+1, "مثال"', 'lines' => $lines,
        ])->assertCreated()->assertJsonMissingPath('gross_minor')->json('id');
        $this->assertSame(100000, PosOrder::findOrFail($sale)->gross_minor);
        $this->postJson('/api/pos/orders', [
            'request_id' => (string) Str::uuid(), 'lines' => $lines,
        ])->assertCreated();

        $this->travelTo(now()->parse('2026-11-27 19:00:00', 'UTC'));
        $path = "/api/pos/orders/$sale";
        $return = [['line' => 0, 'qty_milli' => 1000, 'restock' => true]];
        $quote = $this->actingAs($closer)->postJson($path.'/refund-preview', ['lines' => $return])->assertOk()->json('quote');
        $refund = $this->postJson($path.'/refunds', [
            'request_id' => (string) Str::uuid(), 'reason' => 'Returned', 'quote' => $quote,
            'cash_session_id' => $shift, 'lines' => $return,
        ])->assertCreated()->json('id');
        $snapshot = $this->getJson($drawer)->assertJsonPath('active.expected_minor', '105000')->json('active');
        $this->postJson("$drawer/$shift/close", [
            'request_id' => (string) Str::uuid(), 'revision' => $snapshot['revision'], 'counted_minor' => 104999,
        ])->assertOk();
        $this->postJson($drawer.'/open', [
            'request_id' => (string) Str::uuid(), 'opening_minor' => 1,
        ])->assertCreated();

        $day1 = 'period=custom&from=2026-11-27&to=2026-11-27';
        $day2 = 'period=custom&from=2026-11-28&to=2026-11-28';
        $this->assertSame([], $this->rows($this->csv('sales', $day2)));
        $this->assertSame([], $this->rows($this->csv('refunds', $day1)));
        $this->assertSame([], $this->rows($this->csv('drawer-closings', $day1)));
        $this->assertSame([[
            'Order ID' => (string) $sale, 'Order reference' => '#0001', 'Order business date (PKT)' => '2026-11-27',
            'Finalized at (PKT)' => '2026-11-27 23:59:59', 'Operator' => 'مدیر, "A"', 'Customer' => "'=1+1, \"مثال\"",
            'Line count' => '1', 'Payment method' => 'cash', 'Shift ID' => (string) $shift,
            'Gross sales (PKR)' => '1000.00', 'Discounts (PKR)' => '500.00', 'Sales after discounts (PKR)' => '500.00',
            'Cash tendered (PKR)' => '600.00', 'Cash change (PKR)' => '100.00',
            'Cash kept at checkout (PKR)' => '500.00', 'Udhar added (PKR)' => '0.00',
        ]], $this->rows($this->csv('sales', 'period=yesterday')->assertDownload('pos-sales-2026-11-27-to-2026-11-27.csv')));
        $this->assertSame([[
            'Refund ID' => (string) $refund, 'Refund reference' => 'RF-'.str_pad((string) $refund, 3, '0', STR_PAD_LEFT), 'Original order ID' => (string) $sale,
            'Original order reference' => '#0001', 'Original order business date (PKT)' => '2026-11-27',
            'Posted at (PKT)' => '2026-11-28 00:00:00', 'Operator' => "' ＠Operator",
            'Shift ID' => (string) $shift, 'Cash refund (PKR)' => '250.00',
            'Udhar reduced (PKR)' => '0.00', 'Refund total (PKR)' => '250.00',
        ]], $this->rows($this->csv('refunds', $day2)));
        $this->assertSame([[
            'Shift ID' => (string) $shift, 'Opened at (PKT)' => '2026-11-27 23:58:00', 'Closed at (PKT)' => '2026-11-28 00:00:00',
            'Opened by' => 'مدیر, "A"', 'Closed by' => "' ＠Operator", 'Opening cash (PKR)' => '1000.00',
            'Cash sales (PKR)' => '500.00', 'Cash refunds (PKR)' => '250.00', 'Cash in (PKR)' => '0.00', 'Cash out (PKR)' => '200.00',
            'Expected cash (PKR)' => '1050.00', 'Counted cash (PKR)' => '1049.99', 'Variance (counted minus expected, PKR)' => '-0.01',
        ]], $this->rows($this->csv('drawer-closings')));
        $this->getJson('/api/pos/reports/sales?period=custom&from=2026-11-27&to=2026-11-28')
            ->assertJsonPath('summary.sales_after_discount_minor', '50000')
            ->assertJsonPath('summary.refunds_minor', '25000')->assertJsonPath('summary.net_sales_minor', '25000');
    }

    public function test_udhar_receipts_collections_and_refunds_do_not_double_count_sales_or_cash(): void
    {
        $this->seed();
        $operator = User::create(['name' => 'Operator', 'email' => 'khata-report@example.test', 'password' => 'sample-password']);
        $customer = PosCustomer::create(['name' => 'Statement customer']);
        $product = PosProduct::where('sku', 'MIN-01')->firstOrFail();
        $product->forceFill(['stock_milli' => 4000])->save();
        $this->actingAs($operator);
        $drawer = '/api/pos/cash-drawer';
        $entries = "/api/pos/khata/$customer->id/entries";
        $report = '/api/pos/reports/sales?';
        $day1 = 'period=custom&from=2026-11-27&to=2026-11-27';
        $day2 = 'period=custom&from=2026-11-28&to=2026-11-28';
        $this->travelTo(now()->parse('2026-11-27 18:50:00', 'UTC'));
        $shift = $this->postJson($drawer.'/open', [
            'request_id' => (string) Str::uuid(), 'opening_minor' => 200000,
        ])->assertCreated()->json('id');
        $order = $this->postJson('/api/pos/checkout', [
            'request_id' => (string) Str::uuid(), 'payment_method' => 'credit', 'cash_session_id' => $shift,
            'cash_received_minor' => 100000, 'customer_id' => $customer->id,
            'lines' => [['sku' => 'MIN-01', 'qty' => 4, 'price_minor' => 100000, 'discount' => 0]],
        ])->assertCreated()->json('id');
        $this->assertSame(0, (int) $product->refresh()->stock_milli);

        // The opening balance is an historical amount, not a new sale or cash.
        $this->travelTo(now()->parse('2026-11-27 18:55:00', 'UTC'));
        $this->postJson($entries, [
            'request_id' => (string) Str::uuid(), 'kind' => 'opening', 'amount_minor' => 50000, 'reference' => 'Printed prior statement',
        ])->assertSuccessful()->assertJsonPath('balance_minor', '350000');
        $this->travelTo(now()->parse('2026-11-27 18:59:00', 'UTC'));
        $collection = [
            'request_id' => (string) Str::uuid(), 'kind' => 'collection', 'amount_minor' => 60000, 'cash_session_id' => $shift,
        ];
        $receipt = $this->postJson($entries, $collection)->assertSuccessful()->assertJsonPath('balance_minor', '290000')->json('entry.id');
        $this->postJson($entries, $collection)->assertSuccessful()->assertJsonPath('entry.id', $receipt);
        $this->getJson($drawer)->assertOk()->assertJsonPath('active.sales_minor', '100000')->assertJsonPath('active.cash_in_minor', '60000')
            ->assertJsonPath('active.expected_minor', '360000');

        $this->travelTo(now()->parse('2026-11-27 19:00:00', 'UTC'));
        $this->postJson($entries, [
            'request_id' => (string) Str::uuid(), 'kind' => 'reversal', 'entry_id' => $receipt,
            'reason' => 'Wrong customer', 'cash_session_id' => $shift,
        ])->assertSuccessful()->assertJsonPath('balance_minor', '350000');
        $path = "/api/pos/orders/$order";
        $lines = [['line' => 0, 'qty_milli' => 4000, 'restock' => true]];
        $quote = $this->postJson($path.'/refund-preview', compact('lines'))->assertOk()->json('quote');
        $this->postJson($path.'/refunds', [
            'request_id' => (string) Str::uuid(), 'reason' => 'Full return', 'cash_session_id' => $shift, 'quote' => $quote, 'lines' => $lines,
        ])->assertCreated();
        $this->assertSame(4000, (int) $product->refresh()->stock_milli);

        $this->getJson($report.$day1)->assertOk()
            ->assertJsonPath('summary.order_count', 1)->assertJsonPath('summary.net_sales_minor', '400000')
            ->assertJsonPath('khata.cash_at_checkout_minor', '100000')->assertJsonPath('khata.new_credit_minor', '300000')
            ->assertJsonPath('khata.collections_minor', '60000')->assertJsonPath('khata.outstanding_minor', '50000')
            ->assertJsonPath('data.0.cash_paid_minor', '100000')->assertJsonPath('data.0.credit_minor', '300000');
        $this->getJson($report.$day2.'&kind=refunds')->assertOk()
            ->assertJsonPath('summary.order_count', 0)->assertJsonPath('summary.net_sales_minor', '-400000')
            ->assertJsonPath('khata.cash_refunds_minor', '100000')->assertJsonPath('khata.credit_reductions_minor', '300000')
            ->assertJsonPath('khata.collections_minor', '-60000')->assertJsonPath('khata.outstanding_minor', '50000')
            ->assertJsonPath('data.0.cash_refund_minor', '100000')->assertJsonPath('data.0.credit_reduction_minor', '300000');
        $sale = $this->rows($this->csv('sales', $day1))[0];
        $this->assertSame('1000.00', $sale['Cash kept at checkout (PKR)']);
        $this->assertSame('3000.00', $sale['Udhar added (PKR)']);
        $this->assertSame('0.00', $sale['Cash change (PKR)']);
        $refund = $this->rows($this->csv('refunds', $day2))[0];
        $this->assertSame('1000.00', $refund['Cash refund (PKR)']);
        $this->assertSame('3000.00', $refund['Udhar reduced (PKR)']);
        $this->assertSame('4000.00', $refund['Refund total (PKR)']);
        $this->getJson($drawer)->assertOk()
            ->assertJsonPath('active.cash_out_minor', '60000')->assertJsonPath('active.refunds_minor', '100000')
            ->assertJsonPath('active.expected_minor', '200000');
    }

    public function test_credit_checkout_and_return_require_only_the_cash_that_actually_moves(): void
    {
        config(['pos.require_open_cash_shift' => true]);
        $this->seed();
        $operator = User::create(['name' => 'Operator', 'email' => 'credit-quote@example.test', 'password' => 'sample-password']);
        $customer = PosCustomer::create(['name' => 'Quote customer']);
        PosProduct::where('sku', 'MIN-01')->update(['stock_milli' => 1000]);
        $this->actingAs($operator);
        $sale = [
            'request_id' => (string) Str::uuid(), 'payment_method' => 'credit', 'cash_received_minor' => 0,
            'credit_due_date' => '2027-01-15',
            'lines' => [['sku' => 'MIN-01', 'qty' => 1, 'price_minor' => 50000, 'discount' => 0]],
        ];
        $this->postJson('/api/pos/checkout', $sale)->assertUnprocessable()->assertJsonValidationErrors('customer_id');
        $sale['customer_id'] = $customer->id;
        $receipt = $this->postJson('/api/pos/checkout', $sale)->assertCreated()
            ->assertJsonPath('credit_minor', 50000)->assertJsonPath('cash_paid_minor', 0)
            ->assertJsonPath('credit_due_date', '2027-01-15')->json();
        $this->postJson('/api/pos/checkout', $sale)->assertOk()->assertJsonPath('id', $receipt['id']);
        $this->assertDatabaseCount('pos_khata_bills', 1);
        $path = '/api/pos/orders/'.$receipt['id'];
        $lines = [['line' => 0, 'qty_milli' => 1000, 'restock' => true]];
        $first = $this->postJson($path.'/refund-preview', compact('lines'))->assertOk()
            ->assertJsonPath('cash_refund_minor', '0')->assertJsonPath('credit_reduction_minor', '50000')->json('quote');

        $shift = $this->postJson('/api/pos/cash-drawer/open', [
            'request_id' => (string) Str::uuid(), 'opening_minor' => 0,
        ])->assertCreated()->json('id');
        $customerPath = '/api/pos/khata/'.$customer->id;
        $payment = ['request_id' => (string) Str::uuid(), 'kind' => 'collection', 'amount_minor' => 10000, 'cash_session_id' => $shift];
        $entry = $this->postJson($customerPath.'/entries', $payment)->assertCreated()->json('entry.id');
        $this->getJson($customerPath.'/entries/'.$payment['request_id'])->assertOk()->assertJsonPath('entry.id', $entry);
        $return = ['request_id' => (string) Str::uuid(), 'reason' => 'Return before due date',
            'lines' => $lines, 'quote' => $first, 'cash_session_id' => $shift];
        $this->postJson($path.'/refunds', $return)->assertConflict();
        $this->assertDatabaseCount('pos_refunds', 0);
        $second = $this->postJson($path.'/refund-preview', compact('lines'))->assertOk()
            ->assertJsonPath('cash_refund_minor', '10000')->assertJsonPath('credit_reduction_minor', '40000')->json('quote');
        $return['quote'] = $second;
        $this->postJson($path.'/refunds', $return)->assertCreated()
            ->assertJsonPath('cash_refund_minor', '10000')->assertJsonPath('credit_reduction_minor', '40000');
        $this->getJson($customerPath)->assertOk()->assertJsonPath('balance_minor', '0');
        $this->getJson('/api/pos/cash-drawer')->assertOk()->assertJsonPath('active.expected_minor', '0');
        $this->postJson($customerPath.'/entries', [
            'request_id' => (string) Str::uuid(), 'kind' => 'reversal', 'entry_id' => $entry,
            'reason' => 'Would overstate returned bill', 'cash_session_id' => $shift,
        ])->assertUnprocessable()->assertJsonValidationErrors('entry_id');
    }

    public function test_csv_is_authenticated_validated_and_not_paginated_or_filtered_by_operator(): void
    {
        $this->csv('sales')->assertUnauthorized();
        $first = User::create(['name' => 'Operator A', 'email' => 'first@example.test', 'password' => 'sample-password']);
        $second = User::create(['name' => 'Operator B', 'email' => 'second@example.test', 'password' => 'sample-password']);
        $this->actingAs($first);
        $this->csv('sales', 'period=custom&from=2024-01-01&to=2025-01-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->csv('sales', 'period=custom&from=2024-01-02&to=2024-01-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->csv('refunds', 'period=custom&from=2024-02-30')->assertUnprocessable()->assertJsonValidationErrors(['from', 'to']);
        $this->csv('unknown')->assertNotFound();
        $this->assertSame([], $this->rows($this->csv('sales', 'period=custom&from=2024-01-01&to=2024-12-31')));

        $period = 'period=custom&from=2026-11-28&to=2026-11-28';
        foreach (range(1, 251) as $i) {
            $owner = $i === 251 ? $second : $first;
            $order = PosOrder::create([
                'user_id' => $owner->id, 'request_id' => (string) Str::uuid(), 'cashier' => $owner->name,
                'line_count' => 0, 'total_minor' => 0, 'lines' => [],
            ]);
            DB::table('pos_orders')->where('id', $order->id)->update([
                'finalized_by' => $owner->id, 'finalized_at' => '2026-11-28 18:59:59',
            ]);
        }
        $this->getJson('/api/pos/reports/sales?'.$period.'&per_page=15&page=2')
            ->assertJsonPath('meta.total', 251)->assertJsonCount(15, 'data');
        $rows = $this->rows($this->csv('sales', $period.'&per_page=15&page=2&cashier_id='.$first->id));
        $this->assertCount(251, $rows);
        $this->assertCount(251, array_unique(array_column($rows, 'Order ID')));
        $this->assertSame($second->name, $rows[250]['Operator']);
        $this->assertSame('', $rows[250]['Cash tendered (PKR)']);
        $this->assertSame('unrecorded', $rows[250]['Payment method']);
    }

    public function test_report_backfill_preserves_rounding_and_paginates_details_in_sql(): void
    {
        $owner = User::create(['name' => 'Operator A', 'email' => 'report@example.test', 'password' => 'sample-password']);
        $this->actingAs($owner);
        $make = fn () => PosOrder::create([
            'user_id' => $owner->id, 'request_id' => (string) Str::uuid(), 'cashier' => $owner->name,
            'line_count' => 2, 'total_minor' => 1, 'lines' => [
                ['qty' => 0.5, 'price_minor' => 1], ['qty' => 0.5, 'price_minor' => 1],
            ],
        ]);
        $legacy = $make();
        $snapshot = $make();
        $draft = $make();
        $date = '2026-11-30 19:00:00';
        $legacy->forceFill(['finalized_at' => $date, 'finalized_by' => $owner->id])->save();
        $snapshot->forceFill(['finalized_at' => $date, 'finalized_by' => $owner->id, 'gross_minor' => 2, 'payment_method' => 'cash'])->save();
        $outOfRange = $make();
        $outOfRange->forceFill(['finalized_at' => '2026-11-30 18:59:59', 'gross_minor' => 2])->save();

        $uri = '/api/pos/reports/sales?period=custom&from=2026-12-01&to=2026-12-01&per_page=1&page=2';
        $before = $this->getJson($uri)->assertOk()
            ->assertJsonPath('summary.gross_minor', '4')->assertJsonPath('summary.discount_minor', '2')
            ->assertJsonPath('summary.net_sales_minor', '2')->assertJsonPath('margin.unresolved_events', 2)
            ->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $legacy->id)
            ->assertJsonPath('payments.0.method', 'cash')->assertJsonPath('payments.1.method', 'unrecorded')->json();

        // Rerunning an interrupted MySQL backfill must be safe once the column exists.
        $migration = require database_path('migrations/2026_12_01_000018_snapshot_pos_order_gross.php');
        $legacyBefore = $legacy->refresh()->getRawOriginal();
        $migration->up();
        $migration->up();
        $this->assertSame(2, $legacy->refresh()->gross_minor);
        $this->assertSame(Arr::except($legacyBefore, ['gross_minor']), Arr::except($legacy->getRawOriginal(), ['gross_minor']));
        $this->assertNull($draft->refresh()->gross_minor);

        DB::enableQueryLog();
        try {
            $this->getJson($uri)->assertOk()->assertExactJson($before);
            $sql = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertDoesNotMatchRegularExpression('/\blines\b/i', implode("\n", $sql));
        $this->assertMatchesRegularExpression('/order by .*limit 1 offset 1/i', implode("\n", $sql));

        $this->getJson($uri.'&cashier_id='.$owner->id)->assertOk()->assertExactJson($before);
        $this->getJson($uri.'&cashier_id=999999')->assertOk()->assertJsonPath('meta.total', 0)
            ->assertJsonPath('summary.gross_minor', '0')->assertJsonPath('cashiers.0.id', $owner->id);
        $this->getJson(str_replace('page=2', 'page=3', $uri))->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('meta.from', null)->assertJsonPath('meta.total', 2);
    }
}
