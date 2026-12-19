<?php

namespace App\Http\Controllers\Development\Admin;

use App\Models\User;
use App\Services\Development\AdminIdentity;
use App\Services\Portal\DeviceSessionRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdminController
{
    private const TOKEN = 'development_admin_device_token';

    public function __construct(private DeviceSessionRegistry $devices) {}

    public function csrf(): Response
    {
        return response()->noContent();
    }

    public function login(Request $request, AdminIdentity $identities): JsonResponse
    {
        abort_if(Auth::guard('web')->check(), 409);
        $input = $request->validate([
            'username' => ['required', 'string', 'regex:'.AdminIdentity::USERNAME_PATTERN],
            'password' => ['required', 'string', 'max:72'],
            'device_label' => ['sometimes', 'required', 'string', 'max:80'],
            'replace_device_id' => ['sometimes', 'required', 'integer', 'min:1'],
        ]);
        $identity = $identities->find($input['username']);
        $valid = $identity !== null && $identities->verifiesPassword($identity, $input['password']);

        $user = $valid ? User::query()->find($identity->user_id) : null;
        if ($user === null || $this->devices->role($user->id) !== 'admin') {
            $this->devices->audit('dev_login_denied', $user?->id);
            abort(401, 'Login rejected.');
        }

        $token = bin2hex(random_bytes(32));
        $device = $this->devices->reserve(
            $user->id,
            $token,
            $input['device_label'] ?? 'Development browser',
            $input['replace_device_id'] ?? null,
            [$identity->id, $identity->password_hash],
        );
        if ($device === null) {
            $this->devices->audit('dev_slots_full', $user->id);

            return response()->json(['code' => 'device_limit', 'devices' => $this->devices->devices($user->id)], 409);
        }
        Auth::guard('web')->login($user);
        $request->session()->put(self::TOKEN, $token);

        return response()->json(['role' => 'admin', 'home' => route('dev.admin.home', absolute: false), 'device_id' => $device]);
    }

    public function home(Request $request): JsonResponse
    {
        [$user] = $this->current($request);

        return response()->json([
            'name' => $user->name,
            'role' => 'admin',
            'environment' => 'development',
            'actions' => [
                'logout' => ['method' => 'POST', 'path' => route('dev.admin.logout', absolute: false)],
                'logout_all' => ['method' => 'POST', 'path' => route('dev.admin.logout-all', absolute: false)],
            ],
        ]);
    }

    public function profile(Request $request): JsonResponse
    {
        [$user] = $this->current($request);

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'role' => 'admin',
        ])->header('Cache-Control', 'private, no-store');
    }

    public function updateProfile(Request $request): JsonResponse
    {
        [$user] = $this->current($request);
        if (array_diff_key($request->all(), ['name' => true]) !== []) {
            throw ValidationException::withMessages(['profile' => 'Send only editable profile fields.']);
        }
        $input = $request->validate(['name' => ['required', 'string', 'max:150']]);
        DB::transaction(function () use ($user, $input) {
            DB::table('users')->where('id', $user->id)->update($input + ['updated_at' => now()]);
            $this->devices->audit('dev_profile_updated', $user->id);
        });

        return response()->json(['id' => $user->id, 'name' => $input['name'], 'role' => 'admin'])
            ->header('Cache-Control', 'private, no-store');
    }

    public function history(Request $request): JsonResponse
    {
        [$user] = $this->current($request);

        $events = DB::table('auth_audit_events')->where('user_id', $user->id)
            ->orderByDesc('id')->limit(100)->get(['reason_code', 'created_at']);

        return response()->json(['events' => $events])->header('Cache-Control', 'private, no-store');
    }

    public function changePassword(Request $request, AdminIdentity $identities): Response
    {
        [$user, $device] = $this->current($request);
        if (array_diff_key($request->all(), ['current_password' => true, 'new_password' => true]) !== []) {
            throw ValidationException::withMessages(['password' => 'Send only password fields.']);
        }
        $input = $request->validate(['current_password' => ['required', 'string'], 'new_password' => ['required', 'string']]);
        foreach ($input as $value) {
            if (strlen($value) > 72 || str_contains($value, "\0")) {
                throw ValidationException::withMessages(['password' => 'Invalid password.']);
            }
        }
        if (strlen($input['new_password']) < 12) {
            throw ValidationException::withMessages(['new_password' => 'Password must have 12-72 bytes.']);
        }
        $identities->changePassword($user->id, $device, $input['current_password'], $input['new_password']);
        $this->forget($request);

        return response()->noContent();
    }

    public function deviceIndex(Request $request): JsonResponse
    {
        [$user, $device] = $this->current($request);

        return response()->json(['current_device_id' => $device, 'devices' => $this->devices->devices($user->id)]);
    }

    public function deviceRevoke(Request $request, int $device): Response
    {
        [$user, $current] = $this->current($request);
        abort_if($device === $current, 409);
        DB::transaction(function () use ($user, $device) {
            abort_unless($this->devices->revoke($user->id, $device) === 1, 404);
            $this->devices->audit('dev_device_revoked', $user->id);
        });

        return response()->noContent();
    }

    private function current(Request $request): array
    {
        [$user, $token] = $this->principal($request);
        $device = $this->devices->touch($user->id, $token);
        if ($device === null) {
            $this->forget($request);
            abort(401);
        }
        if ($this->devices->role($user->id) !== 'admin') {
            $this->devices->revoke($user->id, $device);
            $this->forget($request);
            abort(403);
        }

        return [$user, $device];
    }

    public function logout(Request $request): Response
    {
        [$user, $token] = $this->principal($request);
        $device = $this->devices->touch($user->id, $token);
        if ($device !== null) {
            $this->devices->revoke($user->id, $device);
        }
        $this->forget($request);

        return response()->noContent();
    }

    public function logoutAll(Request $request): Response
    {
        [$user, $token] = $this->principal($request);
        $request->validate(['confirm' => ['required', 'accepted']]);
        DB::transaction(function () use ($user, $token) {
            abort_if($this->devices->touch($user->id, $token) === null, 401);
            abort_unless($this->devices->role($user->id) === 'admin', 403);
            $this->devices->revoke($user->id);
            $this->devices->audit('dev_logout_all', $user->id);
        }, 3);
        $this->forget($request);

        return response()->noContent();
    }

    private function forget(Request $request): void
    {
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private function principal(Request $request): array
    {
        $user = Auth::guard('web')->user();
        $token = $request->session()->get(self::TOKEN);
        abort_unless($user instanceof User && is_string($token), 401);

        return [$user, $token];
    }
}
