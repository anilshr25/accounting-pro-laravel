<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CheckBrowserOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('production') && $request->is('api/*') && ! $request->isMethodSafe()) {
            $origin = $request->headers->get('Origin');
            // Native clients can omit Origin. Browsers sending cookies must identify their origin.
            if ($origin !== null || $request->cookies->count() > 0) {
                $allowed = [...config('cors.allowed_origins'), rtrim(config('app.url'), '/')];
                abort_unless($origin && str_starts_with($origin, 'https://') && in_array($origin, $allowed, true), 403);
            }
        }

        return $next($request);
    }
}
