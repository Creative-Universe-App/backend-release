<?php

use App\Http\Controllers\Development\Admin\AdminController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/dev/admin')->name('dev.admin.')->middleware(RequireLocalDevelopmentProfile::class)
    ->controller(AdminController::class)->group(function () {
        Route::get('csrf', 'csrf')->name('csrf');
        Route::post('login', 'login')->name('login')->middleware('throttle:5,1');
        Route::get('home', 'home')->name('home');
        Route::get('profile', 'profile')->name('profile');
        Route::patch('profile', 'updateProfile')->name('profile.update');
        Route::post('password', 'changePassword')->name('password.change')
            ->middleware([RequireLocalDevelopmentProfile::class.':app.development_password_change', 'throttle:5,1']);
        Route::get('history', 'history')->name('history');
        Route::get('devices', 'deviceIndex')->name('devices.index');
        Route::delete('devices/{device}', 'deviceRevoke')->name('devices.revoke')->whereNumber('device');
        Route::post('logout', 'logout')->name('logout');
        Route::post('logout-all', 'logoutAll')->name('logout-all');
    });
