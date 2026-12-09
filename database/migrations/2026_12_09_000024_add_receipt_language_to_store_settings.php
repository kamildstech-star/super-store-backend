<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_store_settings', function (Blueprint $table): void {
            $table->string('receipt_language', 2)->default('en');
        });
    }

    public function down(): void
    {
        Schema::table('pos_store_settings', function (Blueprint $table): void {
            $table->dropColumn('receipt_language');
        });
    }
};
