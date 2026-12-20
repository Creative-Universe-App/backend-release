<?php

use App\Http\Middleware\RequireLocalDevelopmentProfile;
use App\Services\Development\LocalPortalAccounts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Console\Output\BufferedOutput;

Route::get('development-status.php', function () {
    $status = Artisan::call('migrate:status', ['--pending' => 2], new BufferedOutput);

    return response()->json([
        'migration_status' => match ($status) {
            0 => 'up_to_date',
            2 => 'pending',
            default => 'unavailable',
        },
        'local_account_count' => in_array($status, [0, 2], true) && DB::getSchemaBuilder()->hasTable('auth_identities')
            ? DB::table('auth_identities')->where('provider', 'local')->count()
            : null,
    ], in_array($status, [0, 2], true) ? 200 : 503);
})->name('staging.database-status')
    ->middleware([RequireLocalDevelopmentProfile::class.':staging.database_status', 'throttle:10,1,staging-database-status']);

Route::post('development-migrate.php', function () {
    $status = Artisan::call('migrate', [
        '--force' => true,
        '--no-interaction' => true,
        '--isolated' => 75,
    ], new BufferedOutput);

    return match ($status) {
        0 => response()->noContent(),
        75 => response()->json(['code' => 'migration_in_progress'], 409),
        default => response()->json(['code' => 'migration_failed'], 503),
    };
})->name('staging.database-migrate')
    ->middleware([RequireLocalDevelopmentProfile::class.':staging.database_migrate', 'throttle:3,1,staging-database-migrate']);

Route::post('development-seed.php', function (Request $request, LocalPortalAccounts $accounts) {
    if (! $request->isJson() || ! $accounts->provisionForStaging($request->json('password'), $request->json('reset_password') === true)) {
        return response()->json(['code' => 'invalid_fixture_password'], 422);
    }

    return response()->noContent();
})->name('staging.provision-accounts')
    ->middleware([RequireLocalDevelopmentProfile::class.':staging.provision_accounts', 'throttle:5,1,staging-provision-accounts']);
