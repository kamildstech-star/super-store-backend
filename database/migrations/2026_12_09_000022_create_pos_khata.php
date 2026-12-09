<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('credit_minor')->nullable();
            $table->unsignedBigInteger('cash_paid_minor')->nullable();
            $table->date('credit_due_date')->nullable();
        });
        Schema::table('pos_refunds', function (Blueprint $table): void {
            $table->unsignedBigInteger('cash_refund_minor')->nullable();
            $table->unsignedBigInteger('credit_reduction_minor')->nullable();
        });
        Schema::create('pos_khata_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('pos_customers')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('refund_id')->nullable()->unique()->constrained('pos_refunds')->restrictOnDelete();
            $table->foreignId('cash_session_id')->nullable()->constrained('pos_cash_sessions')->restrictOnDelete();
            $table->foreignId('reverses_id')->nullable()->unique()->constrained('pos_khata_entries')->restrictOnDelete();
            $table->uuid('request_id')->nullable()->unique();
            $table->string('fingerprint', 64)->nullable();
            $table->string('kind', 16);
            $table->bigInteger('amount_minor');
            $table->string('reference', 160)->nullable();
            $table->string('reason', 160)->nullable();
            $table->dateTime('created_at');
            $table->index(['customer_id', 'id']);
            $table->index(['kind', 'created_at']);
        });
        Schema::create('pos_khata_bills', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('pos_customers')->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->unique()->constrained('pos_orders')->restrictOnDelete();
            $table->foreignId('entry_id')->unique()->constrained('pos_khata_entries')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->date('due_date')->nullable();
            $table->dateTime('created_at');
            $table->index(['customer_id', 'id']);
        });
        Schema::create('pos_khata_allocations', function (Blueprint $table): void {
            $table->foreignId('entry_id')->constrained('pos_khata_entries')->restrictOnDelete();
            $table->foreignId('bill_id')->constrained('pos_khata_bills')->restrictOnDelete();
            $table->bigInteger('delta_minor');
            $table->primary(['entry_id', 'bill_id']);
            $table->index('bill_id');
        });
    }

    public function down(): void
    {
        if (DB::table('pos_khata_entries')->exists()) {
            throw new RuntimeException('Khata contains posted entries. Restore a verified backup to roll back this migration.');
        }
        Schema::dropIfExists('pos_khata_allocations');
        Schema::dropIfExists('pos_khata_bills');
        Schema::dropIfExists('pos_khata_entries');
        Schema::table('pos_refunds', fn (Blueprint $table) => $table->dropColumn(['cash_refund_minor', 'credit_reduction_minor']));
        Schema::table('pos_orders', fn (Blueprint $table) => $table->dropColumn(['credit_minor', 'cash_paid_minor', 'credit_due_date']));
    }
};
