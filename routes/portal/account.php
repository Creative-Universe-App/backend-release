<?php

use App\Http\Controllers\Portal\Account\AccountController;
use App\Http\Controllers\Portal\Account\AccountLifecycleController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::get('api/portal/accounts', [AccountLifecycleController::class, 'index'])->name('portal.accounts.index')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');

Route::get('api/portal/local-admins', [AccountController::class, 'localAdmins'])->name('portal.local-admins.index')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');

Route::post('api/portal/accounts/{account}/reset-admin-password', [AccountController::class, 'resetAdminPassword'])->name('portal.accounts.reset-admin-password')
    ->whereNumber('account')->middleware([RequireLocalDevelopmentProfile::class.':app.development_portal',
        RequireLocalDevelopmentProfile::class.':app.development_password_change', 'throttle:5,1,portal-admin-reset']);

Route::prefix('api/portal/accounts/{account}')->where(['account' => '[0-9]+'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(AccountLifecycleController::class)->group(function () {
        Route::get('/', 'show')->name('portal.accounts.show');
        Route::get('history', 'history')->name('portal.accounts.history');
        Route::post('suspend', 'suspend')->name('portal.accounts.suspend');
        Route::post('resume', 'resume')->name('portal.accounts.resume');
        Route::post('resign', 'resign')->name('portal.accounts.resign');
        Route::post('reactivate', 'reactivate')->name('portal.accounts.reactivate');
        Route::post('transfer', 'transfer')->name('portal.accounts.transfer');
        Route::put('assessment-hrd', 'assessmentHrd')->name('portal.accounts.assessment-hrd');
        Route::patch('name', 'correctMemberName')->name('portal.accounts.name.update');
        Route::post('revoke-sessions', 'revokeSessions')->name('portal.accounts.revoke-sessions');
    });

Route::patch('api/portal/account/department', [AccountLifecycleController::class, 'transferOwn'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')->name('portal.account.department');

Route::prefix('api/portal/account')->name('portal.account.')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(AccountController::class)->group(function () {
        Route::get('photo', 'photo')->name('photo');
        Route::post('photo', 'replacePhoto')->name('photo.replace');
        Route::delete('photo', 'removePhoto')->name('photo.remove');
        Route::get('/', 'profile')->name('profile');
        Route::patch('/', 'updateProfile')->name('profile.update');
        Route::post('password', 'changePassword')->name('password')
            ->middleware([RequireLocalDevelopmentProfile::class.':app.development_password_change', 'throttle:5,1,portal-password']);
        Route::get('preferences', 'preferences')->name('preferences');
        Route::get('departments', 'departments')->name('departments');
        Route::put('preferences', 'savePreferences')->name('preferences.save');
        Route::get('devices', 'devices')->name('devices');
        Route::delete('devices/{device}', 'revokeDevice')->whereNumber('device')->name('devices.revoke');
        Route::post('logout-all', 'logoutAll')->name('logout-all');
        Route::get('history', 'history')->name('history');
    });
