<?php

use App\Http\Controllers\Fixtures\Support\LoginTicketController;
use App\Http\Controllers\Fixtures\Support\OperationsController;
use App\Http\Controllers\Fixtures\Support\SupportController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/support')->middleware(RequireLocalPortalFixture::class)
    ->controller(SupportController::class)->group(function () {
        Route::get('guides', 'guides')->name('fixture.support.guides');
        Route::get('tickets', 'index')->name('fixture.support.tickets.index');
        Route::post('tickets', 'store')->name('fixture.support.tickets.store');
        Route::get('queue', 'queue')->name('fixture.support.queue');
        Route::get('tickets/{ticket}', 'show')->name('fixture.support.tickets.show')->whereNumber('ticket');
        Route::post('tickets/{ticket}/claim', 'claim')->name('fixture.support.tickets.claim')->whereNumber('ticket');
        Route::patch('tickets/{ticket}/status', 'status')->name('fixture.support.tickets.status')->whereNumber('ticket');
    });

Route::prefix('api/support')->middleware(RequireLocalPortalFixture::class)
    ->controller(LoginTicketController::class)->group(function () {
        Route::post('login-tickets', 'store')->name('fixture.support.login-tickets.store')->middleware('throttle:10,1');
        Route::get('login-queue', 'queue')->name('fixture.support.login-queue.queue');
        Route::get('login-queue/{reference}', 'show')->name('fixture.support.login-queue.show')->whereUuid('reference');
    });

Route::prefix('api/support/operations')->middleware(RequireLocalPortalFixture::class)
    ->controller(OperationsController::class)->group(function () {
        Route::get('/', 'overview')->name('fixture.support.operations.overview');
        Route::get('audit', 'audit')->name('fixture.support.operations.audit');
    });
