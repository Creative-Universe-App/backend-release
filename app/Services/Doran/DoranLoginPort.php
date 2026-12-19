<?php

namespace App\Services\Doran;

interface DoranLoginPort
{
    /** @return array{status: 'verified'|'rejected'|'unavailable', subject?: string, username?: string, email?: string, name?: string} */
    public function verify(#[\SensitiveParameter] string $username, #[\SensitiveParameter] string $password): array;
}
