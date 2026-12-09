<?php

namespace Tests\Feature;

use App\Models\PosCustomer;
use App\Models\PosOrder;
use App\Models\PosProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosStoreSettingsTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as private runTestMigrations;
    }

    private const PATH = '/api/pos/settings';

    public function refreshDatabase(): void
    {
        $database = $this->app['db']->connection()->getDatabaseName();
        $driver = config('database.default');
        if (! ($driver === 'sqlite' && $database === ':memory:')
            && ! ($driver === 'mysql' && str_ends_with($database, '_test'))) {
            throw new \RuntimeException('Use in-memory SQLite or a dedicated MySQL database ending in _test.');
        }
        $this->runTestMigrations();
    }

    private function operator(): User
    {
        return User::create(['name' => 'Test cashier', 'email' => 'store@example.test', 'password' => 'fixture-password']);
    }

    private function settings(int $revision, string $name): array
    {
        return ['revision' => $revision, 'name' => $name, 'address' => "42 Market Road\nLahore",
            'phone' => '+92 300 555 0100', 'receipt_footer' => 'Thank you for shopping with us!'];
    }

    public function test_settings_are_auth_protected_validated_and_reject_stale_overwrites(): void
    {
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->putJson(self::PATH, $this->settings(1, 'Unauthorized store'))->assertUnauthorized();
        $this->actingAs($this->operator())->getJson(self::PATH)->assertOk()
            ->assertJsonPath('name', 'Super Store')->assertJsonPath('revision', 1)->assertJsonPath('address', null)
            ->assertJsonPath('receipt_width_mm', 80)->assertJsonPath('currency', 'PKR')->assertJsonPath('timezone', 'Asia/Karachi');
        $this->putJson(self::PATH, $this->settings(1, ''))->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->putJson(self::PATH, $this->settings(1, "New\nline"))->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->putJson(self::PATH, $this->settings(1, 'My store') + ['currency' => 'USD', 'timezone' => 'UTC'])
            ->assertUnprocessable()->assertJsonValidationErrors(['currency', 'timezone']);

        $body = $this->settings(1, 'My store');
        $saved = $this->putJson(self::PATH, $body)->assertOk()->assertJsonPath('revision', 2)->json();
        $this->putJson(self::PATH, $body)->assertOk()->assertExactJson($saved);
        $this->putJson(self::PATH, $this->settings(1, 'Stale store'))->assertConflict();
        $this->getJson(self::PATH)->assertOk()->assertExactJson($saved);

        $cleared = ['revision' => 2, 'name' => 'My store', 'address' => null, 'phone' => null, 'receipt_footer' => null];
        $this->putJson(self::PATH, $cleared)->assertOk()->assertJsonPath('revision', 3)
            ->assertJsonPath('address', null)->assertJsonPath('phone', null)->assertJsonPath('receipt_footer', null);
    }

    public function test_receipt_width_is_a_store_setting_with_compatibility_and_conflict_protection(): void
    {
        $this->actingAs($this->operator());
        $initial = $this->settings(1, 'Test shop');
        $this->putJson(self::PATH, $initial + ['receipt_width_mm' => 72])->assertUnprocessable()
            ->assertJsonValidationErrors('receipt_width_mm');
        $response = $this->putJson(self::PATH, $initial + ['receipt_width_mm' => 58])->assertOk()
            ->assertJsonPath('receipt_width_mm', 58)->assertJsonPath('revision', 2)->json();
        $this->putJson(self::PATH, $initial + ['receipt_width_mm' => '58'])->assertOk()->assertExactJson($response);
        $this->putJson(self::PATH, $initial + ['receipt_width_mm' => 80])->assertConflict();
        $this->putJson(self::PATH, $this->settings(2, 'Renamed by older client'))->assertOk()
            ->assertJsonPath('receipt_width_mm', 58)->assertJsonPath('revision', 3);
        $this->putJson(self::PATH, $this->settings(3, 'Renamed by older client') + ['receipt_width_mm' => 80])
            ->assertOk()->assertJsonPath('receipt_width_mm', 80)->assertJsonPath('revision', 4);
    }

    public function test_receipt_language_defaults_to_english_and_saves_without_changing_other_settings(): void
    {
        $this->actingAs($this->operator())->getJson(self::PATH)
            ->assertOk()->assertJsonPath('receipt_language', 'en');
        $body = $this->settings(1, 'My shop');
        $this->putJson(self::PATH, $body + ['receipt_language' => 'ar'])->assertUnprocessable()
            ->assertJsonValidationErrors('receipt_language');
        $urdu = $body + ['receipt_language' => 'ur'];
        $saved = $this->putJson(self::PATH, $urdu)->assertOk()->assertJsonPath('receipt_language', 'ur')
            ->assertJsonPath('receipt_width_mm', 80)->assertJsonPath('revision', 2)->json();
        $this->putJson(self::PATH, $urdu)->assertOk()->assertExactJson($saved);
        $this->putJson(self::PATH, $body + ['receipt_language' => 'en'])->assertConflict();
        $this->putJson(self::PATH, $this->settings(2, 'Older client'))->assertOk()
            ->assertJsonPath('receipt_language', 'ur')->assertJsonPath('revision', 3);
        $this->putJson(self::PATH, $this->settings(3, 'Older client') + ['receipt_language' => 'en'])->assertOk()
            ->assertJsonPath('receipt_language', 'en')->assertJsonPath('revision', 4);
    }

    public function test_khata_switch_hides_new_credit_without_losing_ledgers_or_returns(): void
    {
        $this->seed();
        $operator = $this->operator();
        $this->actingAs($operator);
        $this->getJson('/api/pos/auth/session')->assertOk()->assertJsonPath('user.id', $operator->id);
        $customer = PosCustomer::create(['name' => 'Khata switch customer']);
        PosProduct::where('sku', 'MIN-01')->firstOrFail()->forceFill(['stock_milli' => 3000])->save();
        $entries = '/api/pos/khata/'.$customer->id.'/entries';
        $opening = ['kind' => 'opening', 'reference' => 'Legacy book', 'amount_minor' => 15000,
            'request_id' => (string) Str::uuid()];
        $entryId = $this->postJson($entries, $opening)->assertCreated()->json('entry.id');
        $credit = [
            'customer_id' => $customer->id, 'payment_method' => 'credit', 'cash_received_minor' => 0,
            'request_id' => (string) Str::uuid(),
            'lines' => [['sku' => 'MIN-01', 'qty' => 1, 'price_minor' => 50000, 'discount' => 0]],
        ];
        $order = $this->postJson('/api/pos/checkout', $credit)->assertCreated()->json('id');
        $body = $this->settings(1, 'Super Store');
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('khata_enabled', true);
        $this->putJson(self::PATH, $body + ['khata_enabled' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('khata_enabled');
        $saved = $this->putJson(self::PATH, $body + ['khata_enabled' => false])->assertOk()
            ->assertJsonPath('khata_enabled', false)->assertJsonPath('revision', 2)->json();
        $this->putJson(self::PATH, $body + ['khata_enabled' => false])->assertOk()->assertExactJson($saved);
        $this->putJson(self::PATH, $body + ['khata_enabled' => true])->assertConflict();
        $this->putJson(self::PATH, $this->settings(2, 'Renamed by older client'))->assertOk()
            ->assertJsonPath('khata_enabled', false)->assertJsonPath('revision', 3);

        // A late confirmation is not another balance change. New actions are disabled.
        $this->getJson('/api/pos/khata')->assertConflict();
        $this->getJson($entries.'/'.$opening['request_id'])->assertOk()->assertJsonPath('entry.id', $entryId);
        $this->postJson($entries, $opening)->assertOk()->assertJsonPath('entry.id', $entryId);
        $this->postJson($entries, array_replace($opening, ['request_id' => (string) Str::uuid()]))->assertConflict();
        $this->postJson('/api/pos/checkout', $credit)->assertOk()->assertJsonPath('id', $order);
        $new = array_replace($credit, ['request_id' => (string) Str::uuid()]);
        $this->postJson('/api/pos/checkout', $new)->assertConflict();
        $this->postJson('/api/pos/checkout', array_replace($new, ['payment_method' => 'cash', 'cash_received_minor' => 50000]))->assertCreated();

        $path = '/api/pos/orders/'.$order;
        $this->getJson($path)->assertOk()->assertJsonPath('credit_minor', 50000);
        $lines = [['line' => 0, 'qty_milli' => 1000, 'restock' => true]];
        $quote = $this->postJson($path.'/refund-preview', compact('lines'))->assertOk()->json('quote');
        $this->postJson($path.'/refunds', [
            'request_id' => (string) Str::uuid(), 'reason' => 'Return while hidden', 'quote' => $quote, 'lines' => $lines,
        ])->assertCreated()->assertJsonPath('credit_reduction_minor', '50000')->assertJsonPath('cash_refund_minor', '0');

        $this->putJson(self::PATH, $this->settings(3, 'Renamed by older client') + ['khata_enabled' => true])
            ->assertOk()->assertJsonPath('khata_enabled', true)->assertJsonPath('revision', 4);
        $this->getJson('/api/pos/khata/'.$customer->id)->assertOk()
            ->assertJsonPath('balance_minor', '15000')->assertJsonCount(3, 'entries');
    }

    public function test_logo_upload_is_authenticated_validated_and_replay_safe(): void
    {
        $this->getJson(self::PATH.'/logos/'.str_repeat('0', 64))->assertUnauthorized();
        $this->actingAs($this->operator());
        $this->putJson(self::PATH, $this->settings(1, 'No external logo') + ['logo_url' => 'https://example.test/logo.png'])
            ->assertUnprocessable()->assertJsonValidationErrors('logo_url');
        $this->withHeader('Accept', 'application/json')->post(self::PATH, $this->settings(1, 'Market') + [
            '_method' => 'PUT',
            'logo' => UploadedFile::fake()->createWithContent('not-a-logo.png', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
        ])->assertUnprocessable()->assertJsonValidationErrors('logo');
        $this->withHeader('Accept', 'application/json')->post(self::PATH, $this->settings(1, 'Market') + [
            '_method' => 'PUT',
            'logo' => UploadedFile::fake()->createWithContent('too-wide.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAABkEAAAABCAIAAADmeJ49AAAAIklEQVR4nO3CQREAAAgDIBushpnsH8Qae8Axe1FVVVXV5g8e0Ir/tPYHjwAAAABJRU5ErkJggg==')),
        ])->assertUnprocessable()->assertJsonValidationErrors('logo');

        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAIAAAASFvFNAAAAEElEQVR4nGOw0faDIAY4CwAqFAQ/ptn4XQAAAABJRU5ErkJggg==');
        $payload = fn () => $this->settings(1, 'Market') + [
            '_method' => 'PUT', 'logo' => UploadedFile::fake()->createWithContent('logo.png', $bytes),
        ];
        $this->post(self::PATH, $payload() + ['remove_logo' => '1'])->assertUnprocessable();
        $saved = $this->post(self::PATH, $payload())->assertOk()->assertJsonPath('revision', 2)->json();
        $this->post(self::PATH, $payload())->assertOk()->assertExactJson($saved);
        $this->assertDatabaseCount('pos_store_logos', 1);
        $url = self::PATH.'/logos/'.hash('sha256', $bytes);
        $this->assertSame($url, $saved['logo_url']);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff')->assertContent($bytes);
        $this->putJson(self::PATH, $this->settings(1, 'Market') + ['remove_logo' => true])->assertConflict();
        $removed = $this->putJson(self::PATH, $this->settings(2, 'Market') + ['remove_logo' => true])->assertOk()
            ->assertJsonPath('revision', 3)->assertJsonPath('logo_url', null)->json();
        $this->putJson(self::PATH, $this->settings(2, 'Market') + ['remove_logo' => true])->assertOk()->assertExactJson($removed);
        $this->get($url)->assertOk()->assertContent($bytes);
    }

    public function test_receipt_branding_is_captured_at_sale_and_refund_posting_and_preserved_on_reprint(): void
    {
        $this->seed();
        $operator = $this->operator();
        $this->actingAs($operator);
        PosProduct::where('sku', 'MIN-01')->firstOrFail()->forceFill(['stock_milli' => 4000])->save();
        $old = PosOrder::create([
            'user_id' => $operator->id, 'request_id' => (string) Str::uuid(), 'cashier' => $operator->name,
            'line_count' => 0, 'total_minor' => 0, 'lines' => [],
        ]);

        $firstLogo = $this->withHeader('Accept', 'application/json')->post(self::PATH, $this->settings(1, 'Market One') + [
            '_method' => 'PUT',
            'logo' => UploadedFile::fake()->createWithContent('first.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAIAAAASFvFNAAAAEElEQVR4nGOw0faDIAY4CwAqFAQ/ptn4XQAAAABJRU5ErkJggg==')),
        ])->assertOk()->json('logo_url');
        $sale = [
            'request_id' => (string) Str::uuid(), 'payment_method' => 'cash', 'cash_received_minor' => 6000,
            'lines' => [['sku' => 'MIN-01', 'qty' => 1, 'price_minor' => 6000, 'discount' => 0]],
        ];
        $posted = $this->postJson('/api/pos/checkout', $sale)->assertCreated()
            ->assertJsonMissingPath('receipt_store.receipt_width_mm')
            ->assertJsonPath('receipt_store.name', 'Market One')->assertJsonPath('receipt_store.logo_url', $firstLogo)->assertJsonPath('receipt_store.phone', '+92 300 555 0100')->json();
        $secondLogo = $this->post(self::PATH, $this->settings(2, 'Market Two') + [
            '_method' => 'PUT',
            'logo' => UploadedFile::fake()->createWithContent('second.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAADCAIAAAA2iEnWAAAAEElEQVR4nGNICagAIgYUCgBJcQcJ9aFKJgAAAABJRU5ErkJggg==')),
        ])->assertOk()->json('logo_url');
        $this->assertNotSame($firstLogo, $secondLogo);
        $this->get($firstLogo)->assertOk();
        $this->getJson('/api/pos/orders/'.$old->id)->assertOk()->assertJsonPath('receipt_store', null);
        $order = '/api/pos/orders/'.$posted['id'];
        $this->getJson($order)->assertOk()->assertJsonPath('receipt_store.name', 'Market One')->assertJsonPath('receipt_store.logo_url', $firstLogo);
        $this->postJson('/api/pos/checkout', $sale)->assertOk()->assertJsonPath('receipt_store.name', 'Market One')->assertJsonPath('receipt_store.logo_url', $firstLogo);

        $lines = [['line' => 0, 'qty_milli' => 1000, 'restock' => true]];
        $quote = $this->postJson($order.'/refund-preview', compact('lines'))->assertOk()->json('quote');
        $refundBody = ['lines' => $lines, 'request_id' => (string) Str::uuid(), 'reason' => 'Returned', 'quote' => $quote];
        $refund = $this->postJson($order.'/refunds', $refundBody)->assertCreated()
            ->assertJsonPath('receipt_store.name', 'Market Two')->assertJsonPath('receipt_store.logo_url', $secondLogo)->assertJsonMissingPath('receipt_store.receipt_width_mm')->json();
        $this->putJson(self::PATH, $this->settings(3, 'Market Three') + ['remove_logo' => true])->assertOk()->assertJsonPath('logo_url', null);
        $this->getJson('/api/pos/refunds/'.$refund['id'])->assertOk()->assertJsonPath('receipt_store.name', 'Market Two')->assertJsonPath('receipt_store.logo_url', $secondLogo);
        $this->postJson($order.'/refunds', $refundBody)->assertOk()->assertJsonPath('receipt_store.name', 'Market Two')->assertJsonPath('receipt_store.logo_url', $secondLogo);
    }
}
