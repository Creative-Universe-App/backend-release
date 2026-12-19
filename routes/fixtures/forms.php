<?php

use App\Http\Controllers\Fixtures\Forms\FormController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/forms')->middleware(RequireLocalPortalFixture::class)->controller(FormController::class)->group(function () {
    Route::post('/', 'store')->name('fixture.forms.store');
    Route::get('{form}/preview', 'previewDefinition')->name('fixture.forms.preview.definition')->whereNumber('form');
    Route::post('{form}/preview', 'preview')->name('fixture.forms.preview')->whereNumber('form');
    Route::patch('{form}/draft', 'draft')->name('fixture.forms.draft')->whereNumber('form');
    Route::post('{form}/publish', 'publish')->name('fixture.forms.publish')->whereNumber('form');
    Route::post('{form}/close', 'close')->name('fixture.forms.close')->whereNumber('form');
    Route::get('{form}/fill', 'fill')->name('fixture.forms.fill')->whereNumber('form');
    Route::post('{form}/responses', 'submit')->name('fixture.forms.responses.submit')->whereNumber('form');
    Route::patch('{form}/responses/{response}', 'editResponse')->name('fixture.forms.responses.update')->whereNumber(['form', 'response']);
    Route::get('{form}/responses', 'responses')->name('fixture.forms.responses')->whereNumber('form');
    Route::get('{form}/export', 'export')->name('fixture.forms.export')->whereNumber('form');
    Route::get('{form}/versions/{version}', 'historicalDefinition')->name('fixture.forms.versions.show')->whereNumber(['form', 'version']);
});
