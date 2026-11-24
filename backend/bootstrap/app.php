<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: fn () => \Illuminate\Support\Facades\Route::group([], base_path('routes/platform.php')),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The UI pages are served from this same origin, so the API uses
        // Sanctum's cookie/session auth (SPA mode) rather than bearer tokens.
        // SaaS: pick the agency from the subdomain before anything else (sessions and cache live in its database).
        $middleware->prepend(\App\Platform\Http\IdentifyTenant::class);
        $middleware->statefulApi();
        $middleware->appendToGroup('api', \App\Http\Middleware\UseBook::class);
        // Choose the set of books before records in the URL are looked up (otherwise {payment}, {journal}… are always
        // searched for in the sales books), but only once the user is signed in.
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, \App\Http\Middleware\UseBook::class);
        // SaaS: modules in the plan, read-only when suspended (no-op on the single-company CRM).
        $middleware->appendToGroup('api', \App\Platform\Http\PlanGate::class);
        // Public business-card forms: no signed-in session to protect, and a card may sit open for hours before
        // the customer sends it (bots are stopped by a honeypot, a timing token and rate limits instead).
        $middleware->validateCsrfTokens(except: ['card/*/lead', 'card/*/track', 'insights/worth', 'platform/payfast/itn', 'api/public/*', 'showday/*']);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Static pages call the API with fetch(); always answer API routes with JSON.
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*') || $request->is('platform/api/*') || $request->expectsJson());

        $exceptions->render(function (AuthenticationException $e, $request) {
            if (! $request->is('api/*') && ! $request->is('platform/api/*')) {
                return redirect('/auth/Login.html');
            }
        });
    })->create();
