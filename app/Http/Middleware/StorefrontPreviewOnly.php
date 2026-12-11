<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class StorefrontPreviewOnly
{
    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing'])
            && config('storefront.checkout_enabled') === true
            && is_string(config('storefront.delivery_city'))
            && trim(config('storefront.delivery_city')) !== ''
            && filter_var(config('storefront.delivery_fee_minor'), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0, 'max_range' => 9999999],
            ]) !== false;
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::enabled(), 404);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
