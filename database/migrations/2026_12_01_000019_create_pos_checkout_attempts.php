<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_checkout_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('draft_id')->nullable()->constrained('pos_orders')->restrictOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained('pos_orders')->restrictOnDelete();
            $table->string('state', 16);
            $table->dateTime('created_at');
            $table->index(['user_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_checkout_attempts');
    }
};
