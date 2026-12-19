<?php

namespace App\Services\Portal;

use App\Models\User;
use App\Services\Development\LocalPortalAccounts;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DeviceSessionRegistry
{
    public function __construct(private PortalAccountAccess $access, private LocalPortalAccounts $developmentAccounts) {}

    public function reserve(int $user, string $token, string $label, ?int $replace, ?array $credential = null, bool $portalFixture = false): ?int
    {
        return $this->allocate($user, $token, $label, $replace, 'local', function () use ($user, $credential, $portalFixture) {
            if ($portalFixture) {
                abort_if($credential === null, 401);
                $fixture = $this->developmentAccounts->fixtureRole($user, $credential);
                abort_unless($fixture['role'] !== null && $this->access->restriction($user) === null, 401);
                abort_unless($fixture['credential_verified'], 401, 'Login rejected.');

                return;
            }

            abort_unless($this->role($user) === 'admin', 401);
            if ($credential !== null) {
                abort_unless(DB::table('auth_identities')->where('id', $credential[0])
                    ->where('user_id', $user)->where('provider', 'local')
                    ->where('password_hash', $credential[1])->exists(), 401, 'Login rejected.');
            }
        });
    }

    public function reserveDoran(int $user, int $identity, string $token, string $label, ?int $replace): ?int
    {
        return $this->allocate($user, $token, $label, $replace, 'doran', function () use ($user, $identity) {
            abort_unless(DB::table('auth_identities')->where(['id' => $identity, 'user_id' => $user, 'provider' => 'doran'])->exists()
                && DB::table('user_roles')->where(['user_id' => $user, 'access_enabled' => false])->doesntExist()
                && $this->access->restriction($user) === null, 403);
        });
    }

    private function allocate(int $user, string $token, string $label, ?int $replace, string $provider, Closure $authorize): ?int
    {
        return DB::transaction(function () use ($user, $token, $label, $replace, $provider, $authorize) {
            // Take the SQLite write lock before reading authorization or availability.
            $this->release($this->occupied($user)->where('last_activity_at', '<=', $this->cutoff()));
            $authorize();

            if ($replace !== null) {
                abort_unless($this->release($this->active($user)->where('id', $replace)) === 1, 404);
            }

            $used = $this->active($user)->pluck('slot')->all();
            $available = array_diff(range(1, 4), $used);
            if ($available === []) {
                return null;
            }

            $id = DB::table('account_device_sessions')->insertGetId([
                'user_id' => $user, 'slot' => reset($available), 'token_hash' => hash('sha256', $token),
                'provider' => $provider, 'device_label' => $label,
                'created_at' => now(), 'last_activity_at' => now(),
            ]);
            DB::table('users')->where('id', $user)->update(['last_login_at' => now()]);
            $this->audit('signed_in', $user, $provider);

            return $id;
        }, 3);
    }

    public function role(int $user): ?string
    {
        return DB::table('user_roles')->where('user_id', $user)->where('access_enabled', true)
            ->whereIn('role', ['admin', 'member'])->value('role');
    }

    public function touch(int $user, string $token): ?int
    {
        $device = $this->active($user)->where('token_hash', hash('sha256', $token));

        // MySQL reports zero changed rows when the device was already touched this second.
        $device->update(['last_activity_at' => now()]);

        return $device->value('id');
    }

    public function devices(int $user): Collection
    {
        return $this->active($user)->orderBy('id')->get(['id', 'device_label', 'last_activity_at']);
    }

    public function isActive(int $user, int $device): bool
    {
        return $this->active($user)->where('id', $device)->exists();
    }

    public function revoke(int $user, ?int $device = null): int
    {
        $query = $this->occupied($user);

        return $this->release($device === null ? $query : $query->where('id', $device));
    }

    public function revokeAllCredentials(int $user): array
    {
        $devices = $this->revoke($user);
        $tokens = DB::table('personal_access_tokens')->where('tokenable_type', (new User)->getMorphClass())
            ->where('tokenable_id', $user)->delete();
        DB::table('users')->where('id', $user)->update(['remember_token' => null]);

        return ['devices_revoked' => $devices, 'tokens_revoked' => $tokens];
    }

    public function audit(string $reason, ?int $user = null, string $provider = 'local'): void
    {
        DB::table('auth_audit_events')->insert([
            'reason_code' => $reason, 'user_id' => $user, 'provider' => $provider, 'created_at' => now(),
        ]);
    }

    public function rotate(int $user, string $token, string $replacement): bool
    {
        return $this->active($user)->where('token_hash', hash('sha256', $token))
            ->update(['token_hash' => hash('sha256', $replacement)]) === 1;
    }

    private function release(Builder $query): int
    {
        return $query->update(['slot' => null, 'revoked_at' => now()]);
    }

    private function occupied(int $user): Builder
    {
        return DB::table('account_device_sessions')->where('user_id', $user)->whereNotNull('slot');
    }

    private function active(int $user): Builder
    {
        return $this->occupied($user)->where('last_activity_at', '>', $this->cutoff());
    }

    private function cutoff(): string
    {
        return now()->subMinutes((int) config('session.lifetime'))->toDateTimeString();
    }

    public function revokeDevice(PortalActor $current, int $device): void
    {
        PortalAccountAccess::requireCompleted($current);
        abort_if($current->device === $device, 409);
        $user = $current->user->id;
        abort_unless($this->revoke($user, $device) === 1, 404);
        $this->audit('portal_device_revoked', $user, $current->provider);
    }

    public function logoutAll(PortalActor $current, Closure $validate): void
    {
        PortalAccountAccess::requireCompleted($current);
        $validate();
        $user = $current->user->id;
        $this->revokeAllCredentials($user);
        $this->audit('portal_logout_all', $user, $current->provider);
    }

    public function historyForActor(PortalActor $actor, Closure $onlySignIns): LengthAwarePaginator
    {
        $current = PortalAccountAccess::requireCompleted($actor);
        $events = DB::table('auth_audit_events')->where('user_id', $current->user->id)
            ->when($onlySignIns(), fn ($query) => $query->where('reason_code', 'signed_in'))
            ->orderByDesc('id')->paginate(25, ['id', 'reason_code', 'provider', 'created_at']);

        return $events;
    }
}
