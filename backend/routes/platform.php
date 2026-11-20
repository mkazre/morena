<?php

use App\Platform\Http\CentralOnly;
use App\Platform\Http\Controllers\PayFastController;
use Illuminate\Support\Facades\Route;

/*
| Central domain only (PLATFORM_ENABLED): payments and — in later files — sign-up, workspace finder and the console.
*/
Route::middleware(['web', CentralOnly::class])->prefix('platform')->group(function () {
    Route::get('pay/{invoice}', [PayFastController::class, 'pay'])->name('platform.pay')->middleware('signed:relative');
    Route::post('payfast/itn', [PayFastController::class, 'itn'])->middleware('throttle:120,1');
});
