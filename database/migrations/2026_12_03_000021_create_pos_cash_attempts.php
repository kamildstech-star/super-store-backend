<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_cash_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('kind', 8);
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('state', 12)->default('pending');
            $table->unsignedBigInteger('result_id')->nullable();
            $table->string('rejection', 500)->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->index(['user_id', 'acknowledged_at', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_cash_attempts');
    }
};
