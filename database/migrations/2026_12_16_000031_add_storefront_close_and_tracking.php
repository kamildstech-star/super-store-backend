<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_order_events', function (Blueprint $table): void {
            $table->boolean('tracking_verified')->default(false);
        });
        Schema::table('store_order_resolutions', function (Blueprint $table): void {
            $table->index(['kind', 'created_at'], 'store_order_resolution_close');
        });
    }

    public function down(): void
    {
        Schema::table('store_order_resolutions', function (Blueprint $table): void {
            $table->dropIndex('store_order_resolution_close');
        });
        Schema::table('store_order_events', function (Blueprint $table): void {
            $table->dropColumn('tracking_verified');
        });
    }
};
