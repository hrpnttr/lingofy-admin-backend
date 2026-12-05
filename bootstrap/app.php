<?php

use App\Console\Commands\ProvisionTenant;
use App\Http\Middleware\AuthenticateTenantAdmin;
use App\Http\Middleware\EnsureTenantAdminRole;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([ProvisionTenant::class])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'tenant.admin' => AuthenticateTenantAdmin::class,
            'tenant.role' => EnsureTenantAdminRole::class,
        ]);

        $middleware->trustProxies(at: '*');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
