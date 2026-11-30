<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PosBackupGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosLocalBackupTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as private runTestMigrations;
    }

    private const API = '/api/pos/settings/backup';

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

    private function signInFixture(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $this->actingAs(User::create(['name' => 'Backup operator', 'email' => 'backup@example.test', 'password' => 'operator-password']));
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    }

    public function test_backup_is_off_by_default_and_requires_auth_local_mode_and_loopback(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        $this->postJson(self::API)->assertUnauthorized();

        $this->signInFixture();
        $this->getJson(self::API)->assertOk()->assertExactJson(['enabled' => false]);
        $this->postJson(self::API)->assertForbidden();
        config()->set('pos.backup.enabled', true);
        $this->getJson(self::API)->assertOk()->assertExactJson(['enabled' => false]);
        $this->app['env'] = 'local';
        $this->getJson(self::API)->assertOk()->assertExactJson(['enabled' => true]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.14'])->getJson(self::API)->assertExactJson(['enabled' => false]);
        $this->withServerVariables(['REMOTE_ADDR' => '::1'])->getJson('http://store.example.test'.self::API)->assertExactJson(['enabled' => false]);
        $this->withHeader('X-Forwarded-For', '198.51.100.14')->getJson(self::API)->assertExactJson(['enabled' => false]);
        $this->postJson(self::API)->assertForbidden();
    }

    public function test_password_and_pause_are_required_and_backup_and_business_writes_exclude_each_other(): void
    {
        $this->signInFixture();
        $this->app['env'] = 'local';
        config()->set('pos.backup.enabled', true);
        $body = ['password' => 'operator-password', 'request_id' => (string) Str::uuid(), 'writers_paused' => true];

        $this->postJson(self::API, array_replace($body, ['writers_paused' => false]))
            ->assertUnprocessable()->assertJsonValidationErrors('writers_paused');
        $this->postJson(self::API, array_replace($body, ['password' => 'wrong']))
            ->assertUnprocessable()->assertJsonPath('message', 'The current POS password did not match.');
        $this->postJson(self::API, array_replace($body, ['request_id' => '../../scratch']))
            ->assertUnprocessable()->assertJsonValidationErrors('request_id');

        PosBackupGate::run(false, function () use ($body) {
            $this->postJson(self::API, $body)->assertStatus(423);
        });

        PosBackupGate::run(true, function () {
            $this->postJson('/api/pos/management/suppliers', ['name' => 'Concurrent supplier'])->assertStatus(423);
            $this->getJson('/api/pos/management/suppliers')->assertOk();
        });
        $this->assertDatabaseMissing('pos_suppliers', ['name' => 'Concurrent supplier']);
        $this->postJson('/api/pos/management/suppliers', ['name' => 'After backup'])->assertCreated();
    }
}
