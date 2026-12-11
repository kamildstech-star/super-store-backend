<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_checkout_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('accepting_orders')->default(false);
            $table->unsignedInteger('revision')->default(1);
        });
        DB::table('store_checkout_settings')->insert(['id' => 1]);
        Schema::create('store_delivery_zones', function (Blueprint $table): void {
            $table->id();
            $table->string('city', 80);
            $table->string('area', 100);
            $table->char('name_key', 64)->unique();
            $table->unsignedInteger('fee_minor');
            $table->string('estimate', 80)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_delivery_zones');
        Schema::dropIfExists('store_checkout_settings');
    }
};
