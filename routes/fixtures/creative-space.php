<?php

use App\Http\Controllers\Fixtures\CreativeSpace\AssessmentController;
use App\Http\Controllers\Fixtures\CreativeSpace\MemberProfileController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/creative-space')->middleware(RequireLocalPortalFixture::class)
    ->controller(AssessmentController::class)->group(function () {
        Route::put('assessments/{member}/{period}', 'save')->name('fixture.creative-space.assessments.save')->whereNumber('member');
        Route::post('assessments/{member}/{period}/publish', 'publish')->name('fixture.creative-space.assessments.publish')->whereNumber('member');
        Route::post('assessments/{member}/{period}/correct', 'correct')->name('fixture.creative-space.assessments.correct')->whereNumber('member');
        Route::get('reports/{member}/{period}', 'summary')->name('fixture.creative-space.reports.summary')->whereNumber('member');
        Route::get('reports/{member}/{period}/detail', 'detail')->name('fixture.creative-space.reports.detail')->whereNumber('member');
        Route::get('reports/{member}/{period}/pdf', 'pdf')->name('fixture.creative-space.reports.pdf')->whereNumber('member');
    });

Route::prefix('api/creative-space')->middleware(RequireLocalPortalFixture::class)
    ->controller(MemberProfileController::class)->group(function () {
        Route::get('directory', 'index')->name('fixture.creative-space.directory.index');
        Route::get('showcase/{member}', 'showcase')->name('fixture.creative-space.showcase')->whereNumber('member');
        Route::get('showcase/{member}/photo', 'photo')->whereNumber('member')->name('fixture.creative-space.photo');
        Route::get('membership-history/{member}', 'history')->name('fixture.creative-space.membership-history.history')->whereNumber('member');
    });
