<?php

namespace App\Services\Fixtures;

use App\Services\Portal\DeviceSessionRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class PortalPrincipal
{
    public const DORAN_ROLES = ['member', 'creative_designer', 'creative_video', 'content_creator', 'creative_video_analyst'];

    public function __construct(private DeviceSessionRegistry $devices) {}

    public function resolve(Request $request): array
    {
        // A candidate marker selects the onboarding flow, never a fallback to a local Admin.
        if ($request->session()->exists('doran_fixture_candidate_id')) {
            $id = $request->session()->get('doran_fixture_candidate_id');
            $generation = $request->session()->get('doran_fixture_generation');
            abort_unless(is_int($id) && is_int($generation), 401);
            $role = DB::table('user_roles')->join('onboarding_states', 'onboarding_states.user_id', '=', 'user_roles.user_id')
                ->where('user_roles.user_id', $id)->where('access_enabled', true)->where('status', 'completed')
                ->where('session_generation', $generation)->whereIn('role', self::DORAN_ROLES)
                ->whereExists(DB::table('auth_identities')->whereColumn('auth_identities.user_id', 'user_roles.user_id')->where('provider', 'doran'))
                ->value('role');
            abort_if($role === null, 401);

            return [$id, $role, 'doran'];
        }

        $id = Auth::guard('web')->id();
        $token = $request->session()->get('portal_device_token');
        abort_unless(is_int($id) && is_string($token) && $this->devices->touch($id, $token) !== null, 401);
        $role = $this->devices->role($id);
        abort_if($role === null, 403);

        return [$id, $role, 'local'];
    }
}
