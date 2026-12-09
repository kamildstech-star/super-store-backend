<?php

namespace App\Services;

use App\Models\PosRefund;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class PosCashAttempt
{
    public static function active(int $user): ?object
    {
        return DB::table('pos_cash_attempts')->where('user_id', $user)
            ->whereIn('state', ['pending', 'committed'])->whereNull('acknowledged_at')->first();
    }

    public static function find(string $id): ?object
    {
        return DB::table('pos_cash_attempts')->find($id);
    }

    public static function run(int $user, string $id, string $kind, ?int $target, Closure $post): JsonResponse
    {
        return DB::transaction(function () use ($user, $id, $kind, $target, $post): JsonResponse {
            $drawer = PosCashDrawer::lock();
            $attempt = self::find(strtolower($id));

            // Keep the existing API's idempotent replay semantics for older terminals.
            if (! $attempt) {
                return $post($drawer);
            }
            abort_unless($attempt->id === $id && (int) $attempt->user_id === $user && $attempt->kind === $kind
                && ($attempt->target_id === null ? null : (int) $attempt->target_id) === $target, 409, 'Cash action reference does not match this submission.');
            if ($attempt->state === 'closed') {
                return response()->json(['message' => $attempt->rejection ?? 'This cash action was closed without posting.'], 409);
            }
            if ($attempt->state === 'committed') {
                return $post($drawer);
            }

            try {
                // Roll back any partial writes before recording a definitive business rejection.
                $response = DB::transaction(fn () => $post($drawer));
            } catch (Throwable $error) {
                $status = $error instanceof ValidationException ? 422 :
                    ($error instanceof HttpExceptionInterface ? $error->getStatusCode() : 0);
                if (! in_array($status, [404, 409, 422], true)) {
                    throw $error;
                }
                $message = $error instanceof ValidationException ? implode(' ', array_merge(...array_values($error->errors()))) : $error->getMessage();
                $message = $message ?: 'The original cash action could not be posted.';
                DB::table('pos_cash_attempts')->where('id', $id)->update([
                    'state' => 'closed', 'rejection' => mb_substr($message, 0, 500),
                ]);

                return response()->json(['message' => $message], $status);
            }

            DB::table('pos_cash_attempts')->where('id', $id)->update([
                'state' => 'committed', 'result_id' => $response->getData()->id,
            ]);

            return $response;
        }, 3);
    }

    public static function summary(object $attempt): array
    {
        $result = null;
        if ($attempt->state === 'committed') {
            $result = match ($attempt->kind) {
                'refund' => PosRefund::query()->findOrFail($attempt->result_id)->receipt(),
                'move' => ['id' => (int) $attempt->result_id],
                'open', 'close' => PosCashDrawer::summary(DB::table('pos_cash_sessions')->find($attempt->result_id)),
            };
        }

        return [
            'id' => $attempt->id, 'kind' => $attempt->kind,
            'target_id' => $attempt->target_id === null ? null : (int) $attempt->target_id,
            'state' => $attempt->state, 'message' => $attempt->rejection, 'result' => $result,
        ];
    }
}
