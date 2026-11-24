<?php

use App\Platform\Http\CentralOnly;
use App\Platform\Http\ConsoleActive;
use App\Platform\Http\Controllers\Console;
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
        Route::post('login', [Console\AccountController::class, 'login'])->middleware('throttle:platform-login');
        Route::middleware(['auth:platform', ConsoleActive::class])->group(function () {
            Route::post('logout', [Console\AccountController::class, 'logout']);
            Route::get('me', [Console\AccountController::class, 'whoami']);
            Route::put('me', [Console\AccountController::class, 'updateMe']);
            Route::put('me/password', [Console\AccountController::class, 'password'])->middleware('throttle:platform-login');
            Route::post('me/reset-two-factor', [Console\AccountController::class, 'resetMyTwoFactor'])->middleware('throttle:platform-login');
            Route::get('users', [Console\AccountController::class, 'users']);
            Route::post('users', [Console\AccountController::class, 'addUser']);
            Route::put('users/{id}', [Console\AccountController::class, 'updateUser'])->whereNumber('id');

            Route::get('dashboard', [Console\DashboardController::class, 'dashboard']);
            Route::get('search', [Console\DashboardController::class, 'search']);

            Route::get('tenants', [Console\AgencyController::class, 'index']);
            Route::post('tenants', [Console\AgencyController::class, 'store']);
            Route::prefix('tenants/{id}')->group(function () {
                Route::get('/', [Console\AgencyController::class, 'show']);
                Route::put('/', [Console\AgencyController::class, 'update']);
                Route::get('live', [Console\AgencyController::class, 'live']);
                Route::post('action', [Console\AgencyController::class, 'action']);
                Route::post('impersonate', [Console\AgencyController::class, 'impersonate']);
                Route::post('notes', [Console\AgencyController::class, 'addNote']);
                Route::match(['put', 'delete'], 'notes/{note}', [Console\AgencyController::class, 'updateNote'])->whereNumber('note');
                Route::get('people', [Console\AgencyController::class, 'people']);
                Route::post('people/{user}', [Console\AgencyController::class, 'personAction'])->whereNumber('user');
                Route::get('backups', [Console\AgencyController::class, 'backups']);
                Route::post('backups', [Console\AgencyController::class, 'backupNow']);
                Route::get('backups/{file}', [Console\AgencyController::class, 'backupDownload']);
            });

            Route::get('invoices', [Console\RevenueController::class, 'invoices']);
            Route::get('invoices/{id}', [Console\RevenueController::class, 'invoice'])->whereNumber('id');
            Route::get('payments', [Console\RevenueController::class, 'payments']);
            Route::get('collections', [Console\RevenueController::class, 'collections']);
            Route::get('plans', [Console\RevenueController::class, 'plans']);
            Route::post('plans', [Console\RevenueController::class, 'savePlan']);
            Route::put('plans/{id}', [Console\RevenueController::class, 'savePlan'])->whereNumber('id');
            Route::delete('plans/{id}', [Console\RevenueController::class, 'deletePlan'])->whereNumber('id');

            Route::get('leads', [Console\GrowthController::class, 'leads']);
            Route::post('leads', [Console\GrowthController::class, 'leadStore']);
            Route::get('leads/{id}', [Console\GrowthController::class, 'leadShow'])->whereNumber('id');
            Route::put('leads/{id}', [Console\GrowthController::class, 'leadUpdate'])->whereNumber('id');
            Route::delete('leads/{id}', [Console\GrowthController::class, 'leadDelete'])->whereNumber('id');
            Route::post('leads/{id}/notes', [Console\GrowthController::class, 'leadNote'])->whereNumber('id');
            Route::get('messages', [Console\GrowthController::class, 'messages']);
            Route::get('messages/reach', [Console\GrowthController::class, 'reach']);
            Route::post('announcements', [Console\GrowthController::class, 'saveAnnouncement']);
            Route::put('announcements/{id}', [Console\GrowthController::class, 'saveAnnouncement'])->whereNumber('id');
            Route::delete('announcements/{id}', [Console\GrowthController::class, 'deleteAnnouncement'])->whereNumber('id');
            Route::post('broadcasts', [Console\GrowthController::class, 'broadcast']);

            Route::get('health', [Console\SystemController::class, 'health']);
            Route::post('tasks', [Console\SystemController::class, 'runTask']);
            Route::get('jobs', [Console\SystemController::class, 'jobs']);
            Route::post('jobs', [Console\SystemController::class, 'jobAction']);
            Route::get('backups', [Console\SystemController::class, 'backups']);
            Route::get('audit', [Console\SystemController::class, 'audit_']);
            Route::get('settings', [Console\SystemController::class, 'settings']);
            Route::put('settings', [Console\SystemController::class, 'saveSettings']);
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

