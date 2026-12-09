<?php

namespace App\Http\Middleware;

use App\Services\PosBackupGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class GuardPosBackupWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        if ((! PosBackupGate::enabled() && ! PosBackupGate::sqlDownloadEnabled()) || $request->isMethodSafe()) {
            return $next($request);
        }

        return PosBackupGate::run(false, fn () => $next($request));
    }
}
