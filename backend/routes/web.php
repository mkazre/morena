<?php

use Illuminate\Support\Facades\Route;

// The UI is the static page set in public/ (admin/, sales/, hr/ …). Laravel only serves the API
// plus these two entry points.
Route::redirect('/', '/auth/Login.html');

// Public client upload link (handover §7): https://app.morenaproperties.co.za/u/{token}
// Private iCal feed (token in the URL) for phone / Outlook / Google calendars.
Route::get('/calendar/{token}.ics', [\App\Http\Controllers\Api\V1\AppointmentController::class, 'feed'])->where('token', '[A-Za-z0-9]{40}');

// Sign-in page background image (stored privately, served here so no storage symlink is needed).
Route::get('/branding/login-image', [\App\Http\Controllers\Api\V1\BrandingController::class, 'image']);

// Inspection photos/videos and signatures: time-limited signed links (work in <img>/<video>, the app and PDFs).
Route::get('/inspection-media/{media}', [\App\Http\Controllers\Api\V1\InspectionController::class, 'media'])->name('inspection.media')->middleware('signed');
Route::get('/inspection-signature/{inspection}/{role}', [\App\Http\Controllers\Api\V1\InspectionController::class, 'signature'])
    ->name('inspection.signature')->where('role', 'agent|tenant1|tenant2')->middleware('signed');

// The page uses relative asset paths, so hand off to its real location with the token in the query.
Route::get('/u/{token}', fn (string $token) => redirect('/client-upload/Upload.html?t='.$token))
    ->where('token', '[a-z0-9]{6,64}');

// POPIA opt-out link in every marketing email (birthday, anniversary, group mailings).
Route::get('/optout/{token}', [\App\Http\Controllers\OptOutController::class, 'show'])->where('token', '[A-Za-z0-9]{4,40}')->middleware('throttle:30,1');
Route::post('/optout/{token}', [\App\Http\Controllers\OptOutController::class, 'store'])->where('token', '[A-Za-z0-9]{4,40}')->middleware('throttle:10,1');
