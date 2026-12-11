<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_online_stock_holds', function (Blueprint $table): void {
            $table->timestamp('consumed_at')->nullable();
        });
        Schema::table('pos_stock_movements', function (Blueprint $table): void {
            $table->foreignUuid('store_order_id')->nullable()->constrained('store_orders')->restrictOnDelete();
            $table->unique(['store_order_id', 'product_id']);
        });
        Schema::table('store_orders', function (Blueprint $table): void {
            $table->index(['created_at', 'id']);
            $table->index(['status', 'created_at', 'id']);
        });
        Schema::create('store_order_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('store_order_id')->constrained('store_orders')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor');
            $table->string('status', 24);
            $table->string('courier', 120)->nullable();
            $table->string('tracking_reference', 120)->nullable();
            $table->string('reason', 240)->nullable();
            $table->timestamp('created_at');
            $table->unique(['store_order_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_order_events');
        Schema::table('store_orders', function (Blueprint $table): void {
            $table->dropIndex(['created_at', 'id']);
            $table->dropIndex(['status', 'created_at', 'id']);
        });
        Schema::table('pos_stock_movements', function (Blueprint $table): void {
            $table->dropForeign(['store_order_id']);
            $table->dropUnique(['store_order_id', 'product_id']);
            $table->dropColumn('store_order_id');
        });
        Schema::table('pos_online_stock_holds', function (Blueprint $table): void {
            $table->dropColumn('consumed_at');
        });
    }
};
