<?php

namespace App\Http\Controllers\Portal\Auth;

use App\Models\User;
use App\Services\Development\AdminIdentity;
use App\Services\Development\LocalPortalAccounts;
use App\Services\Doran\DoranAccounts;
use App\Services\Doran\DoranLoginPort;
use App\Services\Portal\DeviceSessionRegistry;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalHomeProjection;
use App\Services\Portal\PortalSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PDOException;

final class SessionController
{
    public function __construct(
        private AdminIdentity $localIdentities,
        private LocalPortalAccounts $developmentAccounts,
        private DoranLoginPort $doran,
        private DoranAccounts $doranAccounts,
        private DeviceSessionRegistry $devices,
        private PortalSession $sessions,
        private PortalAccountAccess $access,
        private PortalHomeProjection $homeProjection,
    ) {}

    public function csrf(): Response
    {
        return response()->noContent();
    }

    public function login(Request $request): JsonResponse
    {
        $connection = DB::connection();
        $queryTimeAtStart = $connection->totalQueryDuration();
        abort_if(Auth::guard('web')->check(), 409);
        $input = $request->validate([
            'username' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string', 'max:150'],
            'device_label' => ['sometimes', 'required', 'string', 'max:80'],
            'replace_device_id' => ['sometimes', 'required', 'integer', 'min:1'],
        ]);
        $username = $input['username'];
        $label = $input['device_label'] ?? 'Browser';
        $replace = $input['replace_device_id'] ?? null;
        $token = bin2hex(random_bytes(32));

        // A reserved local username always stays on the local path, including disabled accounts.
        $fixture = $this->developmentAccounts->find($username);
        if ($fixture !== null || DB::table('auth_identities')->where(['provider' => 'local', 'username' => $username])->exists()) {
            $provider = 'local';
            $identity = $fixture ?? $this->localIdentities->find($username);
            if ($identity === null || ! $this->localIdentities->verifiesPassword($identity, $input['password'])) {
                $this->devices->audit('dev_login_denied');
                abort(401, 'Login rejected.');
            }
            $userId = $identity->user_id;
            $state = 'completed';
            $queryTimeBeforeReservation = $connection->totalQueryDuration();
            $device = $this->devices->reserve($userId, $token, $label, $replace,
                [$identity->id, $identity->password_hash], portalFixture: $fixture !== null);
        } else {
            $provider = 'doran';
            $verified = $this->doran->verify($username, $input['password']);
            $status = $verified['status'] ?? null;
            if ($status === 'rejected') {
                return $this->doranFailure('doran_rejected', 401);
            }
            if ($status === 'unavailable') {
                return $this->doranFailure('doran_unavailable', 503);
            }
            if ($status !== 'verified' || ! DoranAccounts::validIdentifier($verified['subject'] ?? null)
                || ! DoranAccounts::validIdentifier($verified['username'] ?? null)) {
                return $this->doranFailure('doran_invalid_identity', 502);
            }
            try {
                $account = $this->doranAccounts->resolve(
                    $verified['subject'],
                    $verified['username'],
                    $verified['email'] ?? null,
                    DoranAccounts::validIdentifier($verified['name'] ?? null) ? $verified['name'] : null,
                );
                if ($account === null) {
                    return $this->doranFailure('doran_access_denied', 403);
                }
                $userId = $account['id'];
                $restriction = $this->access->restriction($userId);
                if ($restriction !== null) {
                    if ($restriction->status === 'suspended') {
                        $details = ['code' => 'account_suspended', 'reason' => $restriction->reason];
                        if ($restriction->resumes_at !== null) {
                            $details['resumes_at'] = CarbonImmutable::parse($restriction->resumes_at, 'UTC')
                                ->setTimezone('Asia/Jakarta')->toIso8601String();
                        }

                        return response()->json($details, 403);
                    }

                    return $this->doranFailure('doran_access_denied', 403);
                }
                $state = $account['state'];
                $queryTimeBeforeReservation = $connection->totalQueryDuration();
                $device = $this->devices->reserveDoran($userId, $account['identity_id'], $token, $label, $replace);
            } catch (PDOException $exception) {
                if (((int) ($exception->errorInfo[1] ?? 0) & 0xFF) !== 5) {
                    throw $exception;
                }

                return response()->json(['code' => 'doran_identity_busy'], 503);
            }
        }

        if ($device === null) {
            $this->devices->audit('slots_full', $userId, $provider);

            return response()->json(['code' => 'device_limit', 'devices' => $this->devices->devices($userId)], 409);
        }
        $queryTimeAfterReservation = $connection->totalQueryDuration();
        $this->sessions->open($request, User::query()->findOrFail($userId), $token, $provider, $state);
        $request->attributes->set('portal_login_db', [
            'portal_lookup_db' => $queryTimeBeforeReservation - $queryTimeAtStart,
            'portal_reservation_db' => $queryTimeAfterReservation - $queryTimeBeforeReservation,
            'portal_open_db' => $connection->totalQueryDuration() - $queryTimeAfterReservation,
        ]);

        return response()->json([
            'state' => $state,
            'device_id' => $device,
            'destination' => route($state === 'completed' ? 'portal.home' : 'portal.onboarding', absolute: false),
        ]);
    }

    public function session(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);

        return response()->json(['state' => $current['state'], 'role' => $current['role']]);
    }

    public function home(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        $target = $request->validate([
            'target_type' => ['sometimes', 'required', 'in:support_ticket,notification,conversation,design_request'],
            'target_id' => ['required_with:target_type', 'integer', 'min:1'],
        ]);
        if ($current['state'] !== 'completed' && isset($target['target_type'])) {
            return response()->json(['resume' => ['status' => 'onboarding_required']]);
        }
        abort_unless($current['state'] === 'completed', 403);

        return response()->json($this->homeProjection->forAccount($current, $target));
    }

    public function logout(Request $request): Response
    {
        $current = $this->sessions->current($request);
        $this->devices->revoke($current['user']->id, $current['device']);
        $this->sessions->forget($request);

        return response()->noContent();
    }

    private function doranFailure(string $reason, int $status): JsonResponse
    {
        $this->doranAccounts->audit($reason);

        return response()->json(['code' => $reason], $status);
    }
}
