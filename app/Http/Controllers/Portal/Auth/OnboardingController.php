<?php

namespace App\Http\Controllers\Portal\Auth;

use App\Services\Development\DevelopmentProfile;
use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\DeviceSessionRegistry;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalNameCorrection;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class OnboardingController
{
    public function __construct(
        private PortalSession $sessions,
        private DeviceSessionRegistry $devices,
        private PortalAccountAccess $access,
        private PortalNotificationStore $notifications,
        private PortalNameCorrection $names,
    ) {}

    public function status(Request $request): JsonResponse
    {
        if ($this->sessions->hasRejectedOnboarding($request)) {
            return response()->json(['state' => 'rejected']);
        }
        $current = $this->sessions->current($request);
        abort_unless($current['provider'] === 'doran', 403);

        return response()->json(match ($current['state']) {
            'onboarding_required' => [
                'state' => 'onboarding_required', 'name' => $current['user']->name,
                'departments' => DB::table('departments')->where('is_active', true)->orderBy('name')->get(['code', 'name']),
            ],
            'pending' => ['state' => 'pending', 'next_action' => 'contact_leader'],
            'completed' => ['state' => 'completed', 'destination' => route('portal.home', absolute: false)],
        });
    }

    public function submit(Request $request): JsonResponse
    {
        $state = $this->sessions->transaction($request, function (array $current) use ($request): string {
            abort_unless($current['provider'] === 'doran', 403);
            $user = $current['user'];
            $data = $request->validate([
                'name' => ['required', 'string', 'max:150'],
                'department_code' => ['required', 'string', 'max:50'],
                'whatsapp_number' => ['required', 'string', 'regex:/^\+[1-9][0-9]{6,14}$/D'],
            ]);
            $department = DB::table('departments')->where('code', $data['department_code'])->first(['id', 'is_active']);
            if ($current['state'] !== 'onboarding_required') {
                abort_unless($department?->id === $user->department_id && $data['name'] === $user->name
                    && $data['whatsapp_number'] === $user->whatsapp_number, 409);

                return $current['state'];
            }
            if ($department === null || ! $department->is_active) {
                throw ValidationException::withMessages(['department_code' => 'Select an active department.']);
            }
            if ($user->name !== null && ! $this->names->matchesFormatting($user->name, $data['name'])) {
                throw ValidationException::withMessages(['name' => 'The name must match the supplied reference.']);
            }
            DB::table('users')->where('id', $user->id)->update([
                'name' => $data['name'], 'department_id' => $department->id,
                'whatsapp_number' => $data['whatsapp_number'], 'updated_at' => now(),
            ]);
            $creative = $data['department_code'] === 'creative';
            $state = $creative ? 'pending' : 'completed';
            DB::table('onboarding_states')->insert([
                'user_id' => $user->id, 'status' => $state, 'submitted_at' => now(), 'completed_at' => $creative ? null : now(),
            ]);
            if ($creative) {
                DB::table('creative_approval_requests')->insert(['user_id' => $user->id, 'status' => 'pending']);
                $this->notifications->applicationSubmitted($user->id);
            } else {
                DB::table('user_roles')->insert(['user_id' => $user->id, 'role' => 'member', 'access_enabled' => true]);
            }
            $this->devices->audit($creative ? 'creative_requested' : 'onboarding_completed', $user->id, 'doran');

            return $state;
        });

        return response()->json(['state' => $state]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->reviewer($this->sessions->current($request));

        return response()->json($this->applications()->orderBy('onboarding_states.submitted_at')->orderBy('users.id')
            ->paginate(25, ['users.id as user_id', 'users.name', 'onboarding_states.submitted_at', 'departments.code as department_code']));
    }

    public function show(Request $request, int $candidate): JsonResponse
    {
        $reviewer = $this->reviewer($this->sessions->current($request));
        $application = $this->applications()->where('users.id', $candidate)->first([
            'users.id as user_id', 'users.name', 'users.whatsapp_number', 'onboarding_states.submitted_at', 'departments.code as department_code',
        ]);
        abort_if($application === null, 404);
        $occupied = DB::table('user_roles')->whereIn('role', CreativeRoleGroups::CREATIVE_LEADERS)->pluck('role')->all();
        $choices = array_map(fn (string $role) => ['role' => $role, 'available' => ! in_array($role, $occupied, true)], $this->access->assignableCreativeRoles($reviewer['role']));

        return response()->json(['application' => $application, 'roles' => $choices]);
    }

    public function decision(Request $request, int $candidate): JsonResponse|Response
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $candidate): JsonResponse|Response {
            $reviewer = $this->reviewer($current);
            $approval = DB::table('creative_approval_requests')->where('user_id', $candidate);
            abort_if($reviewer['user']->id === $candidate || $approval->doesntExist(), 404);
            abort_unless($approval->value('status') === 'pending', 409);
            abort_unless($this->applications()->where('users.id', $candidate)->exists(), 404);
            $data = $request->validate([
                'decision' => ['required', Rule::in(['approved', 'rejected'])],
                'role' => ['required_if:decision,approved', 'prohibited_if:decision,rejected', Rule::in([...CreativeRoleGroups::CREATIVE_AGENTS, ...CreativeRoleGroups::CREATIVE_LEADERS])],
            ]);
            if ($data['decision'] === 'rejected') {
                $this->rejectFirstApplication($candidate);

                return response()->noContent();
            }
            $role = $data['role'];
            abort_unless(in_array($role, $this->access->assignableCreativeRoles($reviewer['role']), true), 403);
            abort_if(in_array($role, CreativeRoleGroups::CREATIVE_LEADERS, true) && DB::table('user_roles')->where('role', $role)->exists(), 409);
            DB::table('user_roles')->insert(['user_id' => $candidate, 'role' => $role, 'access_enabled' => true]);
            DB::table('creative_memberships')->insert(['user_id' => $candidate, 'role' => $role, 'started_at' => now()]);
            $approval->update(['status' => 'approved', 'reviewer_id' => $reviewer['user']->id, 'role' => $role, 'decided_at' => now()]);
            DB::table('onboarding_states')->where('user_id', $candidate)->update(['status' => 'completed', 'completed_at' => now()]);
            $this->devices->audit('creative_approved', $candidate, 'doran');
            $this->notifications->applicationApproved($candidate);

            return response()->json(['state' => 'completed', 'role' => $role]);
        });
    }

    private function reviewer(array $current): array
    {
        abort_unless($current['state'] === 'completed' && in_array($current['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true), 403);

        return $current;
    }

    private function applications(): Builder
    {
        return $this->access->pendingCreativeApplications(DevelopmentProfile::mysqlPortalLoginEnabled());
    }

    private function rejectFirstApplication(int $candidate): void
    {
        $identities = DB::table('auth_identities')->where('user_id', $candidate);
        abort_unless($identities->count() === 1 && DB::table('user_roles')->where('user_id', $candidate)->doesntExist()
            && DB::table('creative_memberships')->where('user_id', $candidate)->doesntExist(), 409);
        $registry = DB::table('account_device_sessions')->where('user_id', $candidate);
        $outcomes = DB::table('portal_onboarding_rejections');
        $outcomes->where('expires_at', '<=', now())->delete();
        $expires = now()->addMinutes((int) config('session.lifetime'));
        $hashes = (clone $registry)->whereNotNull('slot')->where('provider', 'doran')->pluck('token_hash');
        $outcomes->insert($hashes->map(fn (string $hash) => ['token_hash' => $hash, 'expires_at' => $expires])->all());
        $registry->delete();
        DB::table('auth_audit_events')->where('user_id', $candidate)->delete();
        $identities->delete();
        DB::table('users')->where('id', $candidate)->delete();
    }
}
