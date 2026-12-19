<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireLocalPortalFixture
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(app()->environment('testing') && config('app.local_portal_fixture') === true, 404);

        return $next($request);
    }
}
