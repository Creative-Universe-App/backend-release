<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;

final class RetailBranchResponse
{
    public static function fromChange(array $change): JsonResponse
    {
        return $change['branch'] === null
            ? self::conflict($change['candidates'])
            : response()->json($change['branch'], $change['created'] ? 201 : 200);
    }

    public static function conflict(array $candidates): JsonResponse
    {
        return response()->json(['message' => 'Review the existing stores before changing the branch identity.', 'candidates' => $candidates], 409);
    }
}
