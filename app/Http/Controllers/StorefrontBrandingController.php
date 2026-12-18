<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StorefrontBrandingController extends Controller
{
    private const MIME_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    private function view(object $row): array
    {
        return ['name' => $row->name, 'logo_key' => $row->logo_digest];
    }

    private function settings(object $row): JsonResponse
    {
        return response()->json($this->view($row) + ['revision' => (int) $row->revision])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(): JsonResponse
    {
        return $this->settings(DB::table('storefront_branding')->find(1));
    }

    public function display(): JsonResponse
    {
        return response()->json($this->view(DB::table('storefront_branding')->find(1)))
            ->header('Cache-Control', 'no-store');
    }

    public function logo(string $digest): Response
    {
        $row = DB::table('storefront_branding')->where('id', 1)->where('logo_digest', $digest)
            ->first(['logo_mime', 'logo_base64']);
        abort_unless($row && in_array($row->logo_mime, self::MIME_TYPES, true), 404);
        $bytes = base64_decode($row->logo_base64, true);
        abort_unless($bytes !== false && hash_equals($digest, hash('sha256', $bytes)), 404);

        return response($bytes, 200, [
            'Content-Type' => $row->logo_mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'no-store',
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', 'not_regex:/[\x00-\x1F\x7F]/'],
            'revision' => ['required', 'integer', 'min:1'],
            'logo' => ['nullable', 'file', 'image', 'mimetypes:'.implode(',', self::MIME_TYPES), 'max:1024',
                Rule::dimensions()->minWidth(1)->minHeight(1)->maxWidth(1600)->maxHeight(1600)],
            'remove_logo' => ['sometimes', 'boolean'],
        ]);
        $file = $request->file('logo');
        $removeLogo = $request->boolean('remove_logo');
        if ($file && $removeLogo) {
            throw ValidationException::withMessages(['logo' => 'Choose either a new logo or removal, not both.']);
        }
        $bytes = $file?->get();
        $mime = $file?->getMimeType();
        $digest = $bytes === null ? null : hash('sha256', $bytes);

        return DB::transaction(function () use ($data, $removeLogo, $bytes, $mime, $digest): JsonResponse {
            $table = DB::table('storefront_branding')->where('id', 1);
            $row = (clone $table)->lockForUpdate()->first();
            $nextLogo = $removeLogo ? null : ($digest ?? $row->logo_digest);
            if ($nextLogo === $row->logo_digest && $data['name'] === $row->name) {
                return $this->settings($row);
            }
            if ((int) $row->revision !== (int) $data['revision']) {
                return response()->json(['message' => 'Storefront branding changed in another session. Reload before saving.'], 409)
                    ->header('Cache-Control', 'private, no-store');
            }
            $changes = ['name' => $data['name'], 'revision' => (int) $row->revision + 1];
            if ($nextLogo !== $row->logo_digest) {
                $changes += [
                    'logo_digest' => $nextLogo,
                    'logo_mime' => $mime,
                    'logo_base64' => $bytes === null ? null : base64_encode($bytes),
                ];
            }
            $table->update($changes);

            return $this->settings((object) array_replace((array) $row, $changes));
        }, 3);
    }
}
