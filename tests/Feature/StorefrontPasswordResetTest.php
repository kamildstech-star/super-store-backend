<?php

namespace Tests\Feature;

use App\Jobs\SendStoreCustomerPasswordReset;
use App\Mail\StoreCustomerResetLink;
use App\Models\User;
use App\Services\StoreCustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class StorefrontPasswordResetTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private migrateIsolatedDatabase; }

    private const OLD = 'old-fixture-password';
    private const NEW = 'new-fixture-password';
    private const EMAIL = 'reset-customer@example.test';
    private const FORGOT = '/api/store/customer/forgot-password';
    private const RESET = '/api/store/customer/reset-password';

    public function refreshDatabase(): void
    {
        $db = DB::connection();
        if (! ($db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:') &&
            ! ($db->getDriverName() === 'mysql' && str_ends_with($db->getDatabaseName(), '_test'))) {
            throw new \RuntimeException('Run this suite against an isolated test database.');
        }
        $this->migrateIsolatedDatabase();
    }

    private function enable(): void
    {
        config([
            'storefront.checkout_enabled' => true,
            'storefront.password_reset_origin' => 'http://localhost:3000',
        ]);
        Mail::fake();
    }

    private function signup(): array
    {
        return $this->postJson('/api/store/customer/register', [
            'name' => 'Reset fixture', 'email' => self::EMAIL, 'password' => self::OLD,
        ])->assertCreated()->json();
    }

    private function tokenFromMail(int $index = 0): string
    {
        $mail = Mail::sent(StoreCustomerResetLink::class)->get($index);
        $this->assertTrue($mail->hasTo(self::EMAIL));
        $this->assertSame('http://localhost:3000/reset-password', explode('#', $mail->resetUrl)[0]);
        $this->assertMatchesRegularExpression('/#token=[a-f0-9]{64}$/', $mail->resetUrl);
        $this->assertStringContainsString('Reset your password', $mail->render());
        return substr($mail->resetUrl, -64);
    }

    private function apply(string $token, string $password = self::NEW): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::RESET, ['token' => $token, 'password' => $password, 'password_confirmation' => $password]);
    }

    public function test_storefront_password_reset_requires_a_safe_origin_but_not_the_checkout_switch(): void
    {
        $this->getJson('/api/store/checkout/status')->assertJsonPath('password_reset_enabled', false);
        $this->postJson(self::FORGOT, ['email' => self::EMAIL])->assertNotFound();
        $this->enable();
        $this->getJson('/api/store/checkout/status')->assertJsonPath('password_reset_enabled', true);
        config(['storefront.password_reset_origin' => 'http://shop.example.test']);
        $this->postJson(self::FORGOT, ['email' => self::EMAIL])->assertNotFound();
        config(['storefront.password_reset_origin' => 'https://shop.example.test/untrusted']);
        $this->getJson('/api/store/checkout/status')->assertJsonPath('password_reset_enabled', false);
        config(['storefront.password_reset_origin' => 'https://shop.example.test']);
        $this->app->instance('env', 'production');
        config(['storefront.checkout_enabled' => false]);
        $this->getJson('/api/store/checkout/status')->assertJsonPath('enabled', false)->assertJsonPath('password_reset_enabled', true);
        $this->postJson(self::FORGOT, ['email' => 'prod-fixture@example.test'])->assertAccepted();
        $this->postJson('/api/store/customer/login', ['email' => self::EMAIL, 'password' => self::OLD])->assertNotFound();
        config(['storefront.password_reset_origin' => 'http://localhost:3000']);
        $this->getJson('/api/store/checkout/status')->assertJsonPath('password_reset_enabled', false);
    }

    public function test_storefront_password_reset_queue_does_not_reveal_account_existence_and_revokes_only_customer_sessions(): void
    {
        $this->enable();
        $customer = $this->signup();
        $staff = User::create(['name' => 'Staff', 'email' => self::EMAIL, 'password' => self::OLD]);
        $staffHash = $staff->getAuthPassword();
        $other = $this->postJson('/api/store/customer/register', ['name' => 'Other', 'email' => 'other@example.test', 'password' => self::OLD])->assertCreated()->json();
        $anotherSession = StoreCustomerSession::issue($customer['customer']['id']);

        $unknown = $this->postJson(self::FORGOT, ['email' => 'unknown@example.test'])->assertAccepted()->json();
        $known = $this->postJson(self::FORGOT, ['email' => strtoupper(self::EMAIL)], ['Origin' => 'https://untrusted.example.test'])->assertAccepted()->json();
        $this->assertSame($known, $unknown);
        $this->assertDatabaseCount('jobs', 2);
        foreach (DB::table('jobs')->pluck('payload') as $payload) {
            $this->assertStringNotContainsString(self::EMAIL, $payload);
            $this->assertStringNotContainsString('unknown@example.test', $payload);
        }
        Mail::assertNothingSent();
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => SendStoreCustomerPasswordReset::QUEUE, '--once' => true])->assertSuccessful();
        Mail::assertNothingSent();
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => SendStoreCustomerPasswordReset::QUEUE, '--once' => true])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        Mail::assertSentCount(1);
        $token = $this->tokenFromMail();
        $this->assertDatabaseHas('store_customer_password_resets', ['customer_id' => $customer['customer']['id'], 'token_hash' => hash('sha256', $token)]);
        $this->assertDatabaseMissing('store_customer_password_resets', ['token_hash' => $token]);

        $this->postJson(self::RESET, ['token' => $token, 'password' => self::NEW, 'password_confirmation' => 'mismatch'])->assertUnprocessable();
        $this->apply($token, str_repeat('é', 37))->assertUnprocessable();
        $this->apply($token)->assertOk()->assertJsonMissingPath('token');
        $this->apply($token)->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->withToken($customer['token'])->getJson('/api/store/customer/session')->assertOk()->assertJsonPath('customer', null);
        $this->withToken($anotherSession)->getJson('/api/store/customer/session')->assertOk()->assertJsonPath('customer', null);
        $this->withToken($other['token'])->getJson('/api/store/customer/session')->assertOk()->assertJsonPath('customer.id', $other['customer']['id']);
        $this->flushHeaders();
        $this->postJson('/api/store/customer/login', ['email' => self::EMAIL, 'password' => self::OLD])->assertUnprocessable();
        $this->postJson('/api/store/customer/login', ['email' => self::EMAIL, 'password' => self::NEW])->assertOk();
        $this->assertSame($staffHash, $staff->fresh()->getAuthPassword());
        $this->assertTrue(Hash::check(self::OLD, $staffHash));
    }

    public function test_storefront_password_reset_expires_and_limits_resends_and_stale_jobs(): void
    {
        $this->enable();
        $this->signup();
        (new SendStoreCustomerPasswordReset(self::EMAIL, now()->subMinutes(6)->timestamp))->handle();
        Mail::assertNothingSent();
        (new SendStoreCustomerPasswordReset(self::EMAIL, now()->timestamp))->handle();
        (new SendStoreCustomerPasswordReset(self::EMAIL, now()->timestamp))->handle();
        Mail::assertSentCount(1);
        $first = $this->tokenFromMail();
        $this->travel(2)->minutes();
        (new SendStoreCustomerPasswordReset(self::EMAIL, now()->timestamp))->handle();
        Mail::assertSentCount(2);
        $second = $this->tokenFromMail(1);
        $this->assertNotSame($first, $second);
        $this->apply($first)->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->travel(30)->minutes();
        $this->apply($second)->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->artisan('storefront:expire')->assertSuccessful();
        $this->assertDatabaseCount('store_customer_password_resets', 0);
    }

    public function test_storefront_password_reset_delivers_over_real_loopback_smtp_and_can_be_used_once(): void
    {
        $capture = tempnam(sys_get_temp_dir(), 'storefront-smtp-');
        $this->assertNotFalse($capture);
        $pipes = [];
        $process = proc_open([PHP_BINARY, base_path('tests/Fixtures/qa-smtp-receiver.php'), $capture], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        $this->assertIsResource($process);
        try {
            $port = (int) trim((string) fgets($pipes[1]));
            $this->assertGreaterThan(0, $port, 'Loopback SMTP listener did not start');
            config([
                'storefront.checkout_enabled' => true,

                'storefront.password_reset_origin' => 'https://staging.example.test',
                'mail.mailers.smtp.scheme' => 'smtp', 'mail.mailers.smtp.url' => null,
                'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => $port,
                'mail.mailers.smtp.username' => null, 'mail.mailers.smtp.password' => null,
                'mail.mailers.smtp.timeout' => 5,
                'mail.from.address' => 'shop-qa@example.test',
            ]);
            $this->signup();
            config(['storefront.checkout_enabled' => false]);
            $this->postJson(self::FORGOT, ['email' => self::EMAIL])->assertAccepted();
            $this->assertDatabaseCount('jobs', 1);
            $this->assertSame('', file_get_contents($capture));
            $this->artisan('queue:work', ['connection' => 'database', '--queue' => SendStoreCustomerPasswordReset::QUEUE, '--once' => true])->assertSuccessful();
            $this->assertDatabaseCount('jobs', 0);
            $mail = (string) file_get_contents($capture);
            // Never print captured mail or the reset link to CI logs.
            $this->assertTrue(str_contains($mail, 'RECIPIENT:'.self::EMAIL), 'Expected test inbox did not receive the message');
            $this->assertTrue(str_contains($mail, 'Reset your Market Select password'), 'Reset subject was missing');
            $decoded = quoted_printable_decode($mail);
            $found = preg_match('~https://staging\.example\.test/reset-password#token=([0-9a-f]{64})~', $decoded, $matches);
            $this->assertSame(1, $found, 'Reset link was missing or malformed');
            $this->apply($matches[1])->assertOk();
            $this->apply($matches[1])->assertUnprocessable();
            config(['storefront.checkout_enabled' => true]);
            $this->postJson('/api/store/customer/login', ['email' => self::EMAIL, 'password' => self::NEW])->assertOk();
            fwrite(STDOUT, "\n[QA] Queued reset reached the private SMTP inbox; link worked once and the new password signed in.\n");
        } finally {
            foreach ($pipes as $pipe) fclose($pipe);
            proc_terminate($process);
            proc_close($process);
            unlink($capture);
        }
    }
}
