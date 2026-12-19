<?php

use App\Http\Middleware\MeasurePortalAuth;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use App\Services\Design\InfeasibleDesignDeadlineException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(MeasurePortalAuth::class);
        $middleware->statefulApi();
        $middleware->trimStrings(except: ['new_password']);
        $middleware->prependToPriorityList(StartSession::class, RequireLocalDevelopmentProfile::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['new_password']);
        $exceptions->dontReport(InfeasibleDesignDeadlineException::class);
        $exceptions->render(fn (InfeasibleDesignDeadlineException $failure) => response()->json([
            'message' => $failure->getMessage(),
            'errors' => ['requested_date' => ['Choose a feasible deadline.']],
            'earliest_date' => $failure->earliestDate,
        ], 422));
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
