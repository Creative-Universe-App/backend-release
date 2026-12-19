<?php

use App\Http\Controllers\Fixtures\Auth\DoranLoginController;
use App\Http\Controllers\Fixtures\Auth\LocalPortalSessionController;
use App\Http\Controllers\Fixtures\Auth\OnboardingController;
use App\Http\Controllers\Fixtures\Auth\PortalController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::post('api/auth/doran/login', DoranLoginController::class)->name('fixture.auth.doran.login')
    ->middleware([RequireLocalPortalFixture::class, 'throttle:20,1']);

Route::prefix('api/auth')->middleware(RequireLocalPortalFixture::class)
    ->controller(OnboardingController::class)->group(function () {
        Route::get('onboarding', 'status')->name('fixture.auth.onboarding.status');
        Route::post('onboarding', 'submit')->name('fixture.auth.onboarding.submit');
        Route::post('onboarding/logout', 'logout')->name('fixture.auth.onboarding.logout');
        Route::post('creative-approvals/{candidate}/decision', 'decision')->name('fixture.auth.creative-approvals.decision')->whereNumber('candidate');
        Route::post('lifecycle/{candidate}/{action}', 'lifecycle')->name('fixture.auth.lifecycle')->whereNumber('candidate')->whereIn('action', ['resign', 'reactivate']);
    });

Route::prefix('api/auth')->middleware(RequireLocalPortalFixture::class)
    ->controller(LocalPortalSessionController::class)->group(function () {
        Route::post('login', 'login')->name('fixture.auth.login')->middleware('throttle:20,1');
        Route::get('me', 'me')->name('fixture.auth.me');
        Route::get('admin', 'admin')->name('fixture.auth.admin');
        Route::get('devices', 'index')->name('fixture.auth.devices.index');
        Route::delete('devices/{device}', 'revoke')->name('fixture.auth.devices.revoke')->whereNumber('device');
        Route::post('logout', 'logout')->name('fixture.auth.logout');
        Route::post('logout-all', 'logoutAll')->name('fixture.auth.logout-all');
    });

Route::prefix('api/auth')->middleware(RequireLocalPortalFixture::class)
    ->controller(PortalController::class)->group(function () {
        Route::get('home', 'home')->name('fixture.auth.home');
        Route::get('home/modules/{module}', 'module')->name('fixture.auth.home.modules.show');
        Route::get('account', 'account')->name('fixture.auth.account');
        Route::patch('account', 'updateAccount')->name('fixture.auth.account.update');
        Route::get('account/photo', 'photo')->name('fixture.auth.account.photo');
        Route::post('account/photo', 'replacePhoto')->name('fixture.auth.account.photo.replace');
        Route::delete('account/photo', 'removePhoto')->name('fixture.auth.account.photo.remove');
    });
