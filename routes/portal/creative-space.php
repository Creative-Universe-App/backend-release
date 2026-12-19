<?php

use App\Http\Controllers\Portal\CreativeSpace\CreativeAssessmentController;
use App\Http\Controllers\Portal\CreativeSpace\CreativeReportController;
use App\Http\Controllers\Portal\CreativeSpace\MemberProfileController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/creative-space/reports/{member}/{period}')->where(['member' => '[0-9]+', 'period' => '[1-9][0-9]{3}-(0[1-9]|1[0-2])'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(CreativeReportController::class)->group(function () {
        Route::get('/', 'detail')->name('portal.creative-space.reports.detail');
        Route::get('summary', 'summary')->name('portal.creative-space.reports.summary');
        Route::get('pdf', 'pdf')->name('portal.creative-space.reports.pdf');
    });

Route::prefix('api/portal/creative-space/assessments/{member}/{period}')->where(['member' => '[0-9]+', 'period' => '[1-9][0-9]{3}-(0[1-9]|1[0-2])'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(CreativeAssessmentController::class)->group(function () {
        Route::put('/', 'save')->name('portal.creative-space.assessments.save');
        Route::post('publish', 'publish')->name('portal.creative-space.assessments.publish');
        Route::post('correct', 'correct')->name('portal.creative-space.assessments.correct');
    });

Route::prefix('api/portal/creative-space')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(MemberProfileController::class)->group(function () {
        Route::get('directory', 'index')->name('portal.creative-space.directory.index');
        Route::get('showcase/{member}', 'showcase')->name('portal.creative-space.showcase')->whereNumber('member');
        Route::get('showcase/{member}/photo', 'photo')->name('portal.creative-space.showcase.photo')->whereNumber('member');
        Route::patch('showcase/{member}/name', 'rename')->name('portal.creative-space.showcase.name.rename')->whereNumber('member');
        Route::put('showcase/{member}/work-profile', 'updateWorkProfile')->name('portal.creative-space.showcase.work-profile.update-work-profile')->whereNumber('member');
        Route::get('membership-history/{member}', 'history')->name('portal.creative-space.membership-history.history')->whereNumber('member');
    });
