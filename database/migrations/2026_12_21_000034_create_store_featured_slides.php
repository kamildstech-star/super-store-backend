<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_featured_slides', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->unsignedSmallInteger('position');
            $table->boolean('active');
            $table->char('image_key', 64);
            $table->string('image_mime', 16);
            $table->longText('image_base64');
            $table->timestamps();
            $table->index(['active', 'position', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_featured_slides');
    }
};
