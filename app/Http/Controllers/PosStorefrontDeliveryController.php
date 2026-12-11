<?php

namespace App\Http\Controllers;

use App\Http\Middleware\StorefrontPreviewOnly;
use App\Services\StorefrontDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PosStorefrontDeliveryController extends Controller
{
    public function show(): JsonResponse
    {
        return DB::transaction(fn () => $this->response(
            DB::table('store_checkout_settings')->where('id', 1)->sharedLock()->first(),
        ));
    }

    public function settings(Request $request): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'accepting_orders' => ['required', 'boolean']]);
        return DB::transaction(function () use ($data): JsonResponse {
            $settings = $this->lock((int) $data['revision']);
            $accepting = (bool) $data['accepting_orders'];
            if ($accepting && (! StorefrontPreviewOnly::enabled() || ! DB::table('store_delivery_zones')->where('active', true)->exists())) {
                throw ValidationException::withMessages(['accepting_orders' => 'Enable the local storefront and add at least one active delivery area before opening checkout.']);
            }
            return $this->saveSettings($settings, $accepting);
        }, 3);
    }

    public function zone(Request $request, ?string $zone = null): JsonResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'city' => ['required', 'string', 'max:80'], 'area' => ['required', 'string', 'max:100'],
            'fee_minor' => ['required', 'integer', 'between:0,9999999'],
            'estimate' => ['nullable', 'string', 'max:80'], 'active' => ['required', 'boolean'],
        ]);
        return DB::transaction(function () use ($data, $zone): JsonResponse {
            $settings = $this->lock((int) $data['revision']);
            $table = DB::table('store_delivery_zones');
            if ($zone !== null) {
                abort_unless((clone $table)->where('id', $zone)->exists(), 404);
            } elseif ((clone $table)->count() >= 100) {
                throw ValidationException::withMessages(['area' => 'This store can have up to 100 delivery zones. Edit an existing area.']);
            }
            unset($data['revision']);
            $data['name_key'] = hash('sha256', json_encode([mb_strtolower($data['city']), mb_strtolower($data['area'])], JSON_THROW_ON_ERROR));
            if ((clone $table)->where('name_key', $data['name_key'])->when($zone !== null, fn ($q) => $q->where('id', '!=', $zone))->exists()) {
                throw ValidationException::withMessages(['area' => 'This delivery area already exists for that city.']);
            }
            $data['estimate'] ??= null;
            $data['updated_at'] = now();
            if ($zone !== null) {
                (clone $table)->where('id', $zone)->update($data);
            } else {
                $table->insert($data + ['created_at' => now()]);
            }
            // Disabling the last zone pauses checkout until the manager explicitly resumes.
            return $this->saveSettings($settings, (bool) $settings->accepting_orders &&
                DB::table('store_delivery_zones')->where('active', true)->exists());
        }, 3);
    }

    private function lock(int $expected): object
    {
        $settings = DB::table('store_checkout_settings')->where('id', 1)->lockForUpdate()->first();
        abort_unless((int) $settings->revision === $expected, 409, 'Delivery settings changed. Reload before saving.');
        return $settings;
    }

    private function saveSettings(object $settings, bool $accepting): JsonResponse
    {
        $settings->accepting_orders = $accepting;
        $settings->revision = (int) $settings->revision + 1;
        DB::table('store_checkout_settings')->where('id', 1)->update([
            'accepting_orders' => $accepting, 'revision' => $settings->revision,
        ]);
        return $this->response($settings);
    }

    private function response(object $settings): JsonResponse
    {
        return response()->json([
            'preview_enabled' => StorefrontPreviewOnly::enabled(),
            'accepting_orders' => (bool) $settings->accepting_orders, 'revision' => (int) $settings->revision,
            'zones' => StorefrontDelivery::zones(false),
        ])->header('Cache-Control', 'private, no-store');
    }
}
