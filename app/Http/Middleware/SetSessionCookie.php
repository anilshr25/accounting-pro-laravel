<?php

namespace App\Http\Middleware;

use App\Http\SessionCookieNames;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetSessionCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->path();

        $context = match (true) {
            $request->is('ledger/pdf/*') => $request->query('context') === 'owner' ? 'owner' : 'user',
            $request->header('X-Session-Context') === 'admin',
            str_starts_with($path, 'api/admin/') => 'admin',

            $request->header('X-Session-Context') === 'owner',
            str_starts_with($path, 'api/owner/') => 'owner',

            $request->header('X-Session-Context') === 'user' => 'user',

            default => null,
        };

        if ($context !== null) {
            config(['session.cookie' => SessionCookieNames::forContext($context)]);
        }

        return $next($request);
    }
}
