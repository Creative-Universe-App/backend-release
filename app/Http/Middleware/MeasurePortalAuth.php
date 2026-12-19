<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $request->attributes->set('portal_auth_timing', true);
        $connection = DB::connection();
        $queryTimeBefore = $connection->totalQueryDuration();
        $response = $next($request);
        if ($response->isSuccessful()) {
            $milliseconds = (microtime(true) - $startedAt) * 1000;
            $queryMilliseconds = $connection->totalQueryDuration() - $queryTimeBefore;
            $response->headers->set('Server-Timing', sprintf('laravel;dur=%.1F, portal_db;dur=%.1F', $milliseconds, $queryMilliseconds), false);
            foreach ($request->attributes->get('portal_login_db', []) as $phase => $duration) {
                $response->headers->set('Server-Timing', sprintf('%s;dur=%.1F', $phase, $duration), false);
            }
            foreach (['connect', 'session_read', 'session_write', 'session_gc'] as $phase) {
                $duration = $request->attributes->get('portal_db_'.$phase.'_ms');
                if ($duration !== null) {
                    $response->headers->set('Server-Timing', sprintf('portal_%s;dur=%.1F', $phase, $duration), false);
                }
            }
        }

        return $response;
    }
}
