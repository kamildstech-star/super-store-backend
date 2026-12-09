<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_products', function (Blueprint $table): void {
            $table->unsignedBigInteger('stock_value_minor')->nullable();
            $table->unsignedBigInteger('cost_revision')->default(0);
        });
        Schema::table('pos_stock_movements', function (Blueprint $table): void {
            $table->unsignedBigInteger('cost_minor')->nullable();
            $table->unsignedBigInteger('stock_value_after_minor')->nullable();
            $table->unsignedBigInteger('cost_revision_after')->nullable();
        });
        foreach (['pos_orders', 'pos_refunds'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->unsignedBigInteger('costed_revenue_minor')->nullable();
                $table->unsignedBigInteger('cogs_minor')->nullable();
                $table->unsignedSmallInteger('uncosted_lines')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['pos_orders', 'pos_refunds'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['costed_revenue_minor', 'cogs_minor', 'uncosted_lines']));
        }
        Schema::table('pos_stock_movements', fn (Blueprint $table) => $table->dropColumn(['cost_minor', 'stock_value_after_minor', 'cost_revision_after']));
        Schema::table('pos_products', fn (Blueprint $table) => $table->dropColumn(['stock_value_minor', 'cost_revision']));
    }
};
