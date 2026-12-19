<?php

use App\Http\Controllers\Portal\ODCS\Production\ProductionAgendaController;
use App\Http\Controllers\Portal\ODCS\Production\ProductionOutputController;
use App\Http\Controllers\Portal\ODCS\Production\ProductionRequestController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/odcs/production/agendas')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(ProductionAgendaController::class)->group(function () {
        Route::post('/', 'store')->name('portal.production.agendas.store');
        Route::get('{agenda}', 'show')->name('portal.production.agendas.show')->whereNumber('agenda');
        Route::patch('{agenda}', 'update')->name('portal.production.agendas.update')->whereNumber('agenda');
        Route::post('{agenda}/cancel', 'cancel')->name('portal.production.agendas.cancel')->whereNumber('agenda');
    });

require __DIR__.'/video.php';

Route::prefix('api/portal/odcs/production/requests/{production}/outputs')->where(['production' => '[0-9]+', 'output' => '[0-9]+'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(ProductionOutputController::class)->group(function () {
        Route::get('/', 'index')->name('portal.production.requests.outputs.index');
        Route::post('/', 'store')->name('portal.production.requests.outputs.store');
        Route::post('{output}/review', 'review')->name('portal.production.requests.outputs.review');
        Route::post('{output}/revise', 'revise')->name('portal.production.requests.outputs.revise');
        Route::post('{output}/accept', 'accept')->name('portal.production.requests.outputs.accept');
        Route::post('{output}/publication', 'publication')->name('portal.production.requests.outputs.publication');
    });

require __DIR__.'/photo.php';

Route::prefix('api/portal/odcs/production/requests')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(ProductionRequestController::class)->group(function () {
        Route::get('', 'index')->name('portal.production.requests.index');
        Route::post('', 'store')->name('portal.production.requests.store');
        Route::get('{production}', 'show')->name('portal.production.requests.show')->whereNumber('production');
        Route::get('{production}/briefs', 'history')->name('portal.production.requests.briefs.history')->whereNumber('production');
        Route::put('{production}/brief', 'updateBrief')->name('portal.production.requests.brief.update')->whereNumber('production');
        Route::post('{production}/submit', 'submit')->name('portal.production.requests.submit')->whereNumber('production');
        Route::post('{production}/brief-acc', 'approveVideoBrief')->name('portal.production.requests.brief-acc')->whereNumber('production');
    });
