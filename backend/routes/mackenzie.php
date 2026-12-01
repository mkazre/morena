<?php

use App\Http\Controllers\Api\V1\ApplicationStaffController as Staff;
use App\Http\Controllers\Api\V1\IntakeAdminController as Intake;
use App\Http\Controllers\Api\V1\WorkloadController as Work;
use App\Http\Controllers\Portal\ClientAuthController as ClientAuth;
use App\Http\Controllers\Portal\ClientController as Client;
use App\Http\Controllers\Portal\PortalController as Portal;
use Illuminate\Support\Facades\Route;

/*
| Mackenzie Bonds: the client portal and bond origination. Loaded inside the /api/v1 group (routes/api.php).
| Client accounts can reach only portal/* and client/* (App\Http\Middleware\PortalClientsOnly).
*/

// ---- Public: services, forms and drafts (no account needed) --------------------------------------------------------
Route::prefix('portal')->middleware('throttle:portal-read')->group(function () {
    Route::get('info', [Portal::class, 'info']);
    Route::get('services/{slug}', [Portal::class, 'service'])->where('slug', '[a-z0-9-]+');
    Route::get('invites/{token}', [Portal::class, 'invite'])->where('token', '[A-Za-z0-9]{20,64}');
    Route::post('drafts', [Portal::class, 'save'])->middleware('throttle:portal-save');
    Route::get('drafts/{id}', [Portal::class, 'show'])->whereNumber('id');
    Route::put('drafts/{id}', [Portal::class, 'save'])->whereNumber('id')->middleware('throttle:portal-save');
    Route::delete('drafts/{id}', [Portal::class, 'destroy'])->whereNumber('id');
    Route::post('drafts/{id}/documents/{doc}/files', [Portal::class, 'upload'])->whereNumber(['id', 'doc'])->middleware('throttle:portal-upload');
    Route::delete('drafts/{id}/files/{file}', [Portal::class, 'deleteFile'])->whereNumber(['id', 'file']);
});
Route::post('client/register', [ClientAuth::class, 'register'])->middleware('throttle:client-register');
Route::post('client/verify', [ClientAuth::class, 'verify'])->middleware('throttle:client-verify');
Route::post('client/resend', [ClientAuth::class, 'resend'])->middleware('throttle:client-resend');

Route::middleware('auth:sanctum')->group(function () {
    // ---- The signed-in client ---------------------------------------------------------------------------------------
    Route::prefix('client')->middleware('role:client')->group(function () {
        Route::get('me', [Client::class, 'show']);
        Route::put('profile', [Client::class, 'update']);
        Route::get('applications', [Client::class, 'index']);
        Route::get('applications/{ref}', [Client::class, 'application']);
        Route::post('applications/{ref}/documents/{doc}/files', [Client::class, 'upload'])->whereNumber('doc')->middleware('throttle:portal-upload');
        Route::delete('applications/{ref}/files/{file}', [Client::class, 'deleteFile'])->whereNumber('file');
        Route::get('applications/{ref}/files/{file}', [Client::class, 'file'])->whereNumber('file');
        Route::post('applications/{ref}/messages', [Client::class, 'message'])->middleware('throttle:client-write');
        Route::post('applications/{ref}/offers/{id}/interest', [Client::class, 'offerInterest'])->whereNumber('id');
        Route::post('applications/{ref}/withdraw', [Client::class, 'withdraw']);
        Route::post('drafts/{id}/submit', [Client::class, 'submit'])->whereNumber('id')->middleware('throttle:client-write');
        Route::post('drafts/{id}/claim', [Client::class, 'claim'])->whereNumber('id');
        Route::delete('drafts/{id}', [Client::class, 'deleteDraft'])->whereNumber('id');
    });

    // ---- Staff: applications and bank submissions -------------------------------------------------------------------
    Route::middleware('role:admin|branch_manager|agent')->group(function () {
        Route::get('applications', [Staff::class, 'index']);
        Route::get('applications/files/{file}', [Staff::class, 'file']);
        Route::put('applications/documents/{doc}', [Staff::class, 'review']);
        Route::delete('applications/documents/{doc}', [Staff::class, 'removeRequest']);
        Route::post('applications/{application}/documents', [Staff::class, 'request']);
        Route::post('applications/{application}/messages', [Staff::class, 'message']);
        Route::get('deals/{deal}/application', [Staff::class, 'forDeal']);
        Route::get('deals/{deal}/submissions', [Staff::class, 'listSubmissions']);
        Route::post('deals/{deal}/submissions', [Staff::class, 'submit']);
        Route::put('submissions/{submission}', [Staff::class, 'updateSubmission']);
        Route::post('submissions/{submission}/accept', [Staff::class, 'accept']);
        Route::delete('submissions/{submission}', [Staff::class, 'destroySubmission']);
        Route::get('invites', [Work::class, 'invites']);
        Route::post('invites', [Work::class, 'invite']);
        Route::get('sla', [Work::class, 'sla']);
        Route::get('workload/consultants', [Work::class, 'consultants']);
    });
    Route::post('applications/{application}/assign', [Work::class, 'assign'])->middleware('role:admin|branch_manager');
    Route::put('sla', [Work::class, 'saveSla'])->middleware('role:admin');

    // ---- Admin: services, intake forms, client types, banks ---------------------------------------------------------
    Route::prefix('intake')->group(function () {
        Route::get('/', [Intake::class, 'index'])->middleware('role:admin|branch_manager');
        Route::get('services/{service}', [Intake::class, 'show'])->middleware('role:admin|branch_manager');
        Route::middleware('role:admin')->group(function () {
            Route::post('services', [Intake::class, 'storeService']);
            Route::put('services/{service}', [Intake::class, 'updateService']);
            Route::delete('services/{service}', [Intake::class, 'destroyService']);
            Route::put('order', [Intake::class, 'order']);
            Route::post('services/{service}/fields', [Intake::class, 'storeField']);
            Route::put('services/{service}/fields/{field}', [Intake::class, 'updateField']);
            Route::delete('services/{service}/fields/{field}', [Intake::class, 'destroyField']);
            Route::post('services/{service}/documents', [Intake::class, 'storeDocument']);
            Route::put('services/{service}/documents/{document}', [Intake::class, 'updateDocument']);
            Route::delete('services/{service}/documents/{document}', [Intake::class, 'destroyDocument']);
            Route::post('client-types', [Intake::class, 'saveClientType']);
            Route::put('client-types/{type}', [Intake::class, 'saveClientType']);
            Route::delete('client-types/{type}', [Intake::class, 'destroyClientType']);
            Route::post('banks', [Intake::class, 'saveBank']);
            Route::put('banks/{bank}', [Intake::class, 'saveBank']);
            Route::delete('banks/{bank}', [Intake::class, 'destroyBank']);
        });
    });
});
