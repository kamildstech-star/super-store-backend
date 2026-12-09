<?php

namespace Tests\Feature;

use App\Models\PosProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class PosRecoveryManifestTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as private runTestMigrations;
    }

    public function refreshDatabase(): void
    {
        $driver = config('database.default');
        $database = DB::connection()->getDatabaseName();
        if (! ($driver === 'sqlite' && $database === ':memory:')
            && ! (in_array($driver, ['mysql', 'mariadb'], true) && str_ends_with($database, '_test'))) {
            throw new \RuntimeException('Use in-memory SQLite or a dedicated SQL database ending in _test.');
        }
        $this->runTestMigrations();
    }

    public function test_manifest_checks_target_guards_and_hashes_data_and_images(): void
    {
        $this->seed();
        $disk = Storage::fake('local');
        $product = PosProduct::firstOrFail();
        $relative = 'pos-product-images/'.str_repeat('a', 40).'.png';
        $disk->put($relative, 'fixture image bytes');
        $product->forceFill(['image_path' => $relative])->save();
        $manifest = $disk->path('manifest.json');
        $command = 'pos:recovery-manifest';
        $guard = [
            '--expect-database' => DB::connection()->getDatabaseName(),
            '--expect-image-root' => $disk->path(''),
        ];

        $this->artisan($command, ['--expect-database' => 'wrong'] + $guard + ['--output' => $manifest])
            ->expectsOutputToContain('Database guard failed')->assertFailed();
        $this->artisan($command, ['--expect-image-root' => dirname($disk->path(''))] + $guard + ['--output' => $manifest])
            ->expectsOutputToContain('Storage guard failed')->assertFailed();
        $this->assertFileDoesNotExist($manifest);

        $this->artisan($command, $guard + ['--output' => $manifest])->assertSuccessful();
        $this->artisan($command, $guard + ['--output' => $manifest])->assertFailed(); // Don't overwrite.
        $contents = json_decode(file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $contents['format']);
        $this->assertSame(hash('sha256', 'fixture image bytes'), $contents['images'][$relative]);
        $this->assertSame(PosProduct::count(), $contents['tables']['pos_products']['rows']);
        $this->assertArrayHasKey('pos_order_counters', $contents['tables']); // Date PK, not id.
        $this->assertArrayNotHasKey('sessions', $contents['tables']);

        $this->artisan($command, $guard + ['--compare' => $manifest])->assertSuccessful();
        $disk->put($relative, 'changed bytes');
        $this->artisan($command, $guard + ['--compare' => $manifest])
            ->expectsOutputToContain('Product image files differ')->assertFailed();
        $disk->delete($relative);
        $this->artisan($command, $guard + ['--compare' => $manifest])
            ->expectsOutputToContain('Missing a referenced image')->assertFailed();

        $disk->put($relative, 'fixture image bytes');
        DB::table('pos_products')->where('id', $product->id)->update(['name' => 'Changed name']);
        $this->artisan($command, $guard + ['--compare' => $manifest])
            ->expectsOutputToContain('POS database rows differ')->assertFailed();
    }
}
