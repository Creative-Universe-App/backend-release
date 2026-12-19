<?php

namespace App\Services\Development;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

final class LocalPortalAccounts
{
    private const ROLES = [
        'root' => 'admin',
        'user' => 'member',
        'creative' => 'creative_designer',
        'manager' => 'manager',
        'spv' => 'spv',
    ];

    public static function provisioningEnabled(): bool
    {
        return config('app.development_portal') === true
            && (DevelopmentProfile::sqliteAdminEnabled() || DevelopmentProfile::mysqlPortalLoginEnabled());
    }

    public function find(string $username): ?object
    {
        if (! isset(self::ROLES[$username])) {
            return null;
        }

        return DB::table('auth_identities')->where([
            'provider' => 'local', 'username' => $username, 'provider_subject' => 'dev-portal:'.$username,
        ])->first();
    }

    public function role(int $user): ?string
    {
        return $this->fixtureRole($user)['role'];
    }

    /**
     * @param  array{int, string}|null  $credential
     * @return array{provisioned: bool, role: ?string, credential_verified: bool}
     */
    public function fixtureRole(int $user, #[\SensitiveParameter] ?array $credential = null): array
    {
        $query = DB::table('auth_identities as identity')
            ->leftJoin('user_roles as access', function ($join) {
                $join->on('access.user_id', '=', 'identity.user_id')->where('access.access_enabled', true);
            })
            ->where('identity.user_id', $user)->where('identity.provider', 'local')
            ->where('identity.provider_subject', 'like', 'dev-portal:%')
            ->select('identity.username', 'identity.provider_subject', 'access.role as enabled_role');
        if ($credential !== null) {
            $query->selectSub(fn (Builder $check) => $check->from('auth_identities')->select('id')->where([
                'id' => $credential[0], 'user_id' => $user, 'provider' => 'local', 'password_hash' => $credential[1],
            ]), 'verified_credential_id');
        }

        $identity = $query->first();
        if ($identity === null) {
            return ['provisioned' => false, 'role' => null, 'credential_verified' => false];
        }

        $role = self::ROLES[$identity->username] ?? null;
        $authorized = $identity->provider_subject === 'dev-portal:'.$identity->username
            && $identity->enabled_role === $role;

        return [
            'provisioned' => true,
            'role' => $authorized ? $role : null,
            'credential_verified' => isset($identity->verified_credential_id),
        ];
    }

    public function provision(#[\SensitiveParameter] string $password): void
    {
        if (! self::provisioningEnabled()) {
            throw new RuntimeException('Local Portal provisioning is disabled.');
        }

        $this->storeFixtures($password);
    }

    public function provisionForStaging(#[\SensitiveParameter] mixed $password, bool $resetPassword = false): bool
    {
        if (! app()->environment('staging') || ! is_string($password)
            || $password === '' || strlen($password) > 72 || str_contains($password, "\0")) {
            return false;
        }

        $this->storeFixtures($password, $resetPassword);

        return true;
    }

    private function storeFixtures(#[\SensitiveParameter] string $password, bool $resetPassword = false): void
    {
        DB::transaction(function () use ($password, $resetPassword): void {
            $now = now();
            DB::table('departments')->insertOrIgnore(['code' => 'creative', 'name' => 'Creative', 'is_active' => true]);
            $department = DB::table('departments')->where('code', 'creative')->value('id');

            foreach (self::ROLES as $username => $role) {
                $identity = $this->find($username);
                $taken = DB::table('auth_identities')->where('username', $username)->where('provider', 'local');
                if ($identity !== null) {
                    $taken->where('id', '!=', $identity->id);
                }
                if ($taken->exists() || ($identity !== null && ((! $resetPassword && ! Hash::check($password, $identity->password_hash))
                    || $this->role($identity->user_id) !== $role))) {
                    throw new RuntimeException("Existing local account conflicts with fixture: {$username}.");
                }
                if ($identity !== null) {
                    if ($resetPassword) {
                        DB::table('auth_identities')->where('id', $identity->id)
                            ->update(['password_hash' => Hash::make($password)]);
                    }
                    continue;
                }

                $creative = ! in_array($role, ['member', 'admin'], true);
                $user = DB::table('users')->insertGetId([
                    'name' => $username, 'department_id' => $creative ? $department : null,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('auth_identities')->insert([
                    'user_id' => $user, 'provider' => 'local', 'username' => $username,
                    'provider_subject' => 'dev-portal:'.$username, 'password_hash' => Hash::make($password),
                ]);
                DB::table('user_roles')->insert(['user_id' => $user, 'role' => $role, 'access_enabled' => true]);
                DB::table('onboarding_states')->insert([
                    'user_id' => $user, 'status' => 'completed', 'submitted_at' => $now, 'completed_at' => $now,
                ]);
                if ($creative) {
                    DB::table('creative_memberships')->insert(['user_id' => $user, 'role' => $role, 'started_at' => $now]);
                }
            }
        }, 3);
    }
}
