<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_products', function (Blueprint $table): void {
            $table->boolean('online_published')->default(false);
            $table->string('online_description', 1200)->nullable();
            $table->unsignedBigInteger('reserved_milli')->default(0);
            $table->index(['online_published', 'is_active', 'sort_order', 'id'], 'pos_online_catalog_idx');
        });

        Schema::create('pos_online_stock_holds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->json('quantities');
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_online_stock_holds');
        Schema::table('pos_products', function (Blueprint $table): void {
            $table->dropIndex('pos_online_catalog_idx');
            $table->dropColumn(['online_published', 'online_description', 'reserved_milli']);
        });
    }
};
