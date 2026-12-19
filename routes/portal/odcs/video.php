<?php

use App\Http\Controllers\Portal\ODCS\Video\VideoPreproductionController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/odcs/production/requests/{production}')->where(['production' => '[0-9]+'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(VideoPreproductionController::class)->group(function () {
        Route::get('preproduction', 'show')->name('portal.production.requests.preproduction.show');
        Route::put('preproduction', 'save')->name('portal.production.requests.preproduction.save');
        Route::put('preproduction/priority', 'priority')->name('portal.production.requests.preproduction.priority');
        Route::put('assignments/{stage}', 'assign')->name('portal.production.requests.assignments.assign');
    });
