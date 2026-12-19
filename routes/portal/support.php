<?php

use App\Http\Controllers\Portal\Support\LoginTicketController;
use App\Http\Controllers\Portal\Support\SupportController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/support')->name('portal.support.')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(LoginTicketController::class)->group(function () {
        Route::post('login-tickets', 'store')->name('login-tickets.store')->middleware('throttle:10,1,portal-login-support');
        Route::get('login-queue', 'queue')->name('login-queue');
        Route::get('login-queue/{reference}', 'show')->whereUuid('reference')->name('login-detail');
        Route::post('login-queue/{reference}/{action}', 'update')->name('login-queue.update')->whereUuid('reference')
            ->whereIn('action', ['assign', 'reopen', 'status', 'follow-up', 'request-handoff']);
    });

Route::prefix('api/portal/support/tickets')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(SupportController::class)->group(function () {
        Route::post('/', 'store')->name('portal.support.tickets.store');
        Route::get('/', 'index')->name('portal.support.tickets.index');
        Route::get('queue', 'queue')->name('portal.support.tickets.queue');
        Route::get('summary', 'summary')->name('portal.support.tickets.summary');
        Route::get('{ticket}', 'show')->name('portal.support.tickets.show')->whereNumber('ticket');
        Route::get('{ticket}/attachment', 'attachment')->name('portal.support.tickets.attachment')->whereNumber('ticket');
        Route::post('{ticket}/claim', 'claim')->name('portal.support.tickets.claim')->whereNumber('ticket');
        Route::patch('{ticket}/status', 'status')->name('portal.support.tickets.status')->whereNumber('ticket');
        Route::post('{ticket}/assignment', 'assign')->name('portal.support.tickets.assignment.assign')->whereNumber('ticket');
        Route::post('{ticket}/handoff-request', 'requestHandoff')->name('portal.support.tickets.handoff-request.store')->whereNumber('ticket');
    });

Route::get('api/portal/support/guides', [SupportController::class, 'guides'])->name('portal.support.guides')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');
