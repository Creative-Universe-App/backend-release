<?php

namespace App\Services\Portal;

use App\Models\User;
use App\Services\Development\LocalPortalAccounts;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class PortalSession
{
    private const TOKEN = 'development_portal_device_token';

    private const PROVIDER = 'development_portal_provider';

    private const LIMITED = 'development_portal_limited';

    public function __construct(private DeviceSessionRegistry $devices, private PortalAccountAccess $access, private LocalPortalAccounts $developmentAccounts) {}

    public function open(Request $request, User $user, string $token, string $provider, string $state): void
    {
        Auth::guard('web')->login($user);
        $request->session()->put([
            self::TOKEN => $token,
            self::PROVIDER => $provider,
            self::LIMITED => $state !== PortalAccessState::Completed->value,
        ]);
    }

    /** @return array{user: User, device: int, provider: string, state: string, role: ?string} */
    public function current(Request $request): array
    {
        return $this->currentActor($request)->toSessionArray();
    }

    public function currentActor(Request $request): PortalActor
    {
        return $this->resolve($request, refreshBrowser: true);
    }

    public function transaction(Request $request, Closure $action): mixed
    {
        return $this->transactionAsActor($request, fn (PortalActor $actor) => $action($actor->toSessionArray()));
    }

    public function transactionAsActor(Request $request, Closure $action): mixed
    {
        // Finish any promotion before the action starts. A rolled-back domain write must
        // not restore the old registry token after the browser has switched sessions.
        $this->currentActor($request);

        return DB::transaction(fn () => $action($this->resolve($request, refreshBrowser: false)), 3);
    }

    private function resolve(Request $request, bool $refreshBrowser): PortalActor
    {
        $user = Auth::guard('web')->user();
        $token = $request->session()->get(self::TOKEN);
        $provider = $request->session()->get(self::PROVIDER);
        abort_unless($user instanceof User && is_string($token) && in_array($provider, ['local', 'doran'], true), 401);
        $device = $this->devices->touch($user->id, $token);
        if ($device === null) {
            if ($refreshBrowser) {
                $this->forget($request);
            }
            abort(401);
        }

        if ($provider === 'local') {
            $state = PortalAccessState::Completed->value;
            $fixture = $this->developmentAccounts->fixtureRole($user->id);
            $role = $fixture['provisioned']
                ? $fixture['role']
                : ($this->devices->role($user->id) === PortalRole::Admin->value ? PortalRole::Admin->value : null);
            $allowed = $role !== null && $this->access->restriction($user->id) === null;
        } else {
            $state = DB::table('onboarding_states')->where('user_id', $user->id)->value('status') ?? PortalAccessState::OnboardingRequired->value;
            $access = DB::table('user_roles')->where('user_id', $user->id)->first(['role', 'access_enabled']);
            $role = $access?->role;
            $allowed = $this->access->restriction($user->id) === null && match ($state) {
                PortalAccessState::OnboardingRequired->value, PortalAccessState::Pending->value => $access === null,
                PortalAccessState::Completed->value => $access?->access_enabled && ($role === PortalRole::Member->value || $this->access->hasCreativeMembership($user->id, $role)),
                default => false,
            };
        }
        if (! $allowed) {
            if ($refreshBrowser) {
                $this->devices->revoke($user->id, $device);
                $this->forget($request);
            }
            abort(403);
        }
        if ($state === PortalAccessState::Completed->value && $request->session()->get(self::LIMITED) === true) {
            abort_unless($refreshBrowser, 409);
            $newToken = bin2hex(random_bytes(32));
            abort_unless($this->devices->rotate($user->id, $token, $newToken), 401);
            $request->session()->regenerate(true);
            $request->session()->put([self::TOKEN => $newToken, self::LIMITED => false]);
        }

        return PortalActor::fromSessionArray(compact('user', 'device', 'provider', 'state', 'role'));
    }

    public function hasRejectedOnboarding(Request $request): bool
    {
        $token = $request->session()->get(self::TOKEN);

        return is_string($token) && $request->session()->get(self::PROVIDER) === 'doran'
            && DB::table('portal_onboarding_rejections')->where('token_hash', hash('sha256', $token))
                ->where('expires_at', '>', now())->exists();
    }

    public function forget(Request $request): void
    {
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
