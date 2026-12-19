<?php

namespace App\Services\Portal;

use App\Services\Design\DesignRequestAccess;
use App\Services\Notifications\PortalNotificationStore;
use App\Services\Production\ProductionAssignments;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AccountLifecycleChanges
{
    public function __construct(
        private PortalAccountAccess $access,
        private DeviceSessionRegistry $devices,
        private PortalNotificationStore $notifications,
        private DesignRequestAccess $design,
        private ProductionAssignments $production,
    ) {}

    public function suspend(int $account, int $actor, object $target, array $data): void
    {
        $resume = isset($data['end_date'])
            ? CarbonImmutable::createFromFormat('!Y-m-d', $data['end_date'], 'Asia/Jakarta')->setHour(8)->utc()
            : null;
        if ($resume !== null && $resume->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages(['end_date' => 'Choose a future suspension end.']);
        }
        $existing = $this->access->restriction($account);
        $resumesAt = $resume?->toDateTimeString();
        if ($existing !== null) {
            abort_unless($existing->status === 'suspended' && $existing->reason === $data['reason'] && $existing->resumes_at === $resumesAt, 409);

            return;
        }
        abort_unless($target->access_enabled, 409);
        DB::table('portal_account_restrictions')->insert([
            'user_id' => $account, 'status' => 'suspended', 'reason' => $data['reason'], 'resumes_at' => $resumesAt,
        ]);
        $this->devices->revokeAllCredentials($account);
        $this->access->auditAccess($account, $actor, 'active', 'suspended', $data['reason']);
    }

    public function resume(int $account, int $actor, object $target): void
    {
        abort_unless($target->access_enabled, 409);
        $existing = $this->access->restriction($account);
        if ($existing === null) {
            return;
        }
        abort_unless($existing->status === 'suspended', 409);
        $this->access->restrictions($account)->delete();
        $this->access->auditAccess($account, $actor, 'suspended', 'active');
    }

    public function resign(int $account, int $actor, object $target): void
    {
        abort_if($target->role === 'member', 403);
        if ($this->access->restriction($account)?->status === 'resigned') {
            return;
        }
        abort_unless($target->access_enabled && $this->endMembership($account, $target->role) === 1, 409);
        DB::table('portal_account_restrictions')->updateOrInsert(['user_id' => $account], ['status' => 'resigned', 'reason' => null, 'resumes_at' => null]);
        DB::table('user_roles')->where('user_id', $account)->update(['access_enabled' => false]);
        DB::table('onboarding_states')->where('user_id', $account)->increment('session_generation');
        $this->devices->revokeAllCredentials($account);
        $transition = $this->access->auditAdministration($account, $actor, 'resigned', [
            'previous_role' => $target->role, 'previous_department_id' => $target->department_id,
        ]);
        if (in_array($target->role, DesignRequestAccess::DESIGNER_ROLES, true)) {
            $this->notifyDesignReview($account, $transition);
        }
        if (in_array($target->role, ['creative_video', 'creative_video_analyst', 'content_creator'], true)) {
            $this->notifyProductionReview($account, $transition);
        }
    }

    public function reactivate(int $account, int $actor, object $target, string $actorRole, array $data): void
    {
        $role = $data['role'];
        $department = $this->department($data['department_code'], $role);
        abort_unless($role === 'member' || in_array($role, $this->access->assignableCreativeRoles($actorRole), true), 403);
        $this->assertSlotAvailable($role, $account);
        DB::table('users')->where('id', $account)->update(['department_id' => $department->id, 'updated_at' => now()]);
        DB::table('user_roles')->where('user_id', $account)->update(['role' => $role, 'access_enabled' => true]);
        if ($role !== 'member') {
            DB::table('creative_memberships')->insert(['user_id' => $account, 'role' => $role, 'started_at' => now()]);
        }
        $this->access->restrictions($account)->delete();
        $this->access->auditAdministration($account, $actor, 'reactivated', [
            'previous_role' => $target->role, 'role' => $role,
            'previous_department_id' => $target->department_id, 'department_id' => $department->id,
        ]);
    }

    public function transfer(int $account, int $actor, object $target, string $actorRole, array $data): void
    {
        $role = $data['role'] ?? 'member';
        $department = $this->department($data['department_code'], $role);
        if ((int) $target->department_id === (int) $department->id && $target->role === $role) {
            return;
        }
        if ($role !== 'member') {
            abort_unless(in_array($role, $this->access->assignableCreativeRoles($actorRole), true), 403);
            $this->assertSlotAvailable($role, $account);
            if ($target->role !== 'member') {
                abort_unless($this->endMembership($account, $target->role) === 1, 409);
            }
            DB::table('creative_memberships')->insert(['user_id' => $account, 'role' => $role, 'started_at' => now()]);
        } elseif ($target->role !== 'member') {
            abort_unless($this->endMembership($account, $target->role) === 1, 409);
        }
        $this->recordTransfer($account, $actor, $target->department_id, $target->role, $department->id, $role, $data['reason']);
    }

    public function transferOwn(int $user, array $data): void
    {
        $department = $this->department($data['department_code'], 'member');
        $previous = DB::table('users')->where('id', $user)->value('department_id');
        if ((int) $previous !== (int) $department->id) {
            $this->recordTransfer($user, $user, $previous, 'member', $department->id, 'member', null);
        }
    }

    private function department(string $code, string $role): object
    {
        $department = DB::table('departments')->where(['code' => $code, 'is_active' => true])->first(['id', 'code']);
        if ($department === null || ($department->code === 'creative') !== ($role !== 'member')) {
            throw ValidationException::withMessages(['department_code' => 'Select an active department compatible with the selected role.']);
        }

        return $department;
    }

    private function assertSlotAvailable(string $role, int $account): void
    {
        abort_if(in_array($role, CreativeRoleGroups::CREATIVE_LEADERS, true)
            && DB::table('user_roles')->where('role', $role)->where('user_id', '!=', $account)->exists(), 409);
    }

    private function recordTransfer(int $account, int $actor, int $fromDepartment, string $fromRole, int $toDepartment, string $toRole, ?string $reason): void
    {
        DB::table('users')->where('id', $account)->update(['department_id' => $toDepartment, 'updated_at' => now()]);
        DB::table('user_roles')->where('user_id', $account)->update(['role' => $toRole]);
        $ended = $toRole !== 'member' ? $this->access->activeHrdGrant($account)->update(['ended_at' => now()]) : 0;
        $transition = $this->access->auditAdministration($account, $actor, 'department_transferred', [
            'previous_department_id' => $fromDepartment, 'department_id' => $toDepartment,
            'previous_role' => $fromRole, 'role' => $toRole,
            'expired_assessment_hrd_grants' => $ended,
        ], $reason);
        if (in_array($fromRole, DesignRequestAccess::DESIGNER_ROLES, true) && ! in_array($toRole, DesignRequestAccess::DESIGNER_ROLES, true)) {
            $this->notifyDesignReview($account, $transition);
        }
        if ($fromRole !== $toRole && in_array($fromRole, ['creative_video', 'creative_video_analyst', 'content_creator'], true)) {
            $this->notifyProductionReview($account, $transition);
        }
    }

    private function endMembership(int $account, string $role): int
    {
        return DB::table('creative_memberships')->where(['user_id' => $account, 'role' => $role])
            ->whereNull('ended_at')->update(['ended_at' => now()]);
    }

    private function notifyDesignReview(int $account, int $transition): void
    {
        $managers = $this->reviewManagers($account);
        foreach ($this->design->openRequestsFor($account) as $design) {
            $this->notifications->designAssignmentReview($design, $transition, $managers);
        }
    }

    private function notifyProductionReview(int $account, int $transition): void
    {
        $managers = $this->reviewManagers($account);
        foreach ($this->production->openRequestsFor($account) as $production) {
            $this->notifications->productionAssignmentReview($production, $transition, $managers);
        }
    }

    private function reviewManagers(int $account): array
    {
        return $this->access->activeAccounts()->where('user_roles.role', 'manager')
            ->where('users.id', '<>', $account)->pluck('users.id')->all();
    }

    public function suspendManaged(PortalActor $current, int $account, Closure $validate): void
    {
        [$actor, $target] = $this->access->managedAccount($current, $account);
        $data = $validate();
        $this->suspend($account, $actor, $target, $data);
    }

    public function resumeManaged(PortalActor $current, int $account): void
    {
        [$actor, $target] = $this->access->managedAccount($current, $account);
        $this->resume($account, $actor, $target);
    }

    public function resignManaged(PortalActor $current, int $account): void
    {
        [$actor, $target] = $this->access->managedAccount($current, $account);
        $this->resign($account, $actor, $target);
    }

    public function reactivateManaged(PortalActor $current, int $account, Closure $validate): void
    {
        [$actor, $target, $actorRole] = $this->access->managedAccount($current, $account);
        abort_unless(! $target->access_enabled && $this->access->restriction($account)?->status === AccountAccessStatus::Resigned->value, 409);
        $data = $validate();
        $this->reactivate($account, $actor, $target, $actorRole, $data);
    }

    public function transferManaged(PortalActor $current, int $account, bool $creativePromotion, Closure $validate): void
    {
        [$actor, $target, $actorRole] = $this->access->managedAccount($current, $account, creativePromotion: $creativePromotion);
        abort_unless($target->access_enabled && $this->access->restriction($account) === null, 409);
        $data = $validate();
        $this->transfer($account, $actor, $target, $actorRole, $data);
    }

    public function transferAsMember(PortalActor $current, Closure $validate): void
    {
        abort_unless($current->state === PortalAccessState::Completed && $current->role === PortalRole::Member && $current->provider === 'doran', 403);
        $data = $validate();
        $this->transferOwn($current->user->id, $data);
    }

    public function assessmentHrd(PortalActor $current, int $account, Closure $validate): void
    {
        abort_unless($current->role === PortalRole::Admin && $current->provider === 'local', 403);
        [$actor, $target] = $this->access->managedAccount($current, $account);
        abort_unless($target->role === PortalRole::Member->value && $target->access_enabled && $this->access->restriction($account) === null, 409);
        $grant = $validate();
        $active = $this->access->activeHrdGrant($account);
        if ($active->exists() === $grant) {
            return;
        }
        if ($grant) {
            DB::table('user_permissions')->insert([
                'user_id' => $account, 'permission' => PortalAccountAccess::HRD_ASSESSMENT,
                'granted_by_user_id' => $actor, 'granted_at' => now(),
            ]);
        } else {
            $active->update(['ended_at' => now()]);
        }
        $this->access->auditAdministration($account, $actor, $grant ? 'permission_granted' : 'permission_revoked', [
            'permission' => PortalAccountAccess::HRD_ASSESSMENT,
        ]);
    }

    public function correctMemberName(PortalActor $current, int $account, Closure $validate): void
    {
        abort_unless($current->role === PortalRole::Admin && $current->provider === 'local', 403);
        [$actor, $target] = $this->access->managedAccount($current, $account);
        abort_unless($target->role === PortalRole::Member->value && $target->access_enabled && $this->access->restriction($account) === null, 409);
        $data = $validate();
        $previous = DB::table('users')->where('id', $account)->value('name');
        if ($previous === $data['name']) {
            return;
        }
        DB::table('users')->where('id', $account)->update(['name' => $data['name'], 'updated_at' => now()]);
        $this->access->auditAdministration($account, $actor, 'member_name_corrected', [
            'name' => ['before' => $previous, 'after' => $data['name']],
        ], $data['reason']);
    }

    public function revokeSessions(PortalActor $current, int $account, Closure $validate): void
    {
        abort_unless($current->role === PortalRole::Admin && $current->provider === 'local', 403);
        [$actor] = $this->access->managedAccount($current, $account);
        $data = $validate();
        $revoked = $this->devices->revokeAllCredentials($account);
        if ($revoked['devices_revoked'] > 0 || $revoked['tokens_revoked'] > 0) {
            $this->access->auditAdministration($account, $actor, 'sessions_revoked', $revoked, $data['reason']);
        }
    }
}
