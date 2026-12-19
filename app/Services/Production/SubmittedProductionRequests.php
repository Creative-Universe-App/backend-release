<?php

namespace App\Services\Production;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class SubmittedProductionRequests
{
    public function find(int $id, ?string $kind = null, bool $lock = false): object
    {
        $request = DB::table('production_requests')->where('id', $id)->whereNotNull('submitted_at')
            ->when($kind !== null, fn (Builder $query) => $query->where('kind', $kind))
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();
        abort_if($request === null, 404);

        return $request;
    }
}
