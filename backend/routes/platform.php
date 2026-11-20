<?php

use App\Platform\Http\CentralOnly;
use App\Platform\Http\Controllers\ConsoleController as C;
use App\Platform\Http\Controllers\ImpersonationController;
use App\Platform\Http\Controllers\PayFastController;
use App\Platform\Http\Controllers\PublicController as P;
use App\Platform\Http\Controllers\SiteController;
use Illuminate\Support\Facades\Route;

/*
| SaaS platform routes (PLATFORM_ENABLED). Central domain only: payments, the website's API, the console.
*/
Route::middleware(['web', CentralOnly::class])->group(function () {
    // Payments
    Route::get('platform/pay/{invoice}', [PayFastController::class, 'pay'])->name('platform.pay')->middleware('signed:relative');
    Route::post('platform/payfast/itn', [PayFastController::class, 'itn'])->middleware('throttle:platform-itn');

    // Website API (see deploy/site-contract.md)
    Route::prefix('api/public')->group(function () {
        Route::get('plans', [P::class, 'plans'])->middleware('throttle:platform-read');
        Route::get('slug-available', [P::class, 'slug'])->middleware('throttle:platform-read');
        Route::post('signup', [P::class, 'signup'])->middleware('throttle:platform-signup');
        Route::get('signup/{id}', [P::class, 'status'])->middleware('throttle:platform-read');
        Route::post('find-workspace', [P::class, 'findWorkspace'])->middleware('throttle:platform-email');
        Route::get('workspace/{slug}', [P::class, 'workspace'])->middleware('throttle:platform-read');
        Route::post('{kind}', [P::class, 'lead'])->whereIn('kind', ['contact', 'demo', 'newsletter'])->middleware('throttle:platform-email');
    });

    // Platform console (our staff)
    Route::get('platform', fn () => redirect('/console/index.html')); // the console page (its API stays under platform/api)
    Route::prefix('platform/api')->group(function () {
        Route::post('login', [C::class, 'login'])->middleware('throttle:platform-login');
        Route::middleware('auth:platform')->group(function () {
            Route::post('logout', [C::class, 'logout']);
            Route::get('me', [C::class, 'whoami']);
            Route::get('dashboard', [C::class, 'dashboard']);
            Route::get('tenants', [C::class, 'tenants']);
            Route::post('tenants', [C::class, 'createTenant']);
            Route::get('tenants/{id}', [C::class, 'tenant']);
            Route::post('tenants/{id}/action', [C::class, 'action']);
            Route::post('tenants/{id}/impersonate', [C::class, 'impersonate']);
            Route::get('plans', [C::class, 'plans']);
            Route::post('plans', [C::class, 'savePlan']);
            Route::put('plans/{id}', [C::class, 'savePlan'])->whereNumber('id');
            Route::get('invoices', [C::class, 'invoices']);
            Route::get('leads', [C::class, 'leads']);
            Route::put('leads/{id}', [C::class, 'leadStatus'])->whereNumber('id');
            Route::get('users', [C::class, 'users']);
            Route::post('users', [C::class, 'addUser']);
        });
    });
});

// Inside an agency: the one-time support sign-in made in the console.
Route::middleware('web')->get('platform-sso', [ImpersonationController::class, 'enter'])->middleware('throttle:platform-login');

// robots.txt / sitemap.xml for every host (agencies: never indexed).
Route::get('robots.txt', [SiteController::class, 'robots']);
Route::middleware(CentralOnly::class)->get('sitemap.xml', [SiteController::class, 'sitemap']);

// The marketing website at clean addresses (last: anything not matched above).
Route::middleware(['web', CentralOnly::class])->get('{path}', [SiteController::class, 'page'])->where('path', '[a-z0-9-]+(/[a-z0-9-]+)*');

