<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->is_active && ! $request->is('api/auth/logout', 'api/admin/logout', 'api/mobile/logout')) {
            return response()->json(['status' => 'INACTIVE', 'message' => 'This account is inactive.'], 403);
        }

        return $next($request);
    }
}
