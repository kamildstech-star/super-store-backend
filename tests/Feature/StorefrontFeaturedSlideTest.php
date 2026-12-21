<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StorefrontFeaturedSlideTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private migrateIsolatedDatabase; }

    private const STAFF = '/api/pos/settings/featured-slides';

    private const PUBLIC_LIST = '/api/store/featured-slides';

    public function refreshDatabase(): void
    {
        $db = DB::connection();
        if (! ($db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:') &&
            ! ($db->getDriverName() === 'mysql' && str_ends_with($db->getDatabaseName(), '_test'))) {
            throw new \RuntimeException('Run this suite against an isolated test database.');
        }
        $this->migrateIsolatedDatabase();
    }

    private function photo(int $color = 0): UploadedFile
    {
        // A real one-pixel PNG without a GD dependency on the test runner.
        $chunk = static fn (string $type, string $data): string =>
            pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress(pack('CCCC', 0, $color, 20, 30))).$chunk('IEND', '');

        return UploadedFile::fake()->createWithContent('product.png', $png);
    }

    public function test_storefront_staff_manage_slides_and_only_active_ordered_slides_and_images_are_public(): void
    {
        $this->getJson(self::STAFF)->assertUnauthorized();
        $this->postJson(self::STAFF, [])->assertUnauthorized();
        $this->getJson(self::PUBLIC_LIST)->assertOk()->assertExactJson(['slides' => []]);

        $this->actingAs(User::query()->create([
            'name' => 'Test Operator', 'email' => 'featured-slides@example.test', 'password' => 'fixture-only',
        ]));

        $data = ['name' => 'Rice', 'position' => '20', 'active' => '1'];
        $rice = $this->post(self::STAFF, $data + ['image' => $this->photo()], ['Accept' => 'application/json'])
            ->assertCreated()->json('slides.0');
        $this->post(self::STAFF, ['name' => 'Lentils', 'position' => '10', 'active' => '1', 'image' => $this->photo(1)],
            ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('slides.0.name', 'Lentils');
        $draft = $this->post(self::STAFF, ['name' => 'Hidden item', 'position' => '1', 'active' => '0', 'image' => $this->photo(2)],
            ['Accept' => 'application/json'])->assertCreated()->json('slides.0');

        $suffix = '/'.$rice['id'].'/image/'.$rice['image_key'];
        $draftSuffix = '/'.$draft['id'].'/image/'.$draft['image_key'];
        $image = $this->get(self::PUBLIC_LIST.$suffix)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(hash('sha256', $image->getContent()), $rice['image_key']);
        $this->get(self::STAFF.$draftSuffix)->assertOk();
        $this->get(self::PUBLIC_LIST.$draftSuffix)->assertNotFound();
        $this->getJson(self::PUBLIC_LIST)->assertOk()->assertJsonCount(2, 'slides')
            ->assertJsonPath('slides.0.name', 'Lentils')->assertJsonPath('slides.1.name', 'Rice')
            ->assertJsonMissingPath('slides.0.active')->assertJsonMissingPath('slides.0.position');

        $edit = self::STAFF.'/'.$rice['id'];
        $this->postJson($edit, array_replace($data, ['name' => 'Basmati Rice']))->assertOk()
            ->assertJsonPath('slides.2.image_key', $rice['image_key']);
        $newKey = $this->post($edit, $data + ['image' => $this->photo(3)], ['Accept' => 'application/json'])
            ->assertOk()->json('slides.2.image_key');
        $this->assertNotSame($rice['image_key'], $newKey);
        $this->get(self::PUBLIC_LIST.$suffix)->assertNotFound();

        $this->postJson($edit, array_replace($data, ['active' => '0']))->assertOk();
        $this->get(self::PUBLIC_LIST.'/'.$rice['id'].'/image/'.$newKey)->assertNotFound();
        $this->deleteJson($edit)->assertOk()->assertJsonCount(2, 'slides');
        $this->get(self::STAFF.'/'.$rice['id'].'/image/'.$newKey)->assertNotFound();
    }

    public function test_storefront_rejects_missing_or_non_raster_image_and_caps_slide_count(): void
    {
        $this->actingAs(User::query()->create([
            'name' => 'Test Operator', 'email' => 'featured-slides@example.test', 'password' => 'fixture-only',
        ]));
        $input = ['name' => 'Sample', 'position' => '1', 'active' => '1'];
        $this->postJson(self::STAFF, $input)->assertUnprocessable()->assertJsonValidationErrors('image');
        $svg = UploadedFile::fake()->createWithContent('bad.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $this->post(self::STAFF, $input + ['image' => $svg], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('image');

        for ($i = 0; $i < 12; $i++) {
            $this->post(self::STAFF, $input + ['image' => $this->photo()], ['Accept' => 'application/json'])->assertCreated();
        }
        $this->post(self::STAFF, $input + ['image' => $this->photo()], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->assertDatabaseCount('store_featured_slides', 12);
    }
}
