<?php

namespace App\Http\Controllers\Fixtures\Auth;

use App\Services\Doran\DoranAccounts;
use App\Services\Doran\DoranLoginPort;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PDOException;

final class DoranLoginController
{
    public function __construct(private DoranAccounts $accounts) {}

    public function __invoke(Request $request, DoranLoginPort $doran): JsonResponse
    {
        abort_if(Auth::guard('web')->check(), 409);
        $input = $request->validate([
            'username' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string', 'max:150'],
        ]);
        $result = $doran->verify($input['username'], $input['password']);

        if ($result['status'] === 'rejected') {
            return $this->reject('doran_rejected', 401);
        }
        if ($result['status'] === 'unavailable') {
            return $this->reject('doran_unavailable', 503);
        }
        $subject = $result['subject'] ?? null;
        $username = $result['username'] ?? null;
        if ($result['status'] !== 'verified' || ! DoranAccounts::validIdentifier($subject) || ! DoranAccounts::validIdentifier($username)) {
            return $this->reject('doran_invalid_identity', 502);
        }

        try {
            $user = $this->accounts->resolve($subject, $username, $result['email'] ?? null);
        } catch (PDOException $exception) {
            // SQLite may reject a competing writer after the transaction retries.
            if (DB::connection()->getDriverName() !== 'sqlite' || ((int) ($exception->errorInfo[1] ?? 0) & 0xFF) !== 5) {
                throw $exception;
            }

            return response()->json(['code' => 'doran_identity_busy'], 503);
        }

        if ($user === null) {
            return $this->reject('doran_access_denied', 403);
        }

        // This marker is not a web guard login or a portal device credential.
        $request->session()->regenerate(true);
        $request->session()->put('doran_fixture_candidate_id', $user['id']);
        $request->session()->put('doran_fixture_generation', $user['generation']);

        return response()->json(['id' => $user['id'], 'state' => $user['state']]);
    }

    private function reject(string $reason, int $status): JsonResponse
    {
        $this->accounts->audit($reason);

        return response()->json(['code' => $reason], $status);
    }
}
