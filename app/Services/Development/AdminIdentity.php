<?php

namespace App\Services\Development;

use App\Models\User;
use App\Services\Portal\DeviceSessionRegistry;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AdminIdentity
{
    public const USERNAME_PATTERN = '/\A[a-z][a-z0-9-]{2,39}\z/';

    public function __construct(private DeviceSessionRegistry $devices) {}

    public function find(string $username): ?object
    {
        return DB::table('auth_identities')->where('provider', 'local')
            ->where('provider_subject', $this->subject($username))->where('username', $username)->first();
    }

    public function verifiesPassword(object $identity, #[\SensitiveParameter] string $password): bool
    {
        try {
            return strlen($password) <= 72 && ! str_contains($password, "\0")
                && Hash::check($password, $identity->password_hash);
        } catch (RuntimeException) {
            return false;
        }
    }

    public function provision(string $username, string $password): bool
    {
        $hash = Hash::make($password);

        return DB::transaction(function () use ($username, $hash) {
            if (DB::table('auth_identities')->where('provider', 'local')
                ->where('username', $username)->exists()) {
                return false;
            }

            $id = DB::table('users')->insertGetId(['name' => $username, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('auth_identities')->insert([
                'user_id' => $id, 'provider' => 'local', 'provider_subject' => $this->subject($username),
                'username' => $username, 'password_hash' => $hash,
            ]);
            DB::table('user_roles')->insert(['user_id' => $id, 'role' => 'admin', 'access_enabled' => true]);

            return true;
        }, 3);
    }

    public function changePassword(int $user, int $device, #[\SensitiveParameter] string $currentPassword, #[\SensitiveParameter] string $newPassword): void
    {
        $identity = $this->soleDevelopmentIdentity($user);
        abort_if($identity === null, 403);

        try {
            $valid = Hash::check($currentPassword, $identity->password_hash);
        } catch (RuntimeException) {
            $valid = false;
        }
        if (! $valid) {
            throw ValidationException::withMessages(['current_password' => 'Password rejected.']);
        }

        $hash = Hash::make($newPassword);
        DB::transaction(function () use ($user, $device, $identity, $hash) {
            // Acquire SQLite's writer lock before reading authorization or active devices.
            // The old hash also prevents an overlapping rotation from overwriting a new credential.
            $updated = DB::table('auth_identities')->where('id', $identity->id)
                ->where('user_id', $user)->where('provider', 'local')
                ->where('provider_subject', $identity->provider_subject)->where('username', $identity->username)
                ->where('password_hash', $identity->password_hash)->update(['password_hash' => $hash]);
            abort_unless($updated === 1, 409);
            abort_unless($this->devices->role($user) === 'admin'
                && ! DB::table('auth_identities')->where('user_id', $user)->where('id', '!=', $identity->id)->exists(), 403);
            abort_unless($this->devices->isActive($user, $device), 401);

            $this->revokeCredentials($user, 'dev_password_changed');
        }, 3);
    }

    public function recoverLastAdmin(int $user, #[\SensitiveParameter] string $password): bool
    {
        $hash = Hash::make($password);

        return DB::transaction(function () use ($user, $hash): bool {
            // Serialize the eligibility check with provisioning, role updates and session reservation.
            DB::table('users')->where('id', $user)->update(['id' => $user]);
            $admins = DB::table('user_roles')->where('role', 'admin')->where('access_enabled', true)
                ->whereExists(DB::table('auth_identities')->whereColumn('user_id', 'user_roles.user_id')->where('provider', 'local'))
                ->limit(2)->pluck('user_id');
            if ($admins->count() !== 1 || (int) $admins->first() !== $user) {
                return false;
            }
            $identity = $this->soleDevelopmentIdentity($user);
            if ($identity === null) {
                return false;
            }

            DB::table('auth_identities')->where('id', $identity->id)->update(['password_hash' => $hash]);
            $this->revokeCredentials($user, 'dev_password_recovered');

            return true;
        }, 3);
    }

    public function resetOtherAdmin(int $actor, int $target, #[\SensitiveParameter] string $password, string $reason): void
    {
        abort_if($actor === $target, 403);
        $hash = Hash::make($password);
        DB::transaction(function () use ($actor, $target, $hash, $reason): void {
            DB::table('users')->where('id', $target)->update(['id' => $target]);
            abort_unless($this->devices->role($actor) === 'admin' && $this->soleDevelopmentIdentity($actor) !== null, 403);
            $identity = $this->soleDevelopmentIdentity($target);
            abort_unless($identity !== null && $this->devices->role($target) === 'admin', 404);
            DB::table('auth_identities')->where('id', $identity->id)->update(['password_hash' => $hash]);
            $this->revokeCredentials($target, 'dev_password_reset');
            DB::table('account_admin_events')->insert([
                'user_id' => $target, 'actor_id' => $actor, 'action' => 'local_password_reset',
                'changes' => json_encode([], JSON_THROW_ON_ERROR), 'reason' => $reason, 'created_at' => now(),
            ]);
        }, 3);
    }

    public function canChangePassword(int $user): bool
    {
        return $this->soleDevelopmentIdentity($user) !== null;
    }

    private function soleDevelopmentIdentity(int $user): ?object
    {
        $identities = DB::table('auth_identities')->where('user_id', $user)->limit(2)->get();
        $identity = $identities->first();

        return $identities->count() === 1 && $identity->provider === 'local'
            && $identity->provider_subject === $this->subject($identity->username) ? $identity : null;
    }

    private function revokeCredentials(int $user, string $event): void
    {
        $this->devices->revoke($user);
        DB::table('personal_access_tokens')
            ->where('tokenable_type', (new User)->getMorphClass())->where('tokenable_id', $user)->delete();
        DB::table('users')->where('id', $user)->update(['remember_token' => null]);
        $this->devices->audit($event, $user);
    }

    private function subject(string $username): string
    {
        return 'dev-admin:'.$username;
    }

    public function changePortalPassword(PortalActor $current, Closure $validate): void
    {
        PortalAccountAccess::requireCompleted($current);
        abort_unless($current->role === PortalRole::Admin && $current->provider === 'local', 403);
        $input = $validate();
        foreach ($input as $value) {
            if (strlen($value) > 72 || str_contains($value, "\0")) {
                throw ValidationException::withMessages(['password' => 'Invalid password.']);
            }
        }
        if (strlen($input['new_password']) < 12) {
            throw ValidationException::withMessages(['new_password' => 'Password must have 12-72 bytes.']);
        }
        $this->changePassword($current->user->id, $current->device, $input['current_password'], $input['new_password']);
    }

    public function resetPortalPassword(PortalActor $current, int $account, Closure $validate): void
    {
        PortalAccountAccess::requireCompleted($current);
        abort_unless($current->role === PortalRole::Admin && $current->provider === 'local', 403);
        $input = $validate();
        if (strlen($input['new_password']) < 12 || strlen($input['new_password']) > 72 || str_contains($input['new_password'], "\0")) {
            throw ValidationException::withMessages(['new_password' => 'Password must have 12-72 bytes.']);
        }
        $this->resetOtherAdmin($current->user->id, $account, $input['new_password'], $input['reason']);
    }

    public function localPortalAdmins(PortalActor $current, Closure $validate): LengthAwarePaginator
    {
        PortalAccountAccess::requireCompleted($current);
        abort_unless($current->role === PortalRole::Admin && $current->provider === 'local', 403);
        $input = $validate();
        $admins = DB::table('users')->join('auth_identities', 'auth_identities.user_id', '=', 'users.id')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->where('user_roles.role', PortalRole::Admin->value)->where('auth_identities.provider', 'local')
            ->where('auth_identities.provider_subject', 'like', 'dev-admin:%')
            ->when(isset($input['q']), fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('users.name', '%'.$input['q'].'%')->orWhereLike('auth_identities.username', '%'.$input['q'].'%')))
            ->orderBy('users.id')->paginate(25, ['users.id', 'users.name', 'auth_identities.username', 'user_roles.access_enabled']);

        return $admins;
    }
}
