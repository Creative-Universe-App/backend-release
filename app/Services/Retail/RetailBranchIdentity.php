<?php

namespace App\Services\Retail;

use Illuminate\Support\Str;

final class RetailBranchIdentity
{
    public static function normalize(string $value): string
    {
        return Str::lower(Str::squish($value));
    }

    public static function fingerprint(string $name, string $location): string
    {
        return hash('sha256', json_encode([self::normalize($name), self::normalize($location)], JSON_THROW_ON_ERROR));
    }
}
