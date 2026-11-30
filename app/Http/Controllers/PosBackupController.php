<?php

namespace App\Http\Controllers;

use App\Services\PosBackupGate;
use App\Services\PosBackupFailure;
use App\Services\PosLocalBackup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PosBackupController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        return response()->json(['enabled' => $this->allowed($request)])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, PosLocalBackup $backup): JsonResponse
    {
        abort_unless($this->allowed($request), 403, 'The Backup button is only enabled on an opted-in local POS.');
        $data = $request->validate([
            'password' => ['required', 'string', 'max:72'],
            'request_id' => ['required', 'uuid'],
            'writers_paused' => ['accepted'],
        ]);
        abort_unless(Hash::check($data['password'], $request->user()->getAuthPassword()), 422, 'The current POS password did not match.');
        if (function_exists('set_time_limit')) {
            @set_time_limit(150);
        }
        try {
            $result = $backup->create($data['request_id']);
        } catch (HttpException $error) {
            throw $error;
        } catch (PosBackupFailure $error) {
            abort(422, $error->getMessage());
        } catch (\Throwable) {
            abort(500, 'The backup could not be completed. Check the local backup setup.');
        }

        return response()->json($result, $result['reused'] ? 200 : 201)->header('Cache-Control', 'no-store');
    }

    private function allowed(Request $request): bool
    {
        return PosBackupGate::enabled()
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)
            && in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]', '::1'], true)
            && ! $request->headers->has('Forwarded')
            && ! $request->headers->has('X-Forwarded-For');
    }
}
