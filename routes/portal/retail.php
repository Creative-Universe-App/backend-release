<?php

use App\Http\Controllers\Portal\Retail\RetailKvController;
use App\Http\Controllers\Portal\Retail\RetailOpeningController;
use App\Http\Controllers\Portal\Retail\RetailStoreController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/retail')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(RetailStoreController::class)->group(function () {
        Route::put('branding-access/{account}', 'access')->name('portal.retail.branding-access.access')->whereNumber('account');
        Route::get('vendors', 'vendors')->name('portal.retail.vendors');
        Route::get('stores', 'index')->name('portal.retail.stores.index');
        Route::post('stores', 'store')->name('portal.retail.stores.store');
        Route::get('stores/{store}', 'show')->name('portal.retail.stores.show')->whereNumber('store');
        Route::patch('stores/{store}', 'update')->name('portal.retail.stores.update')->whereNumber('store');
        Route::get('stores/{store}/history', 'history')->name('portal.retail.stores.history')->whereNumber('store');
    });

Route::prefix('api/portal/retail')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(RetailOpeningController::class)->group(function () {
        Route::get('timeline', 'timeline')->name('portal.retail.timeline');
        Route::get('stores/{store}/openings', 'index')->name('portal.retail.stores.openings.index')->whereNumber('store');
        Route::post('stores/{store}/openings', 'store')->name('portal.retail.stores.openings.store')->whereNumber('store');
        Route::patch('openings/{opening}', 'update')->name('portal.retail.openings.update')->whereNumber('opening');
        Route::get('openings/{opening}/history', 'history')->name('portal.retail.openings.history')->whereNumber('opening');
    });

Route::prefix('api/portal/retail/tasks')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(RetailKvController::class)->group(function () {
        Route::get('', 'index')->name('portal.retail.tasks.index');
        Route::post('', 'store')->name('portal.retail.tasks.store');
        Route::get('{task}', 'show')->whereNumber('task')->name('portal.retail.tasks.show');
        Route::patch('{task}/people', 'people')->name('portal.retail.tasks.people')->whereNumber('task');
        Route::post('{task}/files', 'upload')->name('portal.retail.tasks.files.upload')->whereNumber('task');
        Route::get('{task}/files/{file}', 'file')->name('portal.retail.tasks.files.download')->whereNumber(['task', 'file']);
        Route::post('{task}/status', 'status')->name('portal.retail.tasks.status')->whereNumber('task');
        Route::patch('{task}/deadline', 'deadline')->name('portal.retail.tasks.deadline')->whereNumber('task');
    });

Route::prefix('api/portal/retail')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(RetailKvController::class)->group(function () {
        Route::get('performance', 'performance')->name('portal.retail.performance');
        Route::get('designers', 'designers')->name('portal.retail.designers');
        Route::put('performance-access/{account}', 'reportAccess')->name('portal.retail.performance-access.update')->whereNumber('account');
        Route::get('stores/{store}/tasks', 'storeTasks')->name('portal.retail.stores.tasks.index')->whereNumber('store');
    });
