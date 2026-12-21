<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StorefrontFeaturedSlideController extends Controller
{
    private const TABLE = 'store_featured_slides';

    private const LIMIT = 12;

    private const MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function index(): JsonResponse
    {
        return $this->listing(false);
    }

    public function publicIndex(): JsonResponse
    {
        return $this->listing(true);
    }

    public function save(Request $request, ?string $slide = null): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', 'not_regex:/[\x00-\x1F\x7F]/'],
            'position' => ['required', 'integer', 'between:1,1000'],
            'active' => ['required', 'boolean'],
            'image' => [$slide === null ? 'required' : 'nullable', 'file', 'image',
                'mimetypes:'.implode(',', self::MIME_TYPES), 'max:2048',
                Rule::dimensions()->minWidth(1)->minHeight(1)->maxWidth(2400)->maxHeight(2400)],
        ]);
        $file = $request->file('image');
        $changes = [
            'name' => $data['name'],
            'position' => (int) $data['position'],
            'active' => $request->boolean('active'),
            'updated_at' => now(),
        ];

        if ($file !== null) {
            $bytes = $file->get();
            $mime = $file->getMimeType();
            if (! is_string($bytes) || ! in_array($mime, self::MIME_TYPES, true)) {
                throw ValidationException::withMessages(['image' => 'Choose a valid JPEG, PNG or WebP image.']);
            }
            $changes += [
                'image_key' => hash('sha256', $bytes),
                'image_mime' => $mime,
                'image_base64' => base64_encode($bytes),
            ];
        }

        DB::transaction(function () use ($slide, $changes): void {
            $table = DB::table(self::TABLE);
            if ($slide !== null) {
                abort_unless((clone $table)->where('id', $slide)->lockForUpdate()->first(['id']), 404);
                $table->where('id', $slide)->update($changes);

                return;
            }

            // The seeded store row serializes concurrent creates so they cannot exceed the cap.
            DB::table('pos_store_settings')->where('id', 1)->lockForUpdate()->first(['id']);
            if ($table->count() >= self::LIMIT) {
                throw ValidationException::withMessages(['image' => 'The slider can hold up to 12 slides. Remove one before adding another.']);
            }
            $table->insert($changes + ['created_at' => now()]);
        }, 3);

        return $this->listing(false, $slide === null ? 201 : 200);
    }

    public function destroy(string $slide): JsonResponse
    {
        abort_unless(DB::table(self::TABLE)->where('id', $slide)->delete(), 404);

        return $this->listing(false);
    }

    public function image(string $slide, string $key): Response
    {
        return $this->imageResponse($slide, $key, false);
    }

    public function publicImage(string $slide, string $key): Response
    {
        return $this->imageResponse($slide, $key, true);
    }

    private function listing(bool $public, int $status = 200): JsonResponse
    {
        $slides = DB::table(self::TABLE)->when($public, fn ($query) => $query->where('active', true))
            ->orderBy('position')->orderBy('id')->limit(self::LIMIT)
            ->get(['id', 'name', 'image_key', 'position', 'active'])
            ->map(fn (object $slide): array => [
                'id' => (int) $slide->id, 'name' => $slide->name, 'image_key' => $slide->image_key,
            ] + ($public ? [] : ['position' => (int) $slide->position, 'active' => (bool) $slide->active]));

        return response()->json(['slides' => $slides], $status)
            ->header('Cache-Control', $public ? 'no-store' : 'private, no-store');
    }

    private function imageResponse(string $slide, string $key, bool $public): Response
    {
        $row = DB::table(self::TABLE)->where('id', $slide)->where('image_key', $key)
            ->when($public, fn ($query) => $query->where('active', true))
            ->first(['image_mime', 'image_base64']);
        abort_unless($row && in_array($row->image_mime, self::MIME_TYPES, true), 404);
        $bytes = base64_decode($row->image_base64, true);
        abort_unless($bytes !== false && hash_equals($key, hash('sha256', $bytes)), 404);

        return response($bytes, 200, [
            'Content-Type' => $row->image_mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => $public ? 'no-store' : 'private, no-store',
        ]);
    }
}
