<?php

use App\Http\Controllers\CxpLaunchSessionController;
use App\Http\Controllers\CxpCsatLinkController;
use App\Http\Controllers\CxpCsatConfigController;
use App\Http\Controllers\CxpDashboardLinkController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| TransCXP launch session (tanpa JWT)
|--------------------------------------------------------------------------
| Server-to-server: TransCXP mengirim user/project (dan tiket opsional),
| TransSurvey membalas kode sekali pakai untuk diarahkan ke browser.
*/
Route::post('/cxp/launch-sessions', CxpLaunchSessionController::class)
    ->middleware('throttle:cxp-launch-api')
    ->name('cxp.launch-sessions.store');

/*
|--------------------------------------------------------------------------
| TransCXP CSAT link API
|--------------------------------------------------------------------------
| Server-to-server: TransCXP meminta tautan CSAT satu tiket, lalu mengirimkan
| tautan itu sendiri ke customer. Tidak ada email yang diantrekan.
*/
Route::post('/cxp/csat-links', CxpCsatLinkController::class)
    ->middleware('throttle:cxp-csat-link-api')
    ->name('cxp.csat-links.store');

/*
|--------------------------------------------------------------------------
| TransCXP CSAT config (read-only)
|--------------------------------------------------------------------------
| Server-to-server: TransCXP membaca konfigurasi CSAT per project agar tahu
| mode manual/otomatis boleh dipakai.
*/
Route::get('/cxp/csat-config', CxpCsatConfigController::class)
    ->middleware('throttle:cxp-csat-link-api')
    ->name('cxp.csat-config.show');

/*
|--------------------------------------------------------------------------
| TransCXP dashboard link API
|--------------------------------------------------------------------------
| Server-to-server: TransCXP meminta tautan SSO ke dashboard TransSurvey untuk
| satu project (id_project). Browser dibuka ke URL yang dibalas.
*/
Route::post('/cxp/dashboard-links', CxpDashboardLinkController::class)
    ->middleware('throttle:cxp-launch-api')
    ->name('cxp.dashboard-links.store');
