<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_purchase_receipts', function (Blueprint $table): void {
            $table->dateTime('reversed_at')->nullable();
        });
        Schema::create('pos_supplier_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('receipt_id')->constrained('pos_purchase_receipts')->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->unique()->constrained('pos_supplier_payments')->restrictOnDelete();
            $table->foreignId('cash_session_id')->nullable()->constrained('pos_cash_sessions')->restrictOnDelete();
            $table->foreignId('cash_movement_id')->nullable()->constrained('pos_cash_movements')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('actor', 255);
            $table->uuid('request_id');
            $table->unsignedBigInteger('amount_minor');
            $table->string('reason', 160);
            $table->dateTime('posted_at');
            $table->unique(['receipt_id', 'request_id'], 'pos_supplier_corrections_request_unique');
        });
    }

    public function down(): void
    {
        // Do not let a down migration detach corrections from cash/stock history.
        if (Illuminate\Support\Facades\DB::table('pos_supplier_corrections')->exists()) {
            throw new RuntimeException('Supplier corrections have posted. Restore a matching backup rather than rolling back this migration.');
        }
        Schema::dropIfExists('pos_supplier_corrections');
        Schema::table('pos_purchase_receipts', function (Blueprint $table): void {
            $table->dropColumn('reversed_at');
        });
    }
};
