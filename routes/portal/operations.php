<?php

use App\Http\Controllers\Portal\Operations\OperationsController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::get('api/portal/dashboard/admin', [OperationsController::class, 'adminDashboard'])->name('portal.dashboard.admin')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');

Route::get('api/portal/dashboard/leadership', [OperationsController::class, 'leadership'])->name('portal.dashboard.leadership')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');

Route::get('api/portal/dashboard/leadership/design', [OperationsController::class, 'leadershipDesign'])->name('portal.dashboard.leadership.design')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');

Route::get('api/portal/operations/activity', [OperationsController::class, 'activity'])->name('portal.operations.activity')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');

Route::match(['get', 'post'], 'api/portal/operations/database-health', [OperationsController::class, 'health'])->name('portal.operations.database-health.health')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');
