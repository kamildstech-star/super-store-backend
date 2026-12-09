<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PosCheckoutRecovery
{
    public static function active(int $actor): Builder
    {
        return DB::table('pos_checkout_attempts')->where('user_id', $actor)->whereIn('state', ['pending', 'committed']);
    }

    public static function find(string $id): ?object
    {
        return DB::table('pos_checkout_attempts')->where('id', $id)->lockForUpdate()->first();
    }

    // Writers call these methods under the same drawer lock as checkout. Closing an
    // uncommitted attempt fences even a checkout request that arrives later.
    public static function validateTarget(object $attempt, int $actor, ?int $draft): void
    {
        if ((int) $attempt->user_id !== $actor || self::target($attempt) !== $draft || $attempt->state === 'closed') {
            throw new ConflictHttpException('This checkout attempt is not available. Check checkout status before starting another sale.');
        }
    }

    public static function target(object $attempt): ?int
    {
        return $attempt->draft_id === null ? null : (int) $attempt->draft_id;
    }

    public static function transition(string $id, string $state, array $extra = []): void
    {
        DB::table('pos_checkout_attempts')->where('id', $id)->update(['state' => $state] + $extra);
    }

    public static function data(?object $attempt): ?array
    {
        return $attempt ? [
            'id' => $attempt->id, 'state' => $attempt->state, 'draft_id' => self::target($attempt),
            'sale_id' => $attempt->sale_id === null ? null : (int) $attempt->sale_id,
        ] : null;
    }
}
