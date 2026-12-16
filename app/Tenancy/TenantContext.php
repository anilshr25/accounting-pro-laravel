<?php

namespace App\Tenancy;

use Closure;
use Illuminate\Http\Request;
use Stancl\Tenancy\Contracts\Tenant;
use Symfony\Component\HttpFoundation\Response;

final class TenantContext
{
    public static function handle(Tenant $tenant, Request $request, Closure $next): Response
    {
        return self::run($tenant, function () use ($tenant, $request, $next) {
            TenantPool::configure();
            $request->attributes->set('tenant', $tenant);

            return $next($request);
        });
    }

    public static function run(Tenant $tenant, Closure $callback): mixed
    {
        try {
            tenancy()->initialize($tenant);

            return $callback();
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }
}
