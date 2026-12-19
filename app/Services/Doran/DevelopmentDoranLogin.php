<?php

namespace App\Services\Doran;

use Illuminate\Support\Facades\Hash;
use RuntimeException;

final class DevelopmentDoranLogin implements DoranLoginPort
{
    public function verify(#[\SensitiveParameter] string $username, #[\SensitiveParameter] string $password): array
    {
        $accounts = config('app.development_doran_accounts');
        if (! app()->environment('local') || config('app.development_portal') !== true || ! is_array($accounts) || $accounts === []) {
            return ['status' => 'unavailable'];
        }
        $account = $accounts[$username] ?? null;
        if ($account === null) {
            return ['status' => 'rejected'];
        }
        if (! is_array($account) || ! is_string($account['password_hash'] ?? null)) {
            return ['status' => 'unavailable'];
        }
        try {
            $verified = strlen($password) <= 72 && ! str_contains($password, "\0")
                && Hash::check($password, $account['password_hash']);
        } catch (RuntimeException) {
            return ['status' => 'unavailable'];
        }
        if (! $verified) {
            return ['status' => 'rejected'];
        }
        $result = ['status' => 'verified', 'username' => $username];
        if (DoranAccounts::validIdentifier($account['subject'] ?? null)) {
            $result['subject'] = 'sandbox:'.$account['subject'];
        }
        foreach (['email', 'name'] as $field) {
            if (is_string($account[$field] ?? null)) {
                $result[$field] = $account[$field];
            }
        }

        return $result;
    }
}
