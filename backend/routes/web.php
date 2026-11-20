<?php

use Illuminate\Support\Facades\Route;

// The UI is the static page set in public/ (admin/, sales/, hr/ …). Laravel only serves the API
// plus these two entry points.
Route::get('/', function () {
    // SaaS central domain: the marketing website; an agency (or the single-company CRM): its sign-in page.
    if (config('platform.enabled') && ! app(\App\Platform\Tenancy::class)->active()) {
        return app(\App\Platform\Http\Controllers\SiteController::class)->page('index');
    }

    return redirect('/auth/Login.html');
});

// Public client upload link (handover §7): https://app.morenaproperties.co.za/u/{token}
// Private iCal feed (token in the URL) for phone / Outlook / Google calendars.
Route::get('/calendar/{token}.ics', [\App\Http\Controllers\Api\V1\AppointmentController::class, 'feed'])->where('token', '[A-Za-z0-9]{40}');

// Sign-in page background image (stored privately, served here so no storage symlink is needed).
// Listing photos (brochures, listing pages): only files under listing-photos/ are public.
Route::get('/media/listing-photos/{file}', function (string $file) {
    abort_unless(preg_match('/^[A-Za-z0-9._-]+$/', $file), 404);
    $path = 'listing-photos/'.$file;
    // Photos uploaded before the move to Bunny may still be in the old public folder.
    $old = storage_path('app/public/'.$path);
    if (! \App\Services\FileStore::bunny() && is_file($old)) {
        return response()->file($old, ['Cache-Control' => 'public, max-age=604800']);
    }
    try {
        return \App\Services\FileStore::serve($path, null, null, true, ['Cache-Control' => 'public, max-age=604800']);
    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
        abort_unless(is_file($old), 404);

        return response()->file($old, ['Cache-Control' => 'public, max-age=604800']);
    }
})->where('file', '[A-Za-z0-9._-]+');
Route::get('/branding/login-image', [\App\Http\Controllers\Api\V1\BrandingController::class, 'image']);
// White-label: every page's colours, logo, icon and app manifest come from the agency's settings (no session needed).
foreach (['theme.css' => 'theme', 'logo' => 'logo', 'icon' => 'icon', 'manifest.webmanifest' => 'manifest'] as $uri => $action) {
    Route::get('/branding/'.$uri, [\App\Http\Controllers\Api\V1\BrandingController::class, $action])
        ->withoutMiddleware([\Illuminate\Session\Middleware\StartSession::class, \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class]);
}

// Inspection photos/videos and signatures: time-limited signed links (work in <img>/<video>, the app and PDFs).
Route::get('/inspection-media/{media}', [\App\Http\Controllers\Api\V1\InspectionController::class, 'media'])->name('inspection.media')->middleware('signed');
Route::get('/inspection-signature/{inspection}/{role}', [\App\Http\Controllers\Api\V1\InspectionController::class, 'signature'])
    ->name('inspection.signature')->where('role', 'agent|tenant1|tenant2')->middleware('signed');

// The page uses relative asset paths, so hand off to its real location with the token in the query.
Route::get('/u/{token}', fn (string $token) => redirect('/client-upload/Upload.html?t='.$token))
    ->where('token', '[a-z0-9]{6,64}');

// Digital business cards (public): the card, its photo, "save contact" vCard, button-tap counts and the enquiry form.
Route::prefix('card/{slug}')->where(['slug' => '[a-z0-9-]{2,80}'])->group(function () {
    Route::get('/', [\App\Http\Controllers\CardController::class, 'show'])->middleware('throttle:120,1');
    Route::get('photo', [\App\Http\Controllers\CardController::class, 'photo'])->middleware('throttle:240,1');
    Route::get('contact.vcf', [\App\Http\Controllers\CardController::class, 'vcard'])->middleware('throttle:30,1');
    Route::post('track', [\App\Http\Controllers\CardController::class, 'track'])->middleware('throttle:60,1');
    Route::post('lead', [\App\Http\Controllers\CardController::class, 'lead'])->middleware('throttle:6,1');
});

// Property Insights (public): shared report links and the "What's my home worth?" valuation widget.
Route::get('/insights/r/{token}', [\App\Http\Controllers\InsightsPublicController::class, 'report'])->where('token', '[A-Za-z0-9]{20,40}')->middleware('throttle:120,1');
Route::get('/insights/worth', [\App\Http\Controllers\InsightsPublicController::class, 'worth'])->middleware('throttle:120,1');
Route::post('/insights/worth', [\App\Http\Controllers\InsightsPublicController::class, 'estimate'])->middleware('throttle:5,1');

// POPIA opt-out link in every marketing email (birthday, anniversary, group mailings).
Route::get('/optout/{token}', [\App\Http\Controllers\OptOutController::class, 'show'])->where('token', '[A-Za-z0-9]{4,40}')->middleware('throttle:30,1');
Route::post('/optout/{token}', [\App\Http\Controllers\OptOutController::class, 'store'])->where('token', '[A-Za-z0-9]{4,40}')->middleware('throttle:10,1');

// Show-day sign-in (QR at the door): visitors become leads for the listing agent.
Route::get('/showday/{token}', [\App\Http\Controllers\ShowdayController::class, 'show'])->where('token', '[A-Za-z0-9]{32}');
Route::post('/showday/{token}', [\App\Http\Controllers\ShowdayController::class, 'store'])->where('token', '[A-Za-z0-9]{32}')->middleware('throttle:20,1');

// Sale progress for buyers and sellers (private link, no sign-in).
Route::get('/track/{token}', [\App\Http\Controllers\TrackController::class, 'show'])->where('token', '[A-Za-z0-9]{32}')->middleware('throttle:60,1');
