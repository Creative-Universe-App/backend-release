<?php

namespace App\Providers;

use App\Http\Controllers\Portal\Auth\SessionController;
use App\Services\Development\StagingDatabaseConnector;
use App\Services\Development\StagingDatabaseSession;
use App\Services\Doran\DevelopmentDoranLogin;
use App\Services\Doran\DoranLoginPort;
use App\Services\Doran\HttpDoranLogin;
use App\Services\Doran\SyntheticDoranLogin;
use Illuminate\Database\Connectors\MariaDbConnector;
use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if ($this->app->environment('staging')) {
            $this->app->bind('db.connector.mariadb', fn () => new StagingDatabaseConnector(new MariaDbConnector));
            $this->app->bind('db.connector.mysql', fn () => new StagingDatabaseConnector(new MySqlConnector));
        }

        $this->app->bind(DoranLoginPort::class, SyntheticDoranLogin::class);
        $this->app->when(SessionController::class)
            ->needs(DoranLoginPort::class)
            ->give(fn ($app) => $app->make(
                config('app.development_mysql_login') === true || filled(config('app.doran_api_subject_field'))
                    ? HttpDoranLogin::class
                    : DevelopmentDoranLogin::class
            ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->environment('staging')) {
            $this->app->make('session')->extend('database', fn ($app) => new StagingDatabaseSession(
                $app['db']->connection(config('session.connection')),
                config('session.table'),
                config('session.lifetime'),
                $app,
            ));
        }
    }
}
