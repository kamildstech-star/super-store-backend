<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class StoreCustomerSession
{
    public static function issue(int $customer): string
    {
        $token = bin2hex(random_bytes(32));
        DB::table('store_customer_sessions')->insert([
            'token_hash' => hash('sha256', $token), 'customer_id' => $customer,
            'expires_at' => now()->addDays(7),
        ]);

        return $token;
    }

    public static function customer(Request $request): ?object
    {
        $token = $request->bearerToken();
        if (! is_string($token) || ! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }

        return DB::table('store_customer_sessions AS sessions')->join('store_customers AS customers', 'customers.id', '=', 'sessions.customer_id')
            ->where('sessions.token_hash', hash('sha256', $token))->where('sessions.expires_at', '>', now())
            ->first(['customers.id', 'customers.name', 'customers.email', 'customers.address']);
    }

    public static function revoke(Request $request): void
    {
        if ($token = $request->bearerToken()) {
            DB::table('store_customer_sessions')->where('token_hash', hash('sha256', $token))->delete();
        }
    }

    public static function addressRevision(?array $address): ?string
    {
        if ($address === null) {
            return null;
        }
        ksort($address);
        return hash_hmac('sha256', json_encode($address, JSON_THROW_ON_ERROR), config('app.key'));
    }

    public static function profile(object $customer): array
    {
        return ['id' => (int) $customer->id, 'name' => $customer->name, 'email' => $customer->email,
            'address' => $customer->address === null ? null : json_decode($customer->address, true, flags: JSON_THROW_ON_ERROR)];
    }
}
