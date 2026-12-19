<?php

namespace App\Services\Development;

final class DevelopmentProfile
{
    public static function sqliteAdminEnabled(): bool
    {
        return app()->environment('local')
            && config('app.development_admin') === true
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.driver') === 'sqlite';
    }

    public static function mysqlPortalLoginEnabled(): bool
    {
        $connection = config('database.default');

        return app()->environment('local')
            && config('app.development_portal') === true
            && config('app.development_mysql_login') === true
            && in_array($connection, ['mysql', 'mariadb'], true)
            && config("database.connections.{$connection}.driver") === $connection
            && in_array(config("database.connections.{$connection}.host"), ['localhost', '127.0.0.1', '::1'], true)
            && config('session.driver') === 'database'
            && in_array(config('session.connection'), [null, $connection], true);
    }
}
