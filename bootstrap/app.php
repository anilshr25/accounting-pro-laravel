<?php

use App\Http\Middleware\CentralAuth;
use App\Http\Middleware\CheckAuthMiddleware;
use App\Http\Middleware\CheckBrowserOrigin;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\EnsureMobileOwner;
use App\Http\Middleware\EnsureTenantOwner;
use App\Http\Middleware\HandleMultipartPut;
use App\Http\Middleware\InitializeTenantFromSession;
use App\Http\Middleware\InitializeTenantFromToken;
use App\Http\Middleware\SetSessionCookie;
use App\Http\Middleware\TransformAPIHeaders;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('loan:reminder')
            ->dailyAt('08:00')
            ->withoutOverlapping()
            ->onOneServer();

        $schedule->command('salary:generate-due-payments')
            ->dailyAt('08:05')
            ->withoutOverlapping()
            ->onOneServer();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(SetSessionCookie::class);
        $middleware->prepend(CheckBrowserOrigin::class);
        $middleware->alias([
            'permission.type' => CheckPermission::class,
            'tenant' => InitializeTenancyByDomain::class,
            'prevent_access_from_central_domains' => PreventAccessFromCentralDomains::class,
            'user' => CheckAuthMiddleware::class,
            'tenant.owner' => EnsureTenantOwner::class,
            'mobile.owner' => EnsureMobileOwner::class,
            'stateful' => EnsureFrontendRequestsAreStateful::class,
            'central.auth' => CentralAuth::class,
            'tenant.session' => InitializeTenantFromSession::class,
            'tenant.token' => InitializeTenantFromToken::class,
        ])->web([
            TransformAPIHeaders::class,
            HandleMultipartPut::class,
        ])->validateCsrfTokens(['api/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
