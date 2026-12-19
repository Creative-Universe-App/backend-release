<?php

use App\Http\Controllers\Portal\Auth\OnboardingController;
use App\Http\Controllers\Portal\Auth\SessionController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal')->name('portal.')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(SessionController::class)->group(function () {
        Route::get('csrf', 'csrf')->name('csrf');
        Route::post('login', 'login')->middleware('throttle:5,1,portal-auth')->name('login');
        Route::get('session', 'session')->name('session');
        Route::get('home', 'home')->name('home');
        Route::post('logout', 'logout')->name('logout');
    });

Route::prefix('api/portal')->name('portal.')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(OnboardingController::class)->group(function () {
        Route::get('onboarding', 'status')->name('onboarding');
        Route::post('onboarding', 'submit')->name('onboarding.submit');
        Route::get('creative-approvals', 'index')->name('creative-approvals');
        Route::get('creative-approvals/{candidate}', 'show')->whereNumber('candidate')->name('creative-approvals.show');
        Route::post('creative-approvals/{candidate}/decision', 'decision')->whereNumber('candidate')->name('creative-approvals.decision');
    });
