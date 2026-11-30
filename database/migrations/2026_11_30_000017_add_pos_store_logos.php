<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_store_logos', function (Blueprint $table): void {
            $table->char('digest', 64)->primary();
            $table->string('mime', 24);
            $table->longText('contents_base64');
        });
        Schema::table('pos_store_settings', fn (Blueprint $table) => $table->char('logo_digest', 64)->nullable());
    }

    public function down(): void
    {
        Schema::table('pos_store_settings', fn (Blueprint $table) => $table->dropColumn('logo_digest'));
        Schema::dropIfExists('pos_store_logos');
    }
};
