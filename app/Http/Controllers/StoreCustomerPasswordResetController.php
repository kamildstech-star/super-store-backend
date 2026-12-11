<?php

namespace App\Http\Controllers;

use App\Jobs\SendStoreCustomerPasswordReset;
use App\Services\StoreCustomerPasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class StoreCustomerPasswordResetController extends Controller
{
    public function requestLink(Request $request): JsonResponse
    {
        abort_unless(StoreCustomerPasswordReset::enabled(), 404);
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:254']]);
        SendStoreCustomerPasswordReset::dispatch(mb_strtolower(trim($data['email'])), now()->timestamp)
            ->onConnection('database')->onQueue(SendStoreCustomerPasswordReset::QUEUE);

        return response()->json(['message' => 'If an account exists for that email, a password reset link will be sent.'], 202);
    }

    public function reset(Request $request): JsonResponse
    {
        abort_unless(StoreCustomerPasswordReset::enabled(), 404);
        $data = $request->validate([
            'token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'password' => ['required', 'string', 'min:12', 'max:72', 'confirmed'],
        ]);
        if (strlen($data['password']) > 72 || str_contains($data['password'], "\0")) {
            throw ValidationException::withMessages(['password' => 'Use a password of at most 72 bytes with no null characters.']);
        }
        StoreCustomerPasswordReset::apply($data['token'], $data['password']);

        return response()->json(['message' => 'Your password was updated. Sign in with your new password.']);
    }
}
