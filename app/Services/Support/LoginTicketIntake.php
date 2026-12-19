<?php

namespace App\Services\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LoginTicketIntake
{
    /** @return array{reference: string, created: bool} */
    public function record(array $input, string $table): array
    {
        $input['key'] = strtolower($input['key']);

        return DB::transaction(function () use ($input, $table): array {
            $created = DB::table($table)->insertOrIgnore($input + [
                'reference' => (string) Str::uuid(), 'created_at' => now(),
            ]);
            $ticket = DB::table($table)->where('key', $input['key'])->first();
            if ($ticket === null) {
                throw new LoginTicketConflictException;
            }
            foreach ($input as $field => $value) {
                if ($value !== $ticket->$field) {
                    throw new LoginTicketConflictException;
                }
            }

            return ['reference' => $ticket->reference, 'created' => (bool) $created];
        }, 3);
    }
}
