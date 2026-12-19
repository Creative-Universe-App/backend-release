<?php

use App\Http\Controllers\Fixtures\ODCS\Photo\PhotoController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/odcs/production/agendas')->middleware(RequireLocalPortalFixture::class)
    ->controller(PhotoController::class)->group(function () {
        Route::post('/', 'schedule')->name('fixture.odcs.production.agendas.schedule');
        Route::get('{agenda}', 'agenda')->name('fixture.odcs.production.agendas.show')->whereNumber('agenda');
        Route::post('{agenda}/finish', 'finishAgenda')->name('fixture.odcs.production.agendas.finish')->whereNumber('agenda');
    });
