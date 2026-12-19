<?php

use App\Http\Controllers\Fixtures\ODCS\Photo\PhotoController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/odcs/photo/requests')->middleware(RequireLocalPortalFixture::class)
    ->controller(PhotoController::class)->group(function () {
        Route::post('/', 'store')->name('fixture.odcs.photo.requests.store');
        Route::get('{photo}', 'show')->name('fixture.odcs.photo.requests.show')->whereNumber('photo');
        Route::post('{photo}/{action}', 'execute')->name('fixture.odcs.photo.requests.transition')->whereNumber('photo')->whereIn('action', ['assign', 'moodboard', 'review', 'offer', 'receive']);
    });
