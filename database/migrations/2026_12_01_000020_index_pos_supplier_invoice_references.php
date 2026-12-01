<?php

use App\Services\PosSupplierInvoice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_purchase_receipts', function (Blueprint $table): void {
            $table->char('invoice_key', 64)->nullable();
        });

        DB::table('pos_purchase_receipts')->select(['id', 'invoice_reference'])
            ->whereNotNull('invoice_reference')->chunkById(250, function ($rows): void {
                foreach ($rows as $row) {
                    $key = PosSupplierInvoice::key($row->invoice_reference);
                    if ($key !== null) {
                        DB::table('pos_purchase_receipts')->where('id', $row->id)->update(['invoice_key' => $key]);
                    }
                }
            });

        // Historical duplicate receipts remain intact for reconciliation. New posts are
        // serialized on the supplier row before checking this index.
        Schema::table('pos_purchase_receipts', function (Blueprint $table): void {
            $table->index(['supplier_id', 'invoice_key', 'id'], 'pos_purchase_supplier_invoice_idx');
        });
    }

    public function down(): void
    {
        Schema::table('pos_purchase_receipts', function (Blueprint $table): void {
            $table->dropIndex('pos_purchase_supplier_invoice_idx');
            $table->dropColumn('invoice_key');
        });
    }
};
