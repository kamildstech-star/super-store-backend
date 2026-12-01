<?php

use App\Services\PosSaleAmounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL can commit the DDL before the backfill. A failed backfill can be rerun safely.
        if (! Schema::hasColumn('pos_orders', 'gross_minor')) {
            Schema::table('pos_orders', function (Blueprint $table): void {
                $table->unsignedBigInteger('gross_minor')->nullable();
            });
        }

        DB::table('pos_orders')->select('id', 'lines')->whereNotNull('finalized_at')
            ->whereNull('gross_minor')->chunkById(250, function ($orders): void {
                DB::transaction(function () use ($orders): void {
                    foreach ($orders as $order) {
                        $lines = json_decode($order->lines, true, 512, JSON_THROW_ON_ERROR);
                        DB::table('pos_orders')->where('id', $order->id)->whereNull('gross_minor')
                            ->update(['gross_minor' => PosSaleAmounts::grossMinor($lines)]);
                    }
                });
            });
    }

    public function down(): void
    {
        Schema::table('pos_orders', fn (Blueprint $table) => $table->dropColumn('gross_minor'));
    }
};
