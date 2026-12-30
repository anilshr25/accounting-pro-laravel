<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CentralAuth
{
    public function handle(Request $request, Closure $next)
    {
        if (! Auth::guard('owner')->check() && ! Auth::guard('user')->check()) {
            $this->authenticateFromSignedRequest($request);
        }

        if (! Auth::guard('owner')->check() && ! Auth::guard('user')->check()) {
            return response()->json([
                'status' => 'Unauthorized',
                'message' => 'Please login first.',
            ], 401);
        }

        return $next($request);
    }

    private function authenticateFromSignedRequest(Request $request): void
    {
        if (! $this->hasValidSignedRequest($request) || ! $request->routeIs('ledger.pdf', 'customer.export.download', 'supplier.export.download')) {
            return;
        }

        $context = $request->query('context');
        $actor = $request->query('actor');

        if (! in_array($context, ['owner', 'user'], true) || ! $actor) {
            return;
        }

        Auth::guard($context)->loginUsingId($actor);
    }

    private function hasValidSignedRequest(Request $request): bool
    {
        if ($request->routeIs('customer.export.download', 'supplier.export.download')) {
            return $request->hasValidRelativeSignature();
        }

        return $request->hasValidSignature();
    }
}
