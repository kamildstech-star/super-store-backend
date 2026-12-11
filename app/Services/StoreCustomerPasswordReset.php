<?php

namespace App\Services;

use App\Http\Middleware\StorefrontPreviewOnly;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class StoreCustomerPasswordReset
{
    public const EXPIRES_MINUTES = 30;

    public static function origin(): ?string
    {
        $configured = config('storefront.password_reset_origin');
        if (! is_string($configured)) {
            return null;
        }
        $origin = rtrim(trim($configured), '/');
        $parts = parse_url($origin);
        if (! $parts || ! filter_var($origin, FILTER_VALIDATE_URL) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || isset($parts['path'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $loopback = in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true);

        return $scheme === 'https' || ($scheme === 'http' && $loopback && app()->environment(['local', 'testing']))
            ? $origin : null;
    }

    public static function enabled(): bool
    {
        return StorefrontPreviewOnly::enabled() && config('storefront.password_reset_enabled') === true
            && self::origin() !== null
            && config('queue.connections.database.driver') === 'database'
            && config('mail.mailers.smtp.transport') === 'smtp'
            && filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL) !== false;
    }

    // Called only by the recovery worker, never in the public request/response cycle.
    public static function issue(string $email): ?array
    {
        return DB::transaction(function () use ($email): ?array {
            $customer = DB::table('store_customers')->where('email', $email)->lockForUpdate()->first(['id', 'email']);
            if (! $customer) {
                return null;
            }
            $existing = DB::table('store_customer_password_resets')->where('customer_id', $customer->id)->first();
            $now = now();
            if ($existing && $existing->issued_at > $now->copy()->subMinutes(2)->toDateTimeString()) {
                return null;
            }
            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256', $token);
            DB::table('store_customer_password_resets')->updateOrInsert(['customer_id' => $customer->id], [
                'token_hash' => $hash, 'issued_at' => $now,
                'expires_at' => $now->copy()->addMinutes(self::EXPIRES_MINUTES),
            ]);

            return ['email' => $customer->email, 'hash' => $hash, 'token' => $token];
        }, 3);
    }

    public static function apply(string $token, string $password): void
    {
        $hash = hash('sha256', $token);
        $customerId = DB::table('store_customer_password_resets')->where('token_hash', $hash)->value('customer_id');
        if (! $customerId) {
            self::invalid();
        }
        // Hash outside the lock, then check token and deadline again under the same
        // customer-row lock used by login and issuance. The first use wins.
        $passwordHash = Hash::make($password);
        DB::transaction(function () use ($customerId, $hash, $passwordHash): void {
            $customer = DB::table('store_customers')->where('id', $customerId)->lockForUpdate()->first(['id']);
            $reset = DB::table('store_customer_password_resets')->where('customer_id', $customerId)->lockForUpdate()->first();
            if (! $customer || ! $reset || $reset->expires_at <= now()->toDateTimeString() || ! hash_equals($reset->token_hash, $hash)) {
                self::invalid();
            }
            DB::table('store_customers')->where('id', $customerId)->update(['password' => $passwordHash, 'updated_at' => now()]);
            DB::table('store_customer_sessions')->where('customer_id', $customerId)->delete();
            DB::table('store_customer_password_resets')->where('customer_id', $customerId)->delete();
        }, 3);
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['token' => 'This password reset link is invalid or expired. Request a new link.']);
    }
}
