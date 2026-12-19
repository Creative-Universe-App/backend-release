<?php

namespace App\Providers;

use App\Http\Controllers\Portal\Auth\SessionController;
use App\Services\Doran\DevelopmentDoranLogin;
use App\Services\Doran\DoranLoginPort;
use App\Services\Doran\HttpDoranLogin;
use App\Services\Doran\SyntheticDoranLogin;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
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
        //
    }
}
