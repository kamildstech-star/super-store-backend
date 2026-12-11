<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_customers', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('email', 254)->unique();
            $table->string('password');
            $table->json('address')->nullable();
            $table->timestamps();
        });
        Schema::create('store_customer_sessions', function (Blueprint $table): void {
            $table->char('token_hash', 64)->primary();
            $table->foreignId('customer_id')->constrained('store_customers')->cascadeOnDelete();
            $table->timestamp('expires_at')->index();
        });
        Schema::create('store_orders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('customer_id')->constrained('store_customers')->restrictOnDelete();
            $table->uuid('attempt_id');
            $table->char('request_hash', 64);
            $table->string('status', 24)->default('pending');
            $table->json('address');
            $table->json('lines');
            $table->unsignedBigInteger('subtotal_minor');
            $table->unsignedBigInteger('delivery_fee_minor');
            $table->unsignedBigInteger('total_minor');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(['customer_id', 'attempt_id']);
            $table->index(['customer_id', 'created_at']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_orders');
        Schema::dropIfExists('store_customer_sessions');
        Schema::dropIfExists('store_customers');
    }
};
