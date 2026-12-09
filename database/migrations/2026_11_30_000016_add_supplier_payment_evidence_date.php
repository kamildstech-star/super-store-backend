<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_supplier_payments', fn (Blueprint $table) => $table->date('evidence_as_of')->nullable());
    }

    public function down(): void
    {
        // The historical rows are real supplier ledger records. Do not delete or change
        // money amounts when removing this optional date column.
        Schema::table('pos_supplier_payments', fn (Blueprint $table) => $table->dropColumn('evidence_as_of'));
    }
};
