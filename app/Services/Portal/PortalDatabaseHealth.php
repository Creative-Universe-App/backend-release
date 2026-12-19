<?php

namespace App\Services\Portal;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class PortalDatabaseHealth
{
    private const PATH = 'operations/database-health.json';

    public function latest(): array
    {
        $contents = Storage::disk('local')->get(self::PATH);

        return $contents === null ? ['status' => 'not_checked', 'checked_at' => null, 'last_success_at' => null] : json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    }

    public function check(?int $actor): array
    {
        $previous = $this->latest();
        $checkedAt = now()->toIso8601String();
        try {
            DB::select('SELECT 1');
            $status = 'healthy';
        } catch (Throwable) {
            $status = 'unavailable';
        }
        $result = ['status' => $status, 'checked_at' => $checkedAt, 'actor_id' => $actor,
            'last_success_at' => $status === 'healthy' ? $checkedAt : $previous['last_success_at']];
        abort_unless(Storage::disk('local')->put(self::PATH, json_encode($result, JSON_THROW_ON_ERROR)), 503);

        return $result;
    }
}
