<?php

namespace App\Http\Controllers;

use App\Services\StoreCustomerSession;
use App\Services\StorefrontDelivery;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class StorefrontAccountController extends Controller
{
    public function session(Request $request): JsonResponse
    {
        $customer = StoreCustomerSession::customer($request);

        return response()->json(['customer' => $customer ? StoreCustomerSession::profile($customer) : null]);
    }

    public function register(Request $request): JsonResponse
    {
        $data = $this->credentials($request, true);
        try {
            return DB::transaction(function () use ($data) {
                $id = DB::table('store_customers')->insertGetId([
                    'name' => $data['name'], 'email' => $data['email'], 'password' => Hash::make($data['password']),
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                return $this->signedIn(DB::table('store_customers')->find($id), 201);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'Could not create this account. If you already signed up, sign in.']);
        }
    }

    public function login(Request $request): JsonResponse
    {
        $data = $this->credentials($request, false);
        // Serialize issuing a new session with any concurrent password reset.
        return DB::transaction(function () use ($request, $data): JsonResponse {
            $customer = DB::table('store_customers')->where('email', $data['email'])->lockForUpdate()->first();
            $valid = Hash::check($data['password'], $customer?->password ?? '$2y$12$0MN8UtbBRcYeG97hDs2mZeobxPmynCoWXVX5.UE6BT78D.kJ6bcJq');
            if (! $customer || ! $valid) {
                throw ValidationException::withMessages(['email' => 'Email or password is incorrect.']);
            }
            StoreCustomerSession::revoke($request);

            return $this->signedIn($customer);
        }, 3);
    }

    public function logout(Request $request): JsonResponse
    {
        StoreCustomerSession::revoke($request);

        return response()->json(['customer' => null]);
    }

    public function address(Request $request): JsonResponse
    {
        $customer = StoreCustomerSession::customer($request);
        abort_unless($customer, 401);
        $data = $request->validate([
            'recipient' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'regex:/^[0-9+ ()-]{7,24}$/', function ($attribute, $value, $fail): void {
                $digits = preg_replace('/\D/', '', $value);
                if (strlen($digits) < 7 || strlen($digits) > 15) {
                    $fail('Enter a valid delivery phone number.');
                }
            }],
            'address_line' => ['required', 'string', 'max:250'],
            'zone_id' => ['required', 'integer', 'min:1'],
        ]);
        $zone = StorefrontDelivery::activeZone((int) $data['zone_id']);
        if (! $zone) {
            throw ValidationException::withMessages(['zone_id' => 'That delivery area is not available. Choose an active area.']);
        }
        $data = array_replace($data, StorefrontDelivery::addressTerms($zone));
        DB::table('store_customers')->where('id', $customer->id)->update([
            'address' => json_encode($data, JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ]);
        $customer->address = json_encode($data, JSON_THROW_ON_ERROR);

        return response()->json(['customer' => StoreCustomerSession::profile($customer),
            'address_revision' => StoreCustomerSession::addressRevision($data)]);
    }

    private function credentials(Request $request, bool $register): array
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', $register ? 'min:12' : 'min:1', 'max:72'],
        ] + ($register ? ['name' => ['required', 'string', 'max:120']] : []));
        if (strlen($data['password']) > 72 || str_contains($data['password'], "\0")) {
            throw ValidationException::withMessages(['password' => 'Use a password of at most 72 bytes with no null characters.']);
        }

        return $data;
    }

    private function signedIn(object $customer, int $status = 200): JsonResponse
    {
        return response()->json(['customer' => StoreCustomerSession::profile($customer),
            'token' => StoreCustomerSession::issue((int) $customer->id)], $status);
    }
}
