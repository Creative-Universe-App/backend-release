<?php

use App\Http\Controllers\Portal\ODCS\Design\DesignCancellationController;
use App\Http\Controllers\Portal\ODCS\Design\DesignDraftController;
use App\Http\Controllers\Portal\ODCS\Design\DesignHandoffController;
use App\Http\Controllers\Portal\ODCS\Design\DesignPauseController;
use App\Http\Controllers\Portal\ODCS\Design\DesignReplacementController;
use App\Http\Controllers\Portal\ODCS\Design\DesignRequestController;
use App\Http\Controllers\Portal\ODCS\Design\DesignWorkController;
use App\Http\Controllers\Portal\ODCS\Design\SpecialWorkController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/odcs/design/drafts')->name('portal.design.drafts.')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignDraftController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('{draft}', 'show')->name('show')->whereNumber('draft');
        Route::patch('{draft}', 'update')->name('update')->whereNumber('draft');
    });

Route::prefix('api/portal/odcs/design')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignRequestController::class)->group(function () {
        Route::get('drafts/{draft}/estimate', 'estimate')->name('portal.design.drafts.estimate')->whereNumber('draft');
        Route::post('drafts/{draft}/submit', 'submit')->name('portal.design.drafts.submit')->whereNumber('draft');
        Route::get('requests', 'index')->name('portal.design.requests.index');
        Route::get('requests/{design}', 'show')->whereNumber('design')->name('portal.design.requests.show');
        Route::get('requests/{design}/briefs', 'briefs')->name('portal.design.requests.briefs')->whereNumber('design');
        Route::get('requests/{design}/history', 'history')->name('portal.design.requests.history')->whereNumber('design');
        Route::post('requests/{design}/return', 'returnBrief')->name('portal.design.requests.return')->whereNumber('design');
        Route::post('requests/{design}/resubmit', 'resubmit')->name('portal.design.requests.resubmit')->whereNumber('design');
        Route::patch('requests/{design}/target', 'updateTarget')->name('portal.design.requests.target.update')->whereNumber('design');
        Route::post('requests/{design}/target-changes', 'requestTargetChange')->name('portal.design.requests.target-changes.store')->whereNumber('design');
        Route::post('requests/{design}/target-changes/{change}/decision', 'decideTargetChange')->name('portal.design.requests.target-changes.decision')->whereNumber(['design', 'change']);
        Route::post('requests/{design}/acc', 'accept')->name('portal.design.requests.acc')->whereNumber('design');
    });

Route::prefix('api/portal/odcs/design/requests/{design}')->where(['design' => '[0-9]+'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignWorkController::class)->group(function () {
        Route::post('start', 'start')->name('portal.design.requests.start');
        Route::post('reassign', 'reassign')->name('portal.design.requests.reassign');
        Route::post('urgent', 'requestUrgent')->name('portal.design.requests.urgent.store');
        Route::post('urgent/decision', 'decideUrgent')->name('portal.design.requests.urgent.decision');
        Route::get('outputs', 'outputs')->name('portal.design.requests.outputs');
        Route::get('outputs/{version}/file', 'outputFile')->name('portal.design.requests.outputs.file.download')->whereNumber('version');
        Route::post('outputs', 'submitOutput')->name('portal.design.requests.outputs.store');
        Route::post('review-spv', 'review')->name('portal.design.requests.review-spv.review');
        Route::post('review-orderer', 'reviewOrderer')->name('portal.design.requests.review-orderer');
        Route::post('estimate-minor', 'estimateMinor')->name('portal.design.requests.estimate-minor');
        Route::get('timing', 'timing')->name('portal.design.requests.timing');
    });

Route::prefix('api/portal/odcs/design/special')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->where(['project' => '[0-9]+', 'milestone' => '[0-9]+', 'account' => '[0-9]+', 'category' => '[a-z0-9-]+'])
    ->controller(SpecialWorkController::class)->group(function () {
        Route::post('/', 'store')->name('portal.design.special.store');
        Route::match(['put', 'delete'], 'external-categories/{category}/{account}', 'grant')->name('portal.design.special.external-categories.grant');
        Route::get('{project}', 'show')->name('portal.design.special.show');
        Route::post('{project}/client-acc', 'clientAcc')->name('portal.design.special.client-acc');
        Route::post('{project}/ceo-decision', 'ceoDecision')->name('portal.design.special.ceo-decision');
        Route::post('{project}/close', 'close')->name('portal.design.special.close');
        Route::post('{project}/milestones', 'milestone')->name('portal.design.special.milestones.store');
        Route::put('{project}/milestones/{milestone}', 'milestone')->name('portal.design.special.milestones.update');
        Route::post('{project}/milestones/{milestone}/{action}', 'milestoneAction')->name('portal.design.special.milestones.transition')->whereIn('action', ['estimate', 'confirm', 'finish']);
    });

Route::prefix('api/portal/odcs/design/requests/{design}')->where(['design' => '[0-9]+'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignHandoffController::class)->group(function () {
        Route::post('handoff', 'choose')->name('portal.design.requests.handoff.choose');
        Route::post('handoff/confirm', 'confirm')->name('portal.design.requests.handoff.confirm');
        Route::post('rating', 'rate')->name('portal.design.requests.rating.store');
    });

Route::prefix('api/portal/odcs/design')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignReplacementController::class)->group(function () {
        Route::get('replacements', 'index')->name('portal.design.replacements.index');
        Route::post('requests/{design}/replacements', 'propose')->name('portal.design.requests.replacements.propose')->whereNumber('design');
        Route::post('requests/{design}/replacements/{proposal}/decision', 'decide')->name('portal.design.requests.replacements.decision')->whereNumber(['design', 'proposal']);
    });

Route::prefix('api/portal/odcs/design')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignPauseController::class)->group(function () {
        Route::get('pause-requests', 'index')->name('portal.design.pause-requests.index');
        Route::post('requests/{design}/pause-requests', 'requestPause')->name('portal.design.requests.pause-requests.store')->whereNumber('design');
        Route::post('requests/{design}/pause', 'pause')->name('portal.design.requests.pause')->whereNumber('design');
        Route::post('requests/{design}/pause-requests/{pause}/decision', 'decide')->name('portal.design.requests.pause-requests.decision')->whereNumber(['design', 'pause']);
    });

Route::prefix('api/portal/odcs/design')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(DesignCancellationController::class)->group(function () {
        Route::get('cancellations', 'index')->name('portal.design.cancellations.index');
        Route::post('requests/{design}/cancellations', 'requestCancellation')->name('portal.design.requests.cancellations.store')->whereNumber('design');
        Route::post('requests/{design}/cancel', 'cancel')->name('portal.design.requests.cancel')->whereNumber('design');
        Route::post('requests/{design}/cancellations/{cancellation}/decision', 'decide')->name('portal.design.requests.cancellations.decision')->whereNumber(['design', 'cancellation']);
    });
