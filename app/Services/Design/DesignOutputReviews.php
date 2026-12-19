<?php

namespace App\Services\Design;

use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

final class DesignOutputReviews
{
    public function __construct(private DesignRequestAccess $access, private DesignTimer $timer, private PortalNotificationStore $notifications, private DesignPlanning $planning) {}

    public function reviewBySupervisor(int $design, object $task, int $reviewer, array $input): array
    {
        $version = (int) $input['version'];
        $reason = $input['reason'] ?? null;
        $key = ['design_request_id' => $design, 'version' => $version];
        abort_if(DB::table('design_outputs')->where($key)->lockForUpdate()->value('version') === null, 404);
        $existing = DB::table('design_output_reviews')->where($key)->lockForUpdate()->first();
        if ($existing !== null) {
            abort_unless($existing->reviewer_id === $reviewer && $existing->decision === $input['decision'] && $existing->reason === $reason, 409);

            return [$task, $version];
        }
        $latest = DB::table('design_outputs')->where('design_request_id', $design)->orderByDesc('version')->lockForUpdate()->value('version');
        abort_unless($task->status === 'spv_review' && $latest === $version, 409);
        $at = now();
        DB::table('design_output_reviews')->insert($key + [
            'reviewer_id' => $reviewer, 'decision' => $input['decision'], 'reason' => $reason, 'reviewed_at' => $at,
        ]);
        if ($input['decision'] === 'approve') {
            $changes = ['status' => 'orderer_review'];
            if ($task->first_delivered_at === null) {
                $changes += ['first_delivered_at' => $at, 'first_delivered_version' => $version];
            }
            $revision = $this->timer->lockActiveMinorRevision($design);
            if ($revision !== null) {
                DB::table('design_revision_work')->where('id', $revision->id)->update(['resolved_output_version' => $version]);
            }
            $this->notifications->designEvent($design, $version, PortalNotificationStore::DESIGN_OUTPUT_READY, $task->user_id);
        } else {
            $changes = ['status' => 'spv_revision'];
            $this->pauseForRevision($task->designer_id, $design);
        }
        DB::table('design_requests')->where('id', $design)->update($changes);

        return [$this->access->task($design), $version];
    }

    public function reviewByOrderer(int $design, object $task, int $reviewer, array $input): array
    {
        $version = (int) $input['version'];
        $key = ['design_request_id' => $design, 'version' => $version];
        $approved = DB::table('design_output_reviews')->where($key)->where('decision', 'approve')->lockForUpdate()->first();
        abort_if($approved === null, 404);
        $decision = $input['decision'];
        $kind = $input['revision_kind'] ?? null;
        $reason = $input['reason'] ?? null;
        $reviews = DB::table('design_orderer_reviews')->where('design_request_id', $design);
        $existing = (clone $reviews)->where('version', $version)->lockForUpdate()->first();
        if ($existing !== null) {
            abort_unless($existing->reviewer_id === $reviewer && $existing->decision === $decision
                && $existing->revision_kind === $kind && $existing->reason === $reason, 409);

            return [$task, $version];
        }
        $latest = DB::table('design_outputs')->where('design_request_id', $design)->orderByDesc('version')->lockForUpdate()->value('version');
        abort_unless($task->status === 'orderer_review' && $version === $latest, 409);
        $at = CarbonImmutable::now('UTC');
        abort_if($at->greaterThanOrEqualTo($this->ordererDeadline($approved->reviewed_at)), 409, 'The orderer review window has expired.');

        $outcome = 'approved';
        $status = 'handoff';
        if ($decision === 'revise') {
            $minorUsed = (clone $reviews)->where('outcome', 'minor_in_quota')->lockForUpdate()->get(['version'])->count();
            $outcome = match (true) {
                $kind === 'major' => 'major_scope',
                $minorUsed < $task->revision_limit => 'minor_in_quota',
                default => 'minor_over_quota',
            };
            $status = $outcome === 'minor_in_quota' ? 'minor_estimate' : 'replacement';
        }
        DB::table('design_orderer_reviews')->insert($key + [
            'reviewer_id' => $reviewer, 'decision' => $decision, 'revision_kind' => $kind,
            'reason' => $reason, 'outcome' => $outcome, 'reviewed_at' => $at,
        ]);
        DB::table('design_requests')->where('id', $design)->update(['status' => $status]);
        $this->notifications->designEvent($design, $version, PortalNotificationStore::DESIGN_OUTPUT_DECIDED, $task->designer_id);

        return [$this->access->task($design, lock: true), $version];
    }

    public function ordererDeadline(string $approvedAt): CarbonImmutable
    {
        return CarbonImmutable::parse($approvedAt, 'UTC')->addHours(24);
    }

    private function pauseForRevision(int $designer, int $design): void
    {
        $active = DB::table('design_work_sessions')->where('active_designer_id', $designer)
            ->whereIn('kind', ['production', 'orderer_revision'])->lockForUpdate()->first();
        if ($active !== null) {
            $this->timer->stop($active->id, 'paused_for_revision', $design);
            DB::table('design_requests')->where('id', $active->design_request_id)->update(['status' => 'paused']);
        }
    }

    public function supervisorDecision(PortalActor $current, int $design, Closure $validate): array
    {
        abort_unless($current->state === PortalAccessState::Completed && $current->role === PortalRole::Spv, 403);
        $task = $this->access->task($design, lock: true);
        $reviewer = $current->user->id;
        $input = $validate();

        return $this->reviewBySupervisor($design, $task, $reviewer, $input);
    }

    public function ordererDecision(PortalActor $current, int $design, Closure $validate): array
    {
        abort_unless($current->state === PortalAccessState::Completed, 403);
        $task = $this->access->task($design, lock: true);
        $reviewer = $current->user->id;
        abort_unless($task->user_id === $reviewer, 404);
        $input = $validate();

        return $this->reviewByOrderer($design, $task, $reviewer, $input);
    }

    public function reserveMinorRevision(PortalActor $current, int $design, Closure $validate): array
    {
        $this->planning->lockDesigner($current->user->id);
        $task = $this->access->lockAssignedTask($current, $design);
        $input = $validate();
        $version = (int) $input['version'];
        $minutes = (int) $input['minutes'];
        $canSplit = (bool) $input['can_split'];
        $key = ['design_request_id' => $design, 'version' => $version];
        $existing = DB::table('design_revision_work')->where($key)->lockForUpdate()->first();
        if ($existing !== null) {
            abort_unless($existing->estimated_by === $task->designer_id && $existing->estimated_minutes === $minutes
                && (bool) $existing->can_split === $canSplit, 409);

            return [$existing, false];
        }
        $latest = DB::table('design_orderer_reviews')->where('design_request_id', $design)->orderByDesc('version')->lockForUpdate()->first();
        abort_unless($task->status === DesignRequestStatus::MinorEstimate->value && $latest?->version === $version && $latest->outcome === 'minor_in_quota', 409);
        $slots = $this->planning->revisionSlots($task->designer_id, $minutes, $canSplit);
        abort_if($slots === [], 409, 'The revision does not fit without displacing reserved capacity.');
        $revision = DB::table('design_revision_work')->insertGetId($key + [
            'estimated_by' => $task->designer_id, 'estimated_minutes' => $minutes, 'can_split' => $canSplit,
            'ready_at' => now(), 'planned_start_date' => array_key_first($slots), 'estimated_date' => array_key_last($slots),
        ]);
        $allocations = [];
        foreach ($slots as $date => $duration) {
            $allocations[] = ['revision_id' => $revision, 'work_date' => $date, 'minutes' => $duration];
        }
        DB::table('design_revision_allocations')->insert($allocations);
        DB::table('design_requests')->where('id', $design)->update(['status' => DesignRequestStatus::MinorQueued->value]);

        return [DB::table('design_revision_work')->find($revision), true];
    }
}
