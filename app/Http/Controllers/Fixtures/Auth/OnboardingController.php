<?php

namespace App\Http\Controllers\Fixtures\Auth;

use App\Services\Portal\DeviceSessionRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class OnboardingController
{
    private const CREATIVE_ROLES = ['creative_designer', 'creative_video', 'content_creator', 'creative_video_analyst'];

    public function __construct(private DeviceSessionRegistry $devices) {}

    public function status(Request $request): JsonResponse
    {
        return response()->json(['state' => $this->state($this->candidate($request))]);
    }

    public function logout(Request $request): Response
    {
        $request->session()->forget(['doran_fixture_candidate_id', 'doran_fixture_generation']);
        $request->session()->regenerate(true);

        return response()->noContent();
    }

    public function submit(Request $request): JsonResponse
    {
        $id = $this->candidate($request);
        $state = DB::transaction(function () use ($request, $id): string {
            // Acquire the SQLite writer lock before checking state to serialize repeat submits.
            DB::table('users')->where('id', $id)->update(['id' => $id]);
            $this->candidate($request);
            $state = $this->state($id);
            if ($state !== 'incomplete') {
                return $state;
            }
            $input = $request->validate([
                'name' => ['required', 'string', 'max:150'],
                'department_code' => ['required', Rule::in(['creative', 'fixture-general']), 'exists:departments,code'],
                'whatsapp_number' => ['required', 'string', 'regex:/^\+120255501[0-9]{2}$/D'],
            ]);
            $department = DB::table('departments')->where('code', $input['department_code'])->value('id');
            DB::table('users')->where('id', $id)->update([
                'name' => $input['name'], 'department_id' => $department, 'whatsapp_number' => $input['whatsapp_number'], 'updated_at' => now(),
            ]);
            $state = $input['department_code'] === 'creative' ? 'pending' : 'completed';
            DB::table('onboarding_states')->insert([
                'user_id' => $id, 'status' => $state, 'submitted_at' => now(), 'completed_at' => $state === 'completed' ? now() : null,
            ]);
            if ($state === 'completed') {
                DB::table('user_roles')->insert(['user_id' => $id, 'role' => 'member', 'access_enabled' => true]);
            } else {
                DB::table('creative_approval_requests')->insert(['user_id' => $id, 'status' => 'pending']);
            }

            return $state;
        }, attempts: 3);

        return response()->json(['state' => $state]);
    }

    public function decision(Request $request, int $candidate): JsonResponse|Response
    {
        return DB::transaction(function () use ($request, $candidate): JsonResponse|Response {
            $reviewer = $this->reviewer($request);
            $approval = DB::table('creative_approval_requests')->where('user_id', $candidate);
            abort_if($approval->doesntExist(), 404);
            abort_unless($this->state($candidate) === 'pending' && $approval->value('status') === 'pending', 409);
            $decision = $request->validate(['decision' => ['sometimes', 'required', Rule::in(['approved', 'rejected'])]])['decision'] ?? 'approved';
            if ($decision === 'rejected') {
                $request->validate(['role' => 'prohibited']);
                $identity = DB::table('auth_identities')->where('user_id', $candidate);
                abort_unless($identity->count() === 1 && $identity->value('provider') === 'doran'
                    && DB::table('user_roles')->where('user_id', $candidate)->doesntExist(), 409);
                DB::table('auth_audit_events')->where('user_id', $candidate)->delete();
                $identity->delete();
                DB::table('users')->where('id', $candidate)->delete();

                return response()->noContent();
            }
            $role = $request->validate(['role' => ['required', Rule::in(self::CREATIVE_ROLES)]])['role'];
            DB::table('user_roles')->insert(['user_id' => $candidate, 'role' => $role, 'access_enabled' => true]);
            DB::table('creative_memberships')->insert(['user_id' => $candidate, 'role' => $role, 'started_at' => now()]);
            $approval->update(['status' => 'approved', 'reviewer_id' => $reviewer, 'role' => $role, 'decided_at' => now()]);
            DB::table('onboarding_states')->where('user_id', $candidate)->update(['status' => 'completed', 'completed_at' => now()]);

            return response()->json(['state' => 'completed']);
        }, attempts: 3);
    }

    public function lifecycle(Request $request, int $candidate, string $action): Response
    {
        DB::transaction(function () use ($request, $candidate, $action): void {
            $this->reviewer($request);
            $state = DB::table('onboarding_states')->where('user_id', $candidate);
            $role = DB::table('user_roles')->where('user_id', $candidate)->whereIn('role', self::CREATIVE_ROLES);
            $membership = DB::table('creative_memberships')->where('user_id', $candidate)->whereNull('ended_at');
            $current = $role->first();
            abort_unless($current !== null && $state->value('status') === 'completed', 404);

            if ($action === 'resign') {
                abort_unless((bool) $current->access_enabled && $membership->update(['ended_at' => now()]) === 1, 409);
                $role->update(['access_enabled' => false]);
                $state->increment('session_generation');
                $this->devices->revoke($candidate);

                return;
            }

            abort_if((bool) $current->access_enabled || $membership->exists(), 409);
            $nextRole = $request->validate(['role' => ['required', Rule::in(self::CREATIVE_ROLES)]])['role'];
            $role->update(['role' => $nextRole, 'access_enabled' => true]);
            DB::table('creative_memberships')->insert(['user_id' => $candidate, 'role' => $nextRole, 'started_at' => now()]);
        }, attempts: 3);

        return response()->noContent();
    }

    private function reviewer(Request $request): int
    {
        $id = Auth::guard('web')->id();
        $token = $request->session()->get('portal_device_token');
        // Touch locks the writer before any decision or role is read in this transaction.
        abort_unless(is_int($id) && is_string($token) && $this->devices->touch($id, $token) !== null, 401);
        abort_unless($this->devices->role($id) === 'admin', 403);

        return $id;
    }

    private function candidate(Request $request): int
    {
        $id = $request->session()->get('doran_fixture_candidate_id');
        abort_unless(is_int($id) && DB::table('auth_identities')->where('user_id', $id)->where('provider', 'doran')->exists(), 401);
        $generation = (int) (DB::table('onboarding_states')->where('user_id', $id)->value('session_generation') ?? 0);
        abort_unless($request->session()->get('doran_fixture_generation') === $generation, 401);

        return $id;
    }

    private function state(int $id): string
    {
        return DB::table('onboarding_states')->where('user_id', $id)->value('status') ?? 'incomplete';
    }
}
