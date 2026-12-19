<?php

namespace App\Services\Doran;

final class SyntheticDoranLogin implements DoranLoginPort
{
    public function verify(#[\SensitiveParameter] string $username, #[\SensitiveParameter] string $password): array
    {
        if (! app()->environment('testing') || config('app.local_portal_fixture') !== true || $username === 'fixture-unavailable') {
            return ['status' => 'unavailable'];
        }

        if ($password !== 'fixture-only') {
            return ['status' => 'rejected'];
        }

        return match ($username) {
            'fixture-original', 'fixture-renamed' => [
                'status' => 'verified', 'subject' => 'fixture-001',
                'username' => $username, 'email' => 'shared@example.invalid',
            ],
            'fixture-incomplete' => ['status' => 'verified', 'username' => $username],
            default => ['status' => 'rejected'],
        };
    }
}
