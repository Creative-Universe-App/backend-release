<?php

use App\Http\Controllers\Fixtures\ODCS\Design\DesignController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/odcs/design')->middleware(RequireLocalPortalFixture::class)
    ->controller(DesignController::class)->group(function () {
        Route::post('requests', 'store')->name('fixture.odcs.design.requests.store');
        Route::post('requests/{design}/acc', 'accept')->name('fixture.odcs.design.requests.acc')->whereNumber('design');
        Route::get('requests/{design}', 'execute')->name('fixture.odcs.design.requests.show')->whereNumber('design');
        Route::post('requests/{design}/{action}', 'execute')->name('fixture.odcs.design.requests.transition')->whereNumber('design')
            ->whereIn('action', ['start', 'versions', 'review-internal', 'review-orderer', 'propose-replacement', 'decide-replacement', 'handoff-mode', 'handoff', 'rating', 'reassign']);
    });
