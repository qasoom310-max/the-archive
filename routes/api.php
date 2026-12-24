<?php

declare(strict_types=1);

use App\Http\Controllers\Api\App\AuthController;
use App\Http\Controllers\Api\App\DeviceController;
use App\Http\Controllers\Api\EmailTrackController;
use App\Http\Controllers\Api\Office\OfficeAbdullahController;
use App\Http\Controllers\Api\Office\OfficeAdCalendarController;
use App\Http\Controllers\Api\Office\OfficeFareSeoController;
use App\Http\Controllers\Api\Office\OfficeLimousineController;
use App\Http\Controllers\Api\Office\OfficeMoneyController;
use App\Http\Controllers\Api\Office\OfficePosController;
use App\Http\Controllers\Api\Office\OfficeReadController;
use App\Http\Controllers\Api\Office\OfficeRentalController;
use App\Http\Middleware\AppLocale;
use App\Http\Middleware\AppWorkspace;
use App\Http\Middleware\OfficeApi;
use Illuminate\Support\Facades\Route;
use Modules\Limousine\Http\Controllers\App\TripController;

/*
| Emails to customers: /api/mail/{database}/{token}/…
|
| No sign-in and no session on purpose: these are asked for by the customer's
| mail program. The token (40 random characters, one per email) is the only
| key, and it opens nothing: the picture is always the same empty dot, and
| the button only ever goes where that one email's own button was pointing.
*/
Route::prefix('mail/{ws}/{token}')->where(['ws' => '[0-9]+', 'token' => '[A-Za-z0-9]{40}'])->group(function (): void {
    Route::get('/seen.gif', [EmailTrackController::class, 'seen'])->middleware('throttle:60,1')->name('mail.seen');
    Route::get('/go', [EmailTrackController::class, 'go'])->middleware('throttle:60,1')->name('mail.go');
});

/*
| The staff app (Android / iPhone): /api/app/…
|
| Signed in with a token (Sanctum, stored on Main). Every data route then runs
| inside the person's own business database (AppWorkspace), under the same
| permissions as the website — AccessControl and the trip-details lock apply
| exactly as they do on screen. The app sends `Accept: application/json`, so
| failures come back as JSON, never a redirect to the sign-in page.
*/
Route::prefix('app')->middleware(AppLocale::class)->group(function (): void {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:20,1');

    Route::middleware('auth:sanctum')->group(function (): void {
        // On Main, where the token lives.
        Route::post('/logout', [AuthController::class, 'logout']);

        Route::middleware([AppWorkspace::class, 'throttle:240,1'])->group(function (): void {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/account/deletion-request', [AuthController::class, 'requestDeletion'])->middleware('throttle:5,60');

            Route::post('/devices', [DeviceController::class, 'store']);
            Route::delete('/devices', [DeviceController::class, 'destroy']);

            Route::get('/trips', [TripController::class, 'index']);
            Route::get('/trips/{leg}', [TripController::class, 'show'])->whereNumber('leg');
            Route::get('/trips/{leg}/crew-options', [TripController::class, 'crewOptions'])->whereNumber('leg');
            // The message to copy, asked for at the moment of the tap (never the
            // copy_text of a trip the app opened earlier).
            Route::get('/trips/{leg}/copy-text', [TripController::class, 'copyText'])->whereNumber('leg');
            Route::post('/trips/{leg}/assign', [TripController::class, 'assign'])->whereNumber('leg');
        });
    });
});

/*
| The AI office (a separate app): /api/office/v1/…
|
| READ ONLY. An office key (php artisan office:key …), never a staff login; one
| business database per request, named in X-Workspace and listed on the key;
| GET only, and that database is locked to query_only while the request runs
| (OfficeApi). The rate limit runs first, while the cache is still Main's.
*/
Route::prefix('office/v1')->middleware(['throttle:120,1', OfficeApi::class])->group(function (): void {
    Route::get('/workspaces', [OfficeReadController::class, 'workspaces']);
    Route::get('/workspace', [OfficeReadController::class, 'workspace']);
    Route::get('/staff', [OfficeReadController::class, 'staff']);
    Route::get('/activity', [OfficeReadController::class, 'activity']);
    Route::get('/accounting/journal-entries', [OfficeReadController::class, 'journalEntries']);
    Route::get('/limousine/trips', [OfficeLimousineController::class, 'trips']);
    Route::get('/limousine/invoices', [OfficeLimousineController::class, 'invoices']);
    Route::get('/limousine/expenses', [OfficeLimousineController::class, 'expenses']);
    Route::get('/rental/orders', [OfficeRentalController::class, 'orders']);
    Route::get('/rental/fleet', [OfficeRentalController::class, 'fleet']);
    Route::get('/money/in', [OfficeMoneyController::class, 'in']);
    Route::get('/money/out', [OfficeMoneyController::class, 'out']);
    Route::get('/pos/sales', [OfficePosController::class, 'sales']);
    Route::get('/rental/fare-seo-requests', [OfficeFareSeoController::class, 'requests']);
    Route::get('/ads-calendar', [OfficeAdCalendarController::class, 'show']);
    Route::get('/abdullah/web-stats', [OfficeAbdullahController::class, 'webStats']);
});

/*
| The ONE thing an office key may write (owner, 2026-12-06): an SEO draft for a
| Rent Car Fares card a person asked the Marketing Manager for. Only a key
| switched on for it (`office:key fare-seo`); it lands as a draft a person approves.
*/
Route::prefix('office/v1')->middleware(['throttle:30,1', OfficeApi::class . ':' . OfficeApi::WRITE_FARE_SEO])->group(function (): void {
    Route::post('/rental/fare-cars/{id}/seo-draft', [OfficeFareSeoController::class, 'draft'])->whereNumber('id');
});

/*
| The second write (owner, 2026-12-10): the Marketing Manager may ADD selling
| windows to the ad calendar and EDIT the ones the office added. Only a key
| switched on for it (`office:key ad-calendar`). POST and PATCH only: there is
| no delete route on purpose, the owner's own events cannot be changed, and
| closures and the calendar's rules stay with the owner.
*/
Route::prefix('office/v1')->middleware(['throttle:30,1', OfficeApi::class . ':' . OfficeApi::WRITE_AD_CALENDAR])->group(function (): void {
    Route::post('/ads-calendar/events', [OfficeAdCalendarController::class, 'store']);
    Route::patch('/ads-calendar/events/{id}', [OfficeAdCalendarController::class, 'update'])->whereNumber('id');
});
