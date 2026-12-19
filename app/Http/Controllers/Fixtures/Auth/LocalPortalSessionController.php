<?php

namespace App\Http\Controllers\Fixtures\Auth;

use App\Models\User;
use App\Services\Portal\DeviceSessionRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class LocalPortalSessionController
{
    public function __construct(private DeviceSessionRegistry $devices) {}

    public function login(Request $request): JsonResponse
    {
        abort_if(Auth::guard('web')->check(), 409);
        $input = $request->validate([
            'username' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string', 'max:72'],
            'device_label' => ['sometimes', 'required', 'string', 'max:80'],
            'replace_device_id' => ['sometimes', 'required', 'integer', 'min:1'],
        ]);
        $identities = DB::table('auth_identities')->where('provider', 'local')
            ->where('username', $input['username'])->limit(2)->get();
        $identity = $identities->count() === 1 ? $identities->first() : null;

        if ($identity === null || strlen($input['password']) > 72 || ! Hash::check($input['password'], $identity->password_hash)) {
            $this->devices->audit('invalid_credentials');
            abort(401, 'Login rejected.');
        }

        $user = User::query()->findOrFail($identity->user_id);
        if ($this->devices->role($user->id) !== 'admin') {
            $this->devices->audit('access_denied', $user->id);
            abort(401, 'Login rejected.');
        }

        $token = bin2hex(random_bytes(32));
        $device = $this->devices->reserve($user->id, $token, $input['device_label'] ?? 'Browser', $input['replace_device_id'] ?? null, [$identity->id, $identity->password_hash]);
        if ($device === null) {
            $this->devices->audit('slots_full', $user->id);

            return response()->json(['code' => 'device_limit', 'devices' => $this->devices->devices($user->id)], 409);
        }

        Auth::guard('web')->login($user);
        $request->session()->put('portal_device_token', $token);

        return response()->json(['id' => $user->id, 'name' => $user->name, 'role' => 'admin', 'device_id' => $device]);
    }

    public function me(Request $request): JsonResponse
    {
        [$user, $device, $role] = $this->current($request);

        return response()->json(['id' => $user->id, 'name' => $user->name, 'role' => $role, 'device_id' => $device]);
    }

    public function admin(Request $request): JsonResponse
    {
        [, , $role] = $this->current($request);
        abort_unless($role === 'admin', 403);

        return response()->json(['role' => $role]);
    }

    public function index(Request $request): JsonResponse
    {
        [$user, $device] = $this->current($request);

        return response()->json(['current_device_id' => $device, 'devices' => $this->devices->devices($user->id)]);
    }

    public function revoke(Request $request, int $device): Response
    {
        [$user, $current] = $this->current($request);
        abort_if($device === $current, 409);
        abort_unless($this->devices->revoke($user->id, $device) === 1, 404);

        return response()->noContent();
    }

    public function logout(Request $request): Response
    {
        [$user, $device] = $this->current($request);
        $this->devices->revoke($user->id, $device);
        $this->forget($request);

        return response()->noContent();
    }

    public function logoutAll(Request $request): Response
    {
        [$user] = $this->current($request);
        $request->validate(['confirm' => 'accepted']);
        $this->devices->revoke($user->id);
        $this->forget($request);

        return response()->noContent();
    }

    private function current(Request $request): array
    {
        $user = Auth::guard('web')->user();
        $token = $request->session()->get('portal_device_token');
        abort_unless($user !== null && is_string($token), 401);
        $device = $this->devices->touch($user->id, $token);
        if ($device === null) {
            $this->forget($request);
            abort(401);
        }

        $role = $this->devices->role($user->id);
        if ($role === null) {
            $this->devices->revoke($user->id);
            $this->forget($request);
            abort(403);
        }

        return [$user, $device, $role];
    }

    private function forget(Request $request): void
    {
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
