<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_customer_password_resets', function (Blueprint $table): void {
            $table->foreignId('customer_id')->primary()->constrained('store_customers')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            // Both values are set explicitly by the app. Legacy MariaDB TIMESTAMP
            // defaults can apply a zero expiry, which strict SQL mode rejects.
            $table->dateTime('issued_at');
            $table->dateTime('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_customer_password_resets');
    }
};
