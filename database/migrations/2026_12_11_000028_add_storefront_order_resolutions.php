<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_order_resolutions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('store_order_id')->constrained('store_orders')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor');
            $table->string('kind', 16);
            $table->string('record_key', 64);
            $table->char('request_hash', 64);
            $table->json('payload');
            $table->timestamp('created_at');
            $table->unique(['store_order_id', 'kind', 'record_key'], 'store_order_resolution_key');
        });
        Schema::table('pos_stock_movements', function (Blueprint $table): void {
            $table->foreignId('store_resolution_id')->nullable()->constrained('store_order_resolutions')->restrictOnDelete();
            $table->unique(['store_resolution_id', 'product_id'], 'pos_online_return_product');
        });
    }

    public function down(): void
    {
        Schema::table('pos_stock_movements', function (Blueprint $table): void {
            $table->dropForeign(['store_resolution_id']);
            $table->dropUnique('pos_online_return_product');
            $table->dropColumn('store_resolution_id');
        });
        Schema::dropIfExists('store_order_resolutions');
    }
};
