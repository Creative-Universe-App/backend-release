<?php

use App\Http\Controllers\Portal\ODCS\Photo\PhotoMoodboardController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/odcs/production/requests/{production}/moodboards')->where(['production' => '[0-9]+'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(PhotoMoodboardController::class)->group(function () {
        Route::get('/', 'index')->name('portal.production.requests.moodboards.index');
        Route::post('/', 'store')->name('portal.production.requests.moodboards.store');
        Route::put('assignment', 'assign')->name('portal.production.requests.moodboards.assignment.assign');
        Route::post('{version}/decision', 'decide')->name('portal.production.requests.moodboards.decision')->whereNumber('version');
    });
