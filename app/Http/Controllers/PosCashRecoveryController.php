<?php

namespace App\Http\Controllers;

use App\Services\PosCashAttempt;
use App\Services\PosCashDrawer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PosCashRecoveryController extends Controller
{
    public function active(Request $request): JsonResponse
    {
        return $this->response(PosCashAttempt::active($request->user()->id));
    }

    public function prepare(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'uuid'], 'kind' => ['required', 'in:refund,open,move,close'],
            'target_id' => ['nullable', 'required_unless:kind,open', 'prohibited_if:kind,open', 'integer', 'min:1'],
        ]);
        $id = strtolower($data['id']);
        $target = isset($data['target_id']) ? (int) $data['target_id'] : null;

        return DB::transaction(function () use ($request, $data, $id, $target): JsonResponse {
            PosCashDrawer::lock();
            $user = $request->user()->id;
            if ($existing = PosCashAttempt::find($id)) {
                abort_unless((int) $existing->user_id === $user && $existing->kind === $data['kind']
                    && ($existing->target_id === null ? null : (int) $existing->target_id) === $target, 409);
                return $this->response($existing);
            }
            if ($active = PosCashAttempt::active($user)) {
                return $this->response($active);
            }
            DB::table('pos_cash_attempts')->insert([
                'id' => $id, 'user_id' => $user, 'kind' => $data['kind'], 'target_id' => $target,
            ]);

            return $this->response(PosCashAttempt::find($id));
        }, 3);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $attempt = PosCashAttempt::find(strtolower($id));
        abort_unless($attempt && (int) $attempt->user_id === $request->user()->id, 404);

        return $this->response($attempt);
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:close,acknowledge']]);

        return DB::transaction(function () use ($request, $id, $data): JsonResponse {
            PosCashDrawer::lock();
            $attempt = PosCashAttempt::find(strtolower($id));
            abort_unless($attempt && (int) $attempt->user_id === $request->user()->id, 404);
            if ($data['action'] === 'close' && $attempt->state === 'pending') {
                DB::table('pos_cash_attempts')->where('id', $attempt->id)->update(['state' => 'closed']);
            } elseif ($data['action'] === 'acknowledge' && $attempt->state === 'committed') {
                DB::table('pos_cash_attempts')->where('id', $attempt->id)->update(['acknowledged_at' => now()]);
            }

            return $this->response(PosCashAttempt::find($attempt->id));
        }, 3);
    }

    private function response(?object $attempt): JsonResponse
    {
        return response()->json(['attempt' => $attempt ? PosCashAttempt::summary($attempt) : null])
            ->header('Cache-Control', 'no-store');
    }
}
