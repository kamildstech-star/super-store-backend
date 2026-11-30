<?php

namespace App\Services;

use Closure;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PosBackupGate
{
    public static function enabled(): bool
    {
        return app()->environment('local') && config('pos.backup.enabled') === true;
    }

    public static function sqlDownloadEnabled(): bool
    {
        return app()->environment('local') && config('pos.backup.sql_download_enabled') === true;
    }

    public static function run(bool $exclusive, Closure $work): mixed
    {
        // Keep the file in place: replacing it could let two processes lock different files.
        $file = @fopen(storage_path('framework/pos-backup.lock'), 'c+b');
        if ($file === false) {
            throw new HttpException(503, 'The local backup lock is unavailable. Check the POS storage permissions.');
        }
        try {
            if (! flock($file, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
                throw new HttpException(423, $exclusive
                    ? 'A POS update or another backup is in progress. Wait a moment and retry.'
                    : 'A local backup is in progress. Retry after it finishes.');
            }

            return $work();
        } finally {
            fclose($file);
        }
    }
}
