<?php

namespace App\Http\Controllers;

use App\Models\PosOrder;
use App\Services\PosCashDrawer;
use App\Services\PosCheckoutRecovery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PosCheckoutRecoveryController extends Controller
{
    public function active(Request $request): JsonResponse
    {
        return $this->response(PosCheckoutRecovery::active($request->user()->id)->first());
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $attempt = DB::table('pos_checkout_attempts')->where('id', strtolower($id))
            ->where('user_id', $request->user()->id)->first();
        abort_unless($attempt, 404);

        return $this->response($attempt);
    }

    public function prepare(Request $request): JsonResponse
    {
        $body = $request->validate(['id' => ['required', 'uuid'], 'draft_id' => ['nullable', 'integer', 'min:1']]);
        $id = strtolower($body['id']);
        $draft = isset($body['draft_id']) ? (int) $body['draft_id'] : null;
        $actor = $request->user()->id;

        return DB::transaction(function () use ($id, $draft, $actor): JsonResponse {
            PosCashDrawer::lock();
            if ($existing = PosCheckoutRecovery::find($id)) {
                PosCheckoutRecovery::validateTarget($existing, $actor, $draft);
                return $this->response($existing);
            }
            if (PosCheckoutRecovery::active($actor)->lockForUpdate()->first()) {
                throw new ConflictHttpException('Resolve the previous checkout before starting another sale.');
            }
            if ($draft !== null) {
                $order = PosOrder::query()->lockForUpdate()->findOrFail($draft);
                abort_if($order->finalized_at !== null, 409, 'This order is already finalized. Check Orders before making another sale.');
            } else {
                abort_if(PosOrder::where('user_id', $actor)->where('request_id', $id)->lockForUpdate()->first(),
                    409, 'This order reference is already in use. Check Orders before making another sale.');
            }
            DB::table('pos_checkout_attempts')->insert([
                'id' => $id, 'user_id' => $actor, 'draft_id' => $draft, 'state' => 'pending', 'created_at' => now(),
            ]);

            return $this->response(PosCheckoutRecovery::find($id), 201);
        }, 3);
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        $action = $request->validate(['action' => ['required', 'in:close,acknowledge']])['action'];

        return DB::transaction(function () use ($request, $id, $action): JsonResponse {
            PosCashDrawer::lock();
            $attempt = PosCheckoutRecovery::find(strtolower($id));
            abort_unless($attempt && (int) $attempt->user_id === $request->user()->id, 404);
            $next = match ([$attempt->state, $action]) {
                ['pending', 'close'] => 'closed',
                ['committed', 'acknowledge'] => 'acknowledged',
                default => $attempt->state,
            };
            if ($next !== $attempt->state) {
                PosCheckoutRecovery::transition($attempt->id, $next);
                $attempt->state = $next;
            }

            return $this->response($attempt);
        }, 3);
    }

    private function response(?object $attempt, int $status = 200): JsonResponse
    {
        return response()->json(['attempt' => PosCheckoutRecovery::data($attempt)], $status)->header('Cache-Control', 'no-store');
    }
}
