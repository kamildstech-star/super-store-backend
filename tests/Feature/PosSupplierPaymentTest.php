<?php

namespace Tests\Feature;

use App\Models\PosProduct;
use App\Models\PosPurchaseReceipt;
use App\Models\PosSupplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosSupplierPaymentTest extends TestCase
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

    public function test_receiving_and_installments_reconcile_supplier_and_drawer_without_duplicate_entries(): void
    {
        $this->seed();
        $product = PosProduct::where('sku', 'MIN-01')->firstOrFail();
        $supplier = PosSupplier::create(['name' => 'Fixture Supplier']);
        $actor = User::create(['name' => 'Fixture cashier', 'email' => 'cashier@example.test', 'password' => 'fixture-password']);
        $purchases = '/api/pos/purchases';
        $drawer = '/api/pos/cash-drawer';
        $payment = fn (int $amount, string $source, ?int $session = null): array => [
            'amount_minor' => $amount, 'source' => $source, 'cash_session_id' => $session, 'note' => 'Payment reference',
        ];
        $newReceipt = fn (array $extra = []) => [
            'request_id' => (string) Str::uuid(), 'supplier_id' => $supplier->id,
            'lines' => [['product_id' => $product->id, 'unit_id' => $product->unit_id, 'quantity_milli' => 2000, 'unit_cost_minor' => 3000]],
        ] + $extra;
        $this->getJson('/api/pos/suppliers/'.$supplier->id.'/payments')->assertUnauthorized();

        $this->actingAs($actor);
        $this->postJson($purchases, $newReceipt(['payment' => $payment(7000, 'external')]))
            ->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
        $this->postJson($purchases, $newReceipt(['payment' => $payment(1000, 'drawer')]))
            ->assertUnprocessable()->assertJsonValidationErrors('payment.cash_session_id');
        $this->assertSame(0, $product->fresh()->stock_milli);
        $this->assertDatabaseCount('pos_purchase_receipts', 0);

        $shift = $this->postJson($drawer.'/open', ['request_id' => (string) Str::uuid(), 'opening_minor' => 5000])
            ->assertCreated()->json();
        $this->postJson($purchases, $newReceipt(['payment' => $payment(5500, 'drawer', $shift['id'])]))
            ->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
        $this->assertSame(0, $product->fresh()->stock_milli);
        $this->assertDatabaseCount('pos_cash_movements', 0);

        $submission = $newReceipt(['payment' => $payment(2000, 'drawer', $shift['id'])]);
        $paid = $this->postJson($purchases, $submission)->assertCreated()->assertJsonPath('paid_minor', 2000)
            ->assertJsonPath('balance_minor', 4000)->assertJsonPath('payment_status', 'partial')->json();
        $id = $paid['id'];
        $this->postJson($purchases, $submission)->assertOk()->assertJsonPath('id', $id);
        $this->assertSame(2000, $product->fresh()->stock_milli);
        $this->postJson($drawer.'/'.$shift['id'].'/close', [
            'request_id' => (string) Str::uuid(), 'revision' => $shift['revision'], 'counted_minor' => 3000,
        ])->assertConflict();
        $this->getJson($drawer)->assertJsonPath('active.cash_out_minor', '2000')->assertJsonPath('active.expected_minor', '3000');
        $this->getJson($drawer.'/'.$shift['id'].'/movements')->assertJsonPath('data.0.kind', 'out')
            ->assertJsonPath('data.0.reason', 'Supplier payment · PR-'.str_pad((string) $id, 4, '0', STR_PAD_LEFT));

        $path = $purchases.'/'.$id.'/payments';
        $body = ['request_id' => (string) Str::uuid()] + $payment(3000, 'external');
        $installment = $this->postJson($path, $body)->assertCreated()->assertJsonPath('cash_movement_id', null)->json();
        $this->postJson($path, $body)->assertOk()->assertJsonPath('id', $installment['id']);
        $this->postJson($path, array_replace($body, ['amount_minor' => 1]))->assertConflict();
        $this->postJson($path, (['request_id' => (string) Str::uuid()] + $payment(1001, 'external')))
            ->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
        $this->getJson($drawer)->assertJsonPath('active.expected_minor', '3000');
        $last = ['request_id' => (string) Str::uuid()] + $payment(1000, 'drawer', $shift['id']);
        $this->postJson($path, $last)->assertCreated();
        $this->getJson($purchases.'/'.$id)->assertJsonPath('paid_minor', 6000)->assertJsonPath('balance_minor', 0)->assertJsonPath('payment_status', 'paid');
        $finalDrawer = $this->getJson($drawer)->assertJsonPath('active.expected_minor', '2000')->json('active');
        $this->postJson($drawer.'/'.$shift['id'].'/close', [
            'request_id' => (string) Str::uuid(), 'revision' => $finalDrawer['revision'], 'counted_minor' => 2000,
        ])->assertOk()->assertJsonPath('variance_minor', '0');
        $this->postJson($path, $last)->assertOk();
        $this->assertDatabaseCount('pos_cash_movements', 2);
        $this->getJson($path.'?per_page=1&page=2')->assertJsonPath('meta.total', 3)->assertJsonPath('data.0.id', $installment['id']);

        $this->postJson($purchases, $newReceipt())->assertCreated()->assertJsonPath('payment_status', 'unpaid');
        $legacy = PosPurchaseReceipt::where('supplier_id', $supplier->id)->latest('id')->firstOrFail();
        $legacy->forceFill(['payment_tracking' => false])->save();
        $this->getJson($purchases.'/'.$legacy->id)->assertJsonPath('balance_minor', null)->assertJsonPath('payment_status', 'untracked');
        $this->postJson($purchases.'/'.$legacy->id.'/payments', ['request_id' => (string) Str::uuid()] + $payment(1, 'external'))
            ->assertUnprocessable()->assertJsonValidationErrors('amount_minor');
        $this->postJson($purchases, $newReceipt())->assertCreated()->assertJsonPath('balance_minor', 6000);
        $this->getJson('/api/pos/suppliers/'.$supplier->id.'/payments')->assertJsonPath('summary.balance_minor', '6000')
            ->assertJsonPath('summary.untracked_receipts', 1)->assertJsonPath('summary.tracked_receipts', 2)->assertJsonPath('meta.total', 3);
        $this->getJson('/api/pos/management/suppliers?q=Fixture')->assertJsonPath('data.0.supplier_balance_minor', '6000');
    }

    public function test_legacy_supplier_reconciliation_requires_evidence_and_never_reposts_a_movement(): void
    {
        $this->travelTo(Carbon::parse('2026-11-29 18:20:00 UTC'));
        $this->seed();
        $product = PosProduct::where('sku', 'MIN-01')->firstOrFail();
        $supplier = PosSupplier::create(['name' => 'Legacy supplier']);
        $actor = User::create(['name' => 'Fixture manager', 'email' => 'manager@example.test', 'password' => 'fixture-password']);
        $another = User::create(['name' => 'Another user', 'email' => 'another@example.test', 'password' => 'fixture-password']);
        $purchases = '/api/pos/purchases';
        $ledger = '/api/pos/suppliers/'.$supplier->id.'/payments';
        $drawer = '/api/pos/cash-drawer';
        $this->actingAs($actor);
        $newReceipt = fn () => $this->postJson($purchases, [
            'request_id' => (string) Str::uuid(),
            'supplier_id' => $supplier->id,
            'lines' => [['product_id' => $product->id, 'unit_id' => $product->unit_id, 'quantity_milli' => 1000, 'unit_cost_minor' => 6000]],
        ])->assertCreated()->json('id');
        $legacy = $newReceipt();
        $verifiedUnpaid = $newReceipt();
        $untracked = $newReceipt();
        PosPurchaseReceipt::whereIn('id', [$legacy, $verifiedUnpaid, $untracked])->update(['payment_tracking' => false]);

        $this->travelTo(Carbon::parse('2026-11-29 19:10:00 UTC')); // November 30 in Pakistan
        $shift = $this->postJson($drawer.'/open', ['request_id' => (string) Str::uuid(), 'opening_minor' => 10000])->assertCreated()->json();
        $this->getJson($purchases.'?untracked_only=1&supplier_id='.$supplier->id)->assertJsonPath('meta.total', 3);
        $this->getJson($ledger)->assertJsonPath('summary.balance_minor', '0')->assertJsonPath('summary.untracked_receipts', 3);
        $path = $purchases.'/'.$legacy.'/reconcile';
        $body = [
            'request_id' => (string) Str::uuid(), 'paid_minor' => 2300,
            'confirmed' => true, 'evidence_as_of' => '2026-11-30', 'evidence_reference' => 'Supplier statement #45',
        ];

        $this->postJson($path, array_replace($body, ['evidence_reference' => ' ']))->assertUnprocessable()->assertJsonValidationErrors('evidence_reference');
        $this->postJson($path, array_replace($body, ['confirmed' => false]))->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->postJson($path, array_replace($body, ['evidence_as_of' => '2026-11-28']))->assertUnprocessable()->assertJsonValidationErrors('evidence_as_of');
        $this->postJson($path, array_replace($body, ['evidence_as_of' => '2026-12-01']))->assertUnprocessable()->assertJsonValidationErrors('evidence_as_of');
        $this->postJson($path, array_replace($body, ['paid_minor' => 6001]))->assertUnprocessable()->assertJsonValidationErrors('paid_minor');
        $this->postJson($path, $body + ['source' => 'drawer', 'cash_session_id' => $shift['id']])->assertUnprocessable();
        $this->getJson($purchases.'/'.$legacy)->assertJsonPath('payment_status', 'untracked')->assertJsonPath('balance_minor', null);

        $entry = $this->postJson($path, $body)->assertCreated()
            ->assertJsonPath('source', 'historical')->assertJsonPath('evidence_as_of', '2026-11-30')
            ->assertJsonPath('amount_minor', 2300)->assertJsonPath('note', 'Supplier statement #45')
            ->assertJsonPath('actor', 'Fixture manager')->assertJsonPath('cash_session_id', null)
            ->assertJsonPath('cash_movement_id', null)->json('id');
        $this->postJson($path, $body)->assertOk()->assertJsonPath('id', $entry);
        $this->postJson($path, array_replace($body, ['paid_minor' => 2200]))->assertConflict();
        $this->postJson($path, array_replace($body, ['request_id' => (string) Str::uuid()]))->assertConflict();
        $this->actingAs($another)->postJson($path, $body)->assertConflict();
        $this->actingAs($actor);
        $this->getJson($purchases.'/'.$legacy)->assertJsonPath('payment_status', 'partial')->assertJsonPath('balance_minor', 3700);
        $this->getJson($purchases.'/'.$legacy.'/payments')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $entry);
        $this->getJson($ledger)->assertJsonPath('summary.balance_minor', '3700')->assertJsonPath('summary.untracked_receipts', 2);

        $this->postJson($purchases.'/'.$verifiedUnpaid.'/reconcile', array_replace($body, [
            'request_id' => (string) Str::uuid(), 'paid_minor' => 0, 'evidence_reference' => 'Verified no payments on supplier statement #46',
        ]))->assertCreated();
        $this->getJson($purchases.'/'.$verifiedUnpaid)->assertJsonPath('payment_status', 'unpaid')->assertJsonPath('balance_minor', 6000);
        $this->getJson($purchases.'?untracked_only=1&supplier_id='.$supplier->id)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $untracked);

        $this->assertDatabaseCount('pos_stock_movements', 3);
        $this->assertDatabaseCount('pos_cash_movements', 0);
        $this->getJson($drawer)->assertJsonPath('active.expected_minor', '10000')->assertJsonPath('active.revision', $shift['revision']);

        $this->postJson($purchases.'/'.$legacy.'/payments', [
            'request_id' => (string) Str::uuid(), 'amount_minor' => 3700, 'source' => 'external',
        ])->assertCreated();
        $this->postJson($path, $body)->assertOk()->assertJsonPath('id', $entry);
        $this->getJson($purchases.'/'.$legacy)->assertJsonPath('payment_status', 'paid')->assertJsonPath('balance_minor', 0);
        $this->getJson($ledger)->assertJsonPath('summary.paid_minor', '6000')->assertJsonPath('summary.balance_minor', '6000')
            ->assertJsonPath('summary.untracked_receipts', 1)->assertJsonPath('meta.total', 3);
        $this->assertSame(3000, $product->fresh()->stock_milli);
        $this->assertDatabaseCount('pos_cash_movements', 0);
        $this->travelBack();
    }


    public function test_supplier_corrections_reverse_payment_and_receipt_once_without_overwriting_history(): void
    {
        $this->seed();
        $product = PosProduct::where('sku', 'MIN-01')->firstOrFail();
        $product->forceFill(['stock_milli' => 1000, 'stock_value_minor' => 700, 'cost_revision' => 10])->save();
        $supplier = PosSupplier::create(['name' => 'Reversal fixture']);
        $actor = User::create(['name' => 'Fixture manager', 'email' => 'supplier-correction@example.test', 'password' => 'fixture-password']);
        $this->actingAs($actor);
        $root = '/api/pos/purchases';
        $drawer = '/api/pos/cash-drawer';
        $shift = $this->postJson($drawer.'/open', ['request_id' => (string) Str::uuid(), 'opening_minor' => 5000])->assertCreated()->json();
        $receive = [
            'request_id' => (string) Str::uuid(), 'supplier_id' => $supplier->id, 'invoice_reference' => 'CORRECTION-01',
            'lines' => [['product_id' => $product->id, 'unit_id' => $product->unit_id, 'quantity_milli' => 2000, 'unit_cost_minor' => 1500]],
            'payment' => ['source' => 'drawer', 'cash_session_id' => $shift['id'], 'amount_minor' => 1500],
        ];
        $purchase = $this->postJson($root, $receive)->assertCreated()->json();
        $receipt = $root.'/'.$purchase['id'];
        $payment = $this->getJson($receipt.'/payments')->assertOk()->json('data.0.id');
        $this->getJson($drawer)->assertJsonPath('active.expected_minor', '3500');
        $this->assertSame(3700, $product->fresh()->stock_value_minor);

        $reverse = ['request_id' => (string) Str::uuid(), 'reason' => 'Duplicate receiving entry', 'confirmed' => true];
        $this->postJson($receipt.'/reverse', $reverse)->assertConflict();

        $undoPayment = ['request_id' => (string) Str::uuid(), 'reason' => 'Original cash was not handed over',
            'confirmed' => true, 'cash_session_id' => $shift['id']];
        $paymentPath = $receipt.'/payments/'.$payment.'/reverse';
        $this->postJson($paymentPath, array_replace($undoPayment, ['confirmed' => false]))->assertUnprocessable();
        $this->postJson($paymentPath, array_replace($undoPayment, ['cash_session_id' => $shift['id'] + 1]))->assertConflict();
        $correction = $this->postJson($paymentPath, $undoPayment)->assertCreated()
            ->assertJsonPath('payment_id', $payment)->assertJsonPath('actor', $actor->name)->json('id');
        $this->postJson($paymentPath, $undoPayment)->assertOk()->assertJsonPath('id', $correction);
        $this->postJson($paymentPath, array_replace($undoPayment, ['reason' => 'Different request']))->assertConflict();
        $this->postJson($paymentPath, array_replace($undoPayment, ['request_id' => (string) Str::uuid()]))->assertConflict();
        $this->getJson($drawer)->assertJsonPath('active.expected_minor', '5000')->assertJsonPath('active.cash_in_minor', '1500');
        $this->getJson($receipt)->assertJsonPath('balance_minor', 3000);
        $this->getJson($receipt.'/payments')->assertJsonPath('data.0.amount_minor', 1500)->assertJsonPath('data.0.reversal.id', $correction);
        $this->assertDatabaseCount('pos_cash_movements', 2);

        $product->forceFill(['reserved_milli' => 2000])->save();
        $this->postJson($receipt.'/reverse', $reverse)->assertUnprocessable()->assertJsonValidationErrors('lines');
        $this->assertSame(3000, $product->fresh()->stock_milli);
        $this->assertDatabaseCount('pos_supplier_corrections', 1);
        $product->forceFill(['reserved_milli' => 0])->save();

        $void = $this->postJson($receipt.'/reverse', $reverse)->assertCreated()->assertJsonPath('amount_minor', 3000)->json('id');
        $this->postJson($receipt.'/reverse', $reverse)->assertOk()->assertJsonPath('id', $void);
        $this->getJson($receipt)->assertJsonPath('payment_status', 'reversed')->assertJsonPath('total_minor', 3000)
            ->assertJsonPath('balance_minor', 0)->assertJsonPath('reversal.id', $void);
        $this->getJson('/api/pos/suppliers/'.$supplier->id.'/payments')->assertJsonPath('summary.balance_minor', '0');
        $this->getJson('/api/pos/management/suppliers?q=Reversal')->assertJsonPath('data.0.supplier_balance_minor', '0');
        $this->assertSame(1000, $product->fresh()->stock_milli);
        $this->assertSame(700, $product->fresh()->stock_value_minor);
        $this->assertDatabaseHas('pos_stock_movements', [
            'purchase_receipt_id' => $purchase['id'], 'type' => 'receipt_reversal', 'delta_milli' => -2000, 'cost_minor' => 3000,
        ]);
        $this->assertDatabaseCount('pos_supplier_corrections', 2);
        $this->postJson($receipt.'/payments', ['request_id' => (string) Str::uuid(), 'source' => 'external', 'amount_minor' => 1])->assertConflict();
        unset($receive['payment']);
        $this->postJson($root, array_replace($receive, ['request_id' => (string) Str::uuid()]))->assertCreated();
    }

    public function test_supplier_corrections_do_not_rewrite_older_stock_cost_or_move_external_cash(): void
    {
        $this->seed();
        $product = PosProduct::where('sku', 'MIN-01')->firstOrFail();
        $supplier = PosSupplier::create(['name' => 'Supplier history fixture']);
        $actor = User::create(['name' => 'Fixture manager', 'email' => 'supplier-history@example.test', 'password' => 'fixture-password']);
        $this->actingAs($actor);
        $root = '/api/pos/purchases';
        $receive = fn () => [
            'request_id' => (string) Str::uuid(), 'supplier_id' => $supplier->id,
            'lines' => [['product_id' => $product->id, 'unit_id' => $product->unit_id, 'quantity_milli' => 1000, 'unit_cost_minor' => 1500]],
        ];
        $old = $this->postJson($root, $receive() + ['payment' => ['source' => 'external', 'amount_minor' => 1000]])->assertCreated()->json('id');
        $new = $this->postJson($root, $receive())->assertCreated()->json('id');
        $payment = $this->getJson($root.'/'.$old.'/payments')->json('data.0.id');
        $reverse = fn () => ['request_id' => (string) Str::uuid(), 'reason' => 'Fixture correction', 'confirmed' => true];
        $paymentPath = $root.'/'.$old.'/payments/'.$payment.'/reverse';
        $this->postJson($paymentPath, $reverse() + ['cash_session_id' => 1])->assertUnprocessable();
        $this->postJson($paymentPath, $reverse())->assertCreated()->assertJsonPath('cash_movement_id', null);
        $this->assertDatabaseCount('pos_cash_movements', 0);
        $this->postJson($root.'/'.$old.'/reverse', $reverse())->assertUnprocessable()->assertJsonValidationErrors('lines');
        $this->assertSame(2000, $product->fresh()->stock_milli);
        $this->getJson($root.'/'.$old)->assertJsonPath('payment_status', 'unpaid')->assertJsonPath('balance_minor', 1500);
        $this->getJson($root.'/'.$new)->assertJsonPath('balance_minor', 1500);
    }

}
