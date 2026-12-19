<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MeasurePortalAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->environment('local', 'testing', 'staging') || ! $request->is(
            'api/portal/csrf', 'api/portal/login', 'api/portal/session',
        )) {
            return $next($request);
        }

        $startedAt = defined('LARAVEL_START') ? LARAVEL_START : microtime(true);
        $response = $next($request);
        if ($response->isSuccessful()) {
            $milliseconds = (microtime(true) - $startedAt) * 1000;
            $response->headers->set('Server-Timing', sprintf('laravel;dur=%.1F', $milliseconds), false);
        }

        return $response;
    }
}
