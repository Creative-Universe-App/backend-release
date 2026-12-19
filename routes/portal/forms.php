<?php

use App\Http\Controllers\Portal\Forms\FormDraftController;
use App\Http\Controllers\Portal\Forms\FormResponseController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/forms/drafts')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(FormDraftController::class)->group(function () {
        Route::get('', 'index')->name('portal.forms.drafts.index');
        Route::post('', 'store')->name('portal.forms.drafts.store');
        Route::get('{form}', 'show')->name('portal.forms.drafts.show')->whereNumber('form');
        Route::put('{form}', 'update')->name('portal.forms.drafts.update')->whereNumber('form');
        Route::post('{form}/preview', 'preview')->name('portal.forms.drafts.preview')->whereNumber('form');
        Route::post('{form}/publish', 'publish')->name('portal.forms.drafts.publish')->whereNumber('form');
        Route::post('{form}/close', 'close')->name('portal.forms.drafts.close')->whereNumber('form');
    });

Route::prefix('api/portal/forms/{form}/responses')->where(['form' => '[0-9]+'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(FormResponseController::class)->group(function () {
        Route::get('/', 'index')->name('portal.forms.responses.index');
        Route::get('export', 'export')->name('portal.forms.responses.export');
        Route::put('access/{account}', 'setAccess')->name('portal.forms.responses.access.update')->whereNumber('account');
        Route::post('/', 'store')->name('portal.forms.responses.store');
        Route::put('{response}', 'update')->name('portal.forms.responses.update')->whereNumber('response');
        Route::delete('{response}', 'delete')->name('portal.forms.responses.delete')->whereNumber('response');
    });

Route::prefix('api/portal/forms/{form}/public')->where(['form' => '[0-9]+'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(FormResponseController::class)->group(function () {
        Route::get('/', 'publicForm')->name('portal.forms.public.show');
        Route::post('/', 'publicSubmit')->name('portal.forms.public.submit')->middleware('throttle:15,1,public-form');
    });
