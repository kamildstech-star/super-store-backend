<?php

namespace App\Http\Controllers;

use App\Services\PosStoreProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PosSettingsController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(PosStoreProfile::settings())->header('Cache-Control', 'no-store');
    }

    public function logo(string $digest): Response
    {
        $logo = DB::table('pos_store_logos')->where('digest', $digest)->first();
        abort_if($logo === null, 404);
        $bytes = base64_decode($logo->contents_base64, true);
        abort_if($bytes === false, 404);

        return response($bytes, 200, [
            'Content-Type' => $logo->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', 'not_regex:/[\r\n]/'],
            'address' => ['nullable', 'present', 'string', 'max:240'],
            'phone' => ['nullable', 'present', 'string', 'max:40', 'not_regex:/[\r\n]/'],
            'receipt_footer' => ['nullable', 'present', 'string', 'max:180'],
            'receipt_width_mm' => ['sometimes', 'required', 'integer', 'in:58,80'],
            'receipt_language' => ['sometimes', 'required', 'string', 'in:en,ur'],
            'khata_enabled' => ['sometimes', 'required', 'boolean'],
            'revision' => ['required', 'integer', 'min:1'],
            'logo' => ['nullable', 'file', 'image', 'mimetypes:image/png,image/jpeg,image/webp', 'max:1024',
                Rule::dimensions()->maxWidth(1600)->maxHeight(1600)],
            'remove_logo' => ['sometimes', 'required', 'boolean'],
            'logo_url' => ['prohibited'],
            'currency' => ['prohibited'],
            'timezone' => ['prohibited'],
        ]);
        $revision = (int) $data['revision'];
        $width = isset($data['receipt_width_mm']) ? (int) $data['receipt_width_mm'] : null;
        $language = $data['receipt_language'] ?? null;
        $khata = array_key_exists('khata_enabled', $data) ? (bool) $data['khata_enabled'] : null;
        $removeLogo = $request->boolean('remove_logo');
        $file = $request->file('logo');
        if ($file && $removeLogo) {
            return response()->json(['message' => 'Choose either a new logo or remove the current logo, not both.'], 422);
        }
        $bytes = $file?->get();
        $mime = $file?->getMimeType();
        $digest = $bytes === null ? null : hash('sha256', $bytes);
        $data = Arr::only($data, ['name', 'address', 'phone', 'receipt_footer']);

        return DB::transaction(function () use ($data, $revision, $width, $language, $khata, $removeLogo, $bytes, $mime, $digest): JsonResponse {
            $row = PosStoreProfile::record(true);
            // An identical retry after a lost response must not increment the revision.
            $savedWidth = (int) $row->receipt_width_mm;
            $savedLanguage = $row->receipt_language;
            $savedKhata = (bool) ($row->khata_enabled ?? true);
            $savedLogo = $row->logo_digest ?? null;
            $nextLogo = $removeLogo ? null : ($digest ?? $savedLogo);
            if (Arr::only(PosStoreProfile::branding($row), array_keys($data)) === $data
                && ($width === null || $width === $savedWidth) && ($language === null || $language === $savedLanguage)
                && ($khata === null || $khata === $savedKhata) && $savedLogo === $nextLogo) {
                return response()->json(PosStoreProfile::settings($row))->header('Cache-Control', 'no-store');
            }
            if ((int) $row->revision !== $revision) {
                return response()->json(['message' => 'Settings were changed in another session. Load the latest settings before saving again.'], 409)
                    ->header('Cache-Control', 'no-store');
            }

            // Keep immutable logos so old sales and refunds reprint with their original branding.
            // The content lives in the database and is captured by SQL backups.
            if ($digest !== null && $bytes !== null && ! DB::table('pos_store_logos')->where('digest', $digest)->exists()) {
                DB::table('pos_store_logos')->insert([
                    'digest' => $digest, 'mime' => $mime, 'contents_base64' => base64_encode($bytes),
                ]);
            }
            $changes = $data + ['revision' => $revision + 1, 'receipt_width_mm' => $width ?? $savedWidth];
            if ($language !== null) {
                $changes['receipt_language'] = $language;
            }
            if ($khata !== null) {
                $changes['khata_enabled'] = $khata;
            }
            if ($nextLogo !== $savedLogo) {
                $changes['logo_digest'] = $nextLogo;
            }
            DB::table('pos_store_settings')->where('id', 1)->update($changes);

            return response()->json(PosStoreProfile::settings())->header('Cache-Control', 'no-store');
        }, 3);
    }
}
