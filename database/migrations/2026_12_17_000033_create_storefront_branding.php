<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storefront_branding', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('name', 60);
            $table->unsignedInteger('revision')->default(1);
            $table->char('logo_digest', 64)->nullable();
            $table->string('logo_mime', 24)->nullable();
            $table->longText('logo_base64')->nullable();
        });
        DB::table('storefront_branding')->insert(['id' => 1, 'name' => 'Super Store']);
    }

    public function down(): void
    {
        Schema::dropIfExists('storefront_branding');
    }
};
