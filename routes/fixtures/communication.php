<?php

use App\Http\Controllers\Fixtures\Communication\CommunicationController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/communication')->middleware(RequireLocalPortalFixture::class)
    ->controller(CommunicationController::class)->group(function () {
        Route::get('conversations/{conversation}/messages', 'messages')->name('fixture.communication.conversations.messages')->whereNumber('conversation');
        Route::post('conversations/{conversation}/messages', 'send')->name('fixture.communication.conversations.messages.send')->whereNumber('conversation');
        Route::get('conversations/{conversation}/messages/{message}/attachment', 'attachment')->name('fixture.communication.conversations.messages.attachment')->whereNumber(['conversation', 'message']);
        Route::get('inbox', 'inbox')->name('fixture.communication.inbox');
    });
