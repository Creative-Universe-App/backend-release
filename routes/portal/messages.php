<?php

use App\Http\Controllers\Portal\Messages\MessageController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/messages')->name('portal.messages.')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(MessageController::class)->group(function () {
        Route::get('contacts', 'contacts')->name('contacts');
        Route::get('conversations', 'index')->name('index');
        Route::post('conversations', 'store')->name('conversations.store');
        Route::get('conversations/{conversation}/messages', 'messages')->whereNumber('conversation')->name('history');
        Route::post('conversations/{conversation}/messages', 'send')->name('send')->whereNumber('conversation');
        Route::get('conversations/{conversation}/media', 'media')->name('media')->whereNumber('conversation');
        Route::get('conversations/{conversation}/messages/{message}', 'showMessage')->whereNumber(['conversation', 'message'])->name('show');
        Route::get('conversations/{conversation}/messages/{message}/reference', 'openReference')->name('reference.open')->whereNumber(['conversation', 'message']);
        Route::get('conversations/{conversation}/messages/{message}/attachment', 'attachment')->name('attachment')->whereNumber(['conversation', 'message']);
        Route::post('conversations/{conversation}/read', 'advanceReadCheckpoint')->name('read')->whereNumber('conversation');
        Route::patch('conversations/{conversation}/preferences', 'preferences')->name('preferences.update')->whereNumber('conversation');
    });
