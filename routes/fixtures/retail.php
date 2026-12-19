<?php

use App\Http\Controllers\Fixtures\Retail\RetailController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/retail')->middleware(RequireLocalPortalFixture::class)
    ->controller(RetailController::class)->group(function () {
        Route::get('timeline', 'timeline')->name('fixture.retail.timeline');
        Route::get('performance', 'performance')->name('fixture.retail.performance');
        Route::put('access/{scope}/{user}', 'access')->name('fixture.retail.access')->whereIn('scope', ['branding', 'report'])->whereNumber('user');
        Route::post('stores', 'createStore')->name('fixture.retail.stores.store');
        Route::get('stores/{store}', 'showStore')->name('fixture.retail.stores.show')->whereNumber('store');
        Route::patch('stores/{store}', 'updateStore')->name('fixture.retail.stores.update')->whereNumber('store');
        Route::post('stores/{store}/openings', 'createOpening')->name('fixture.retail.stores.openings.store')->whereNumber('store');
        Route::patch('openings/{opening}', 'updateOpening')->name('fixture.retail.openings.update')->whereNumber('opening');
        Route::post('tasks', 'createTask')->name('fixture.retail.tasks.store');
        Route::get('tasks', 'tasks')->name('fixture.retail.tasks.index');
        Route::post('tasks/{task}/status', 'status')->name('fixture.retail.tasks.status')->whereNumber('task');
        Route::patch('tasks/{task}/deadline', 'deadline')->name('fixture.retail.tasks.deadline')->whereNumber('task');
        Route::get('tasks/{task}', 'showTask')->name('fixture.retail.tasks.show')->whereNumber('task');
        Route::patch('tasks/{task}/people', 'people')->name('fixture.retail.tasks.people')->whereNumber('task');
        Route::post('tasks/{task}/files', 'upload')->name('fixture.retail.tasks.files.upload')->whereNumber('task');
        Route::get('tasks/{task}/files/{file}', 'file')->name('fixture.retail.tasks.files.download')->whereNumber(['task', 'file']);
    });
