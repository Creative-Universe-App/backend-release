<?php

namespace App\Http\Middleware;

use App\Services\Development\DevelopmentProfile;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireLocalDevelopmentProfile
{
    public function handle(Request $request, Closure $next, ?string $feature = null): Response
    {
        abort_unless($this->allowsStagingPortal($request, $feature)
            || (! in_array($feature, ['staging.database_status', 'staging.database_migrate', 'staging.provision_accounts'], true)
                && $this->allowsLocalDevelopment($request, $feature)), 404);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function allowsStagingPortal(Request $request, ?string $feature): bool
    {
        if (! app()->environment('staging') || ! $request->isSecure()) {
            return false;
        }

        $allowedRoute = match ($feature) {
            'staging.database_migrate' => $request->routeIs('staging.database-migrate'),
            'staging.database_status' => $request->routeIs('staging.database-status'),
            'staging.provision_accounts' => $request->routeIs('staging.provision-accounts'),
            'app.development_portal' => $request->routeIs('portal.csrf', 'portal.login', 'portal.logout', 'portal.session',
                'portal.home', 'portal.onboarding', 'portal.onboarding.submit', 'portal.account.*', 'portal.notifications.index', 'portal.notifications.read',
                'portal.notifications.dismiss', 'portal.notifications.read-all', 'portal.notifications.open',
                'portal.messages.contacts', 'portal.messages.index', 'portal.messages.conversations.store',
                'portal.messages.history', 'portal.messages.send', 'portal.messages.attachment',
                'portal.messages.read', 'portal.messages.preferences.update',
                'portal.design.drafts.index', 'portal.design.drafts.store', 'portal.design.drafts.show',
                'portal.design.drafts.update', 'portal.design.requests.index', 'portal.design.requests.show')
                && ! $request->routeIs('portal.account.password'),
            default => false,
        };
        $token = config('app.staging_portal_gateway_token');

        return $allowedRoute
            && is_string($token)
            && strlen($token) >= 32
            && hash_equals($token, (string) $request->header('X-CU-Staging-Gateway'));
    }

    private function allowsLocalDevelopment(Request $request, ?string $feature): bool
    {
        $mysqlPortal = DevelopmentProfile::mysqlPortalLoginEnabled() && match ($feature) {
            'app.development_portal' => $request->routeIs('portal.csrf', 'portal.login', 'portal.logout', 'portal.session',
                'portal.onboarding', 'portal.onboarding.submit', 'portal.creative-approvals', 'portal.creative-approvals.*', 'portal.account.*', 'portal.notifications.index', 'portal.notifications.read',
                'portal.notifications.dismiss', 'portal.notifications.read-all', 'portal.notifications.open',
                'portal.messages.contacts', 'portal.messages.index', 'portal.messages.conversations.store',
                'portal.messages.history', 'portal.messages.send', 'portal.messages.attachment',
                'portal.messages.read', 'portal.messages.preferences.update',
                'portal.design.drafts.index', 'portal.design.drafts.store', 'portal.design.drafts.show',
                'portal.design.drafts.update', 'portal.design.requests.index', 'portal.design.requests.show'),
            'app.development_password_change' => $request->routeIs('portal.account.password'),
            default => false,
        };

        // Require a direct loopback connection, not an address claimed by a proxy.
        return (DevelopmentProfile::sqliteAdminEnabled() || $mysqlPortal)
            && ($feature === null || config($feature) === true)
            && config('session.driver') === 'database'
            && in_array(config('session.connection'), [null, $mysqlPortal ? config('database.default') : 'sqlite'], true)
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]'], true);
    }
}
