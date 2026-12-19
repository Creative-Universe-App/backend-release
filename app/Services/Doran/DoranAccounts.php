<?php

namespace App\Services\Doran;

use Illuminate\Support\Facades\DB;

final class DoranAccounts
{
    public function resolve(string $subject, string $username, mixed $email, ?string $name = null): ?array
    {
        return DB::transaction(function () use ($subject, $username, $email, $name): ?array {
            $query = DB::table('auth_identities')->where('provider', 'doran')->where('provider_subject', $subject);
            $identity = $query->first();
            $user = $identity?->user_id;
            if ($user !== null && DB::table('user_roles')->where('user_id', $user)->where('access_enabled', false)->exists()) {
                return null;
            }

            if (is_string($email) && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
                && DB::table('users')->whereRaw('lower(email) = lower(?)', [$email])->when($user !== null, fn ($query) => $query->where('id', '!=', $user))->doesntExist()) {
                $contact = ['email' => $email];
            } else {
                $contact = [];
            }

            if ($identity === null) {
                $user = DB::table('users')->insertGetId($contact + ['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
                $identityId = DB::table('auth_identities')->insertGetId([
                    'user_id' => $user, 'provider' => 'doran', 'provider_subject' => $subject, 'username' => $username,
                ]);
            } else {
                $identityId = $identity->id;
                $query->update(['username' => $username]);
                if ($contact !== []) {
                    DB::table('users')->where('id', $user)->update($contact + ['updated_at' => now()]);
                }
                if ($name !== null) {
                    DB::table('users')->where('id', $user)->whereNull('name')
                        ->update(['name' => $name, 'updated_at' => now()]);
                }
            }
            $this->audit('doran_verified', $user);

            $onboarding = DB::table('onboarding_states')->where('user_id', $user)->first();

            return [
                'id' => $user,
                'identity_id' => $identityId,
                'generation' => (int) ($onboarding->session_generation ?? 0),
                'state' => $onboarding->status ?? 'onboarding_required',
            ];
        }, attempts: 3);
    }

    public static function validIdentifier(mixed $value): bool
    {
        return is_string($value) && $value !== '' && trim($value) === $value && mb_strlen($value) <= 150;
    }

    public function audit(string $reason, ?int $user = null): void
    {
        DB::table('auth_audit_events')->insert([
            'reason_code' => $reason, 'user_id' => $user, 'provider' => 'doran', 'created_at' => now(),
        ]);
    }
}
