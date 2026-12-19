<?php

use App\Services\Development\AdminIdentity;
use App\Services\Development\DevelopmentProfile;
use App\Services\Development\LocalPortalAccounts;
use App\Services\Notifications\PortalNotificationDelivery;
use App\Services\Portal\PortalDatabaseHealth;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('dev:provision-admin {username}', function (AdminIdentity $identities) {
    if (! DevelopmentProfile::sqliteAdminEnabled() && ! DevelopmentProfile::mysqlPortalLoginEnabled()) {
        $this->error('Development Admin provisioning is disabled.');

        return 1;
    }

    $username = $this->argument('username');
    if (! preg_match(AdminIdentity::USERNAME_PATTERN, $username)) {
        $this->error('Use a synthetic identifier: 3-40 lowercase letters, digits, or hyphens, starting with a letter.');

        return 1;
    }
    if ($identities->find($username) !== null) {
        $this->error('A local identity already exists. Nothing was changed.');

        return 1;
    }

    $password = $this->secret('Password', false);
    if (! is_string($password) || strlen($password) < 12 || strlen($password) > 72
        || str_contains($password, "\0")) {
        $this->error('Password must have 12-72 bytes and contain no NUL bytes.');

        return 1;
    }
    if (! $identities->provision($username, $password)) {
        $this->error('A local identity already exists. Nothing was changed.');

        return 1;
    }

    $this->info('Development Admin provisioned.');

    return 0;
})->purpose('Provision an Admin account in an opted-in local development profile');

Artisan::command('dev:provision-portal-accounts', function (LocalPortalAccounts $accounts) {
    if (! LocalPortalAccounts::provisioningEnabled()) {
        $this->error('Local Portal provisioning is disabled.');

        return 1;
    }

    $password = $this->input->isInteractive()
        ? $this->secret('Password for the five local accounts')
        : getenv('CU_DEV_PORTAL_FIXTURE_PASSWORD');
    if (! is_string($password) || $password === '' || strlen($password) > 72 || str_contains($password, "\0")) {
        $this->error('Provide a password of 1–72 bytes.');

        return 1;
    }

    $accounts->provision($password);
    $this->info('Local Portal accounts ready: root, user, creative, manager, spv.');

    return 0;
})->purpose('Provision five synthetic accounts for the local development Portal');

Artisan::command('dev:recover-last-admin {id}', function (AdminIdentity $identities) {
    if (! DevelopmentProfile::sqliteAdminEnabled() || config('app.development_password_change') !== true || app()->isDownForMaintenance()) {
        $this->error('Development Admin recovery is disabled.');

        return 1;
    }

    $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false || ! $this->confirm("Recover development Admin account {$id}?", false)) {
        $this->error('Recovery cancelled.');

        return 1;
    }

    $password = $this->secret('New password', false);
    $confirmation = $this->secret('Confirm new password', false);
    if (! is_string($password) || strlen($password) < 12 || strlen($password) > 72
        || str_contains($password, "\0") || $password !== $confirmation) {
        $this->error('Passwords must match and have 12-72 bytes without NUL bytes.');

        return 1;
    }
    if (! $identities->recoverLastAdmin($id, $password)) {
        $this->error('The target must be the only active local Admin and have only its development identity.');

        return 1;
    }

    $this->info('Development Admin password recovered. Sign in again.');

    return 0;
})->purpose('Recover the last active Admin only in opted-in local SQLite development');

Artisan::command('portal:deliver-notification-signals', function (PortalNotificationDelivery $delivery) {
    if (! PortalNotificationDelivery::enabled()) {
        $this->error('Portal notification broadcasts are disabled.');

        return 1;
    }
    $result = $delivery->drain(50);
    $this->info("Sent {$result['sent']}; failed {$result['failed']}.");

    return 0;
})->purpose('Deliver pending Portal notification signals in opted-in development');

Schedule::command('portal:deliver-notification-signals')->everyMinute()->withoutOverlapping()
    ->when(PortalNotificationDelivery::enabled(...));

Artisan::command('portal:check-database', function (PortalDatabaseHealth $health) {
    if (! DevelopmentProfile::sqliteAdminEnabled() || config('app.development_portal') !== true) {
        $this->error('Portal development health checks are disabled.');

        return 1;
    }
    $result = $health->check(null);
    $this->info('Database status: '.$result['status'].'.');

    return $result['status'] === 'healthy' ? 0 : 1;
})->purpose('Check the database only in opted-in Portal development');

Schedule::command('portal:check-database')->everyFiveMinutes()->withoutOverlapping()
    ->when(fn () => DevelopmentProfile::sqliteAdminEnabled() && config('app.development_portal') === true);
