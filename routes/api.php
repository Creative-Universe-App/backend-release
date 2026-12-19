<?php

use App\Http\Middleware\RequireLocalDevelopmentProfile;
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
