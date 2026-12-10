<?php

namespace Tests\Feature;

use App\Models\PosProduct;
use App\Models\User;
use App\Services\PosOnlineStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class StorefrontStockRaceTest extends TestCase
{
    public function test_storefront_last_pack_is_serialized_between_two_mysql_connections(): void
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This test needs real MySQL row locks.');
        }
        $this->assertStringEndsWith('_test', $db->getDatabaseName());
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $this->seed();
        $actor = User::create(['name' => 'Race manager', 'email' => 'race-manager@example.test', 'password' => 'fixture-password']);
        $product = PosProduct::whereHas('unit', fn ($q) => $q->where('quantity_precision', 0))->firstOrFail();
        $product->forceFill(['online_published' => true, 'stock_milli' => 1000, 'stock_value_minor' => null])->save();
        $hold = (string) Str::uuid();

        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $db = Illuminate\Support\Facades\DB::connection();
            if ($db->getDriverName() !== 'mysql' || ! str_ends_with($db->getDatabaseName(), '_test')) exit(3);
            $db->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $sell = function () use ($db, $argv): void {
                $db->transaction(function () use ($argv): void {
                    $product = App\Models\PosProduct::with('unit')->lockForUpdate()->findOrFail((int) $argv[1]);
                    App\Services\PosInventory::move($product, App\Models\User::findOrFail((int) $argv[2]), 'sale', -1000, 'Last pack fixture');
                });
            };
            try {
                $sell();
                echo "SOLD BEFORE HOLD COMMITTED\n";
                exit(4);
            } catch (Illuminate\Database\QueryException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1205) throw $e;
                echo "BLOCKED BY ROW LOCK\n";
            }
            $db->statement('SET SESSION innodb_lock_wait_timeout = 8');
            try {
                $sell();
                echo "SOLD\n";
            } catch (Illuminate\Validation\ValidationException $e) {
                if (! str_contains($e->errors()['quantity'][0] ?? '', 'reserved')) throw $e;
                echo "RESERVED\n";
            }
            PHP;
        $buyer = new Process([PHP_BINARY, '-r', $worker, (string) $product->id, (string) $actor->id], base_path(), timeout: 20);
        try {
            $db->beginTransaction();
            PosOnlineStock::reserve($hold, [$product->id => 1000]);
            $buyer->start();
            $this->assertTrue(
                $buyer->waitUntil(fn ($type, $output) => str_contains($output, 'BLOCKED BY ROW LOCK')),
                $buyer->getOutput().$buyer->getErrorOutput(),
            );
            $this->assertTrue($buyer->isRunning());
            $db->commit();
            $buyer->wait();
            $this->assertTrue($buyer->isSuccessful(), $buyer->getErrorOutput());
            $this->assertStringContainsString('RESERVED', $buyer->getOutput());
            $this->assertStringNotContainsString('SOLD', $buyer->getOutput());
            $this->assertDatabaseHas('pos_products', ['id' => $product->id, 'stock_milli' => 1000, 'reserved_milli' => 1000]);
        } finally {
            while ($db->transactionLevel() > 0) {
                $db->rollBack();
            }
            if ($buyer->isRunning()) {
                $buyer->stop(1);
            }
        }
    }
}
