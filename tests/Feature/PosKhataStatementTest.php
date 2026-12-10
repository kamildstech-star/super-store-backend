<?php

namespace Tests\Feature;

use App\Models\PosCustomer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosKhataStatementTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as private runTestMigrations;
    }

    public function refreshDatabase(): void
    {
        $connection = $this->app['db']->connection();
        $driver = $connection->getDriverName();
        $name = $connection->getDatabaseName();
        if (! ($driver === 'sqlite' && $name === ':memory:') && ! ($driver === 'mysql' && str_ends_with($name, '_test'))) {
            throw new \RuntimeException('Use in-memory SQLite or an isolated MySQL test database.');
        }
        $this->runTestMigrations();
    }

    public function test_udhar_receipts_statement_is_historical_complete_and_customer_scoped(): void
    {
        $actor = User::create(['name' => 'Statement operator', 'email' => 'statement-operator@example.test', 'password' => 'fixture-password']);
        $customer = PosCustomer::create(['name' => 'Statement customer']);
        $other = PosCustomer::create(['name' => 'Different customer']);
        $base = '/api/pos/khata/'.$customer->id.'/statement';
        $date = fn ($from, $to) => '?'.http_build_query(compact('from', 'to'));
        $day = $date('2025-12-10', '2025-12-10');
        $insert = fn ($c, $kind, $amount, $created, $extra = []) => DB::table('pos_khata_entries')->insertGetId($extra + [
            'customer_id' => $c->id, 'user_id' => $actor->id, 'kind' => $kind,
            'amount_minor' => $amount, 'created_at' => $created,
        ]);
        $insert($customer, 'opening', 60000, '2025-12-09 18:59:59');
        $payment = $insert($customer, 'collection', -20000, '2025-12-09 19:00:00', ['reference' => 'Private collection note']);
        $insert($customer, 'reversal', 20000, '2025-12-10 19:00:00', ['reverses_id' => $payment, 'reason' => 'Private reversal reason']);
        $insert($other, 'opening', 99999, '2025-12-10 10:00:00');
        $customer->delete();

        $this->getJson($base.$day)->assertUnauthorized();
        $this->actingAs($actor)->getJson($base)->assertUnprocessable()->assertJsonValidationErrors(['from', 'to']);
        $this->getJson($base.$date('2025-12-11', '2025-12-10'))->assertUnprocessable();
        $this->getJson($base.$date('2024-01-01', '2025-12-10'))->assertUnprocessable();
        $this->getJson($base.$date('2099-12-10', '2099-12-10'))->assertUnprocessable();
        $this->getJson($base.$day)->assertOk()
            ->assertJsonPath('customer.id', $customer->id)->assertJsonPath('range.timezone', 'Asia/Karachi')
            ->assertJsonPath('opening_minor', '60000')->assertJsonPath('closing_minor', '40000')
            ->assertJsonPath('entries.0.amount_minor', '-20000')->assertJsonPath('entries.0.reference', 'KH-'.$payment)
            ->assertJsonMissingPath('entries.0.reversed_by')->assertJsonCount(1, 'entries');
        $this->getJson($base.$date('2025-12-11', '2025-12-11'))->assertOk()
            ->assertJsonPath('opening_minor', '40000')->assertJsonPath('closing_minor', '60000')
            ->assertJsonPath('entries.0.reverses_id', $payment)->assertJsonMissingPath('entries.0.reason');
        $this->getJson($base.$date('2025-12-12', '2025-12-12'))->assertOk()
            ->assertJsonPath('opening_minor', '60000')->assertJsonPath('closing_minor', '60000')->assertJsonCount(0, 'entries');

        $insert($customer, 'sale', 300000, '2025-12-12 12:00:00', ['reference' => '2025-12-12 #0001']);
        $insert($customer, 'return', -260000, '2025-12-12 12:00:01');
        for ($i = 0; $i < 22; $i++) {
            $insert($customer, 'opening', 100, '2025-12-12 12:00:02');
        }
        $this->getJson($base.$date('2025-12-12', '2025-12-12'))->assertOk()->assertJsonCount(24, 'entries')
            ->assertJsonPath('entries.0.reference', '2025-12-12 #0001')->assertJsonPath('entries.0.amount_minor', '300000')
            ->assertJsonPath('entries.1.amount_minor', '-260000')->assertJsonPath('closing_minor', '102200');

        DB::table('pos_store_settings')->where('id', 1)->update(['khata_enabled' => false]);
        $this->getJson($base.$day)->assertConflict();
    }
}
