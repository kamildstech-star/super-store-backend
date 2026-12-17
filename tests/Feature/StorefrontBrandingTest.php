<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StorefrontBrandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_storefront_branding_is_public_to_read_but_only_pos_can_change_it(): void
    {
        $api = '/api/pos/settings/storefront-branding';
        $public = '/api/store/branding';
        $this->getJson($public)->assertExactJson(['name' => 'Super Store', 'logo_key' => null]);
        $this->getJson($api)->assertUnauthorized();
        $this->putJson($api, ['name' => 'Guest', 'revision' => 1])->assertUnauthorized();

        $this->actingAs(User::create(['name' => 'QA operator', 'email' => 'branding@example.test', 'password' => 'fixture-password']));
        $logo = UploadedFile::fake()->createWithContent('logo.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='
        ));
        $originalReceiptName = DB::table('pos_store_settings')->where('id', 1)->value('name');
        $updated = $this->withHeader('Accept', 'application/json')->post($api, [
            '_method' => 'PUT', 'name' => 'Faisalabad Grocers', 'revision' => '1', 'logo' => $logo,
        ])->assertOk()->assertJsonPath('revision', 2);
        $key = $updated->json('logo_key');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $key);
        $this->getJson($public)->assertExactJson(['name' => 'Faisalabad Grocers', 'logo_key' => $key]);
        $this->get($public.'/logo/'.$key)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($originalReceiptName, DB::table('pos_store_settings')->where('id', 1)->value('name'));

        $this->putJson($api, ['name' => 'Stale name', 'revision' => 1])->assertConflict();
        $this->putJson($api, ['name' => 'Renamed Grocers', 'revision' => 2])->assertOk()->assertJsonPath('logo_key', $key);
        $this->withHeader('Accept', 'application/json')->post($api, [
            '_method' => 'PUT', 'name' => 'Renamed Grocers', 'revision' => '3',
            'logo' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'),
        ])->assertUnprocessable();
        $this->putJson($api, ['name' => 'Renamed Grocers', 'revision' => 3, 'remove_logo' => true])
            ->assertOk()->assertJsonPath('logo_key', null);
        $this->get($public.'/logo/'.$key)->assertNotFound();
    }
}
