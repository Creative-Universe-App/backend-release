<?php

namespace App\Services\Design;

use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalActor;
use Closure;
use Illuminate\Support\Facades\DB;

final class ChangeDesignTarget
{
    public function __construct(
        private DesignRequestAccess $access,
        private DesignPlanning $planning,
        private DesignBriefs $briefs,
    ) {}

    public function update(PortalActor $current, int $design, Closure $validate): object
    {
        $owner = $this->access->owner($current);
        $row = $this->access->find($design, lock: true);
        abort_unless($row->user_id === $owner, 404);
        abort_unless($row->status === DesignRequestStatus::Pending->value && $row->mode === 'manual', 409);
        $date = $validate();
        $plan = $this->planning->estimate($row->designer_id, $row->category_code, $design);
        DB::table('design_requests')->where('id', $design)->update(['requested_date' => $date, 'target_date' => $this->briefs->target($plan, $date)]);

        return $this->access->find($design);
    }

    public function request(PortalActor $current, int $design, Closure $validate): array
    {
        $owner = $this->access->owner($current);
        $task = $this->access->find($design, lock: true);
        abort_unless($task->user_id === $owner, 404);
        $input = $validate();
        $changes = DB::table('design_target_changes')->where('design_request_id', $design);
        $key = strtolower($input['key']);
        $existing = (clone $changes)->where('action_key', $key)->first();
        if ($existing !== null) {
            abort_unless($existing->requested_date === $input['requested_date'] && $existing->reason === $input['reason'], 409);

            return [['id' => $existing->id, 'status' => $existing->status, 'previous_target' => $existing->previous_target], false];
        }
        abort_unless($task->status === DesignRequestStatus::Queued->value && $task->accepted_at !== null && $task->target_date !== null, 409);
        abort_if($task->target_date === $input['requested_date'] || (clone $changes)->where('status', 'pending')->exists(), 409);
        $id = DB::table('design_target_changes')->insertGetId([
            'design_request_id' => $design, 'requested_by' => $owner, 'action_key' => $key, 'previous_target' => $task->target_date,
            'requested_date' => $input['requested_date'], 'reason' => $input['reason'], 'created_at' => now(),
        ]);

        return [['id' => $id, 'status' => 'pending', 'previous_target' => $task->target_date], true];
    }

    public function decide(PortalActor $current, int $design, int $change, Closure $validate): array
    {
        abort_unless($current->state === PortalAccessState::Completed && $current->isCreativeLeader(), 403);
        $decision = $validate();
        $task = $this->access->find($design, lock: true);
        $row = DB::table('design_target_changes')->where(['id' => $change, 'design_request_id' => $design])->first();
        abort_if($row === null, 404);
        $actor = $current->user->id;
        if ($row->status !== 'pending') {
            abort_unless($row->status === $decision && $row->decided_by === $actor, 409);

            return ['id' => $change, 'status' => $decision];
        }
        if ($decision === 'approved') {
            abort_unless($task->status === DesignRequestStatus::Queued->value && $task->target_date === $row->previous_target, 409);
            $lastReserved = DB::table('design_request_allocations')->where('design_request_id', $design)->max('work_date');
            abort_if($lastReserved === null || $row->requested_date < $lastReserved, 409, 'The new target would require a different allocation.');
            DB::table('design_requests')->where('id', $design)->update(['target_date' => $row->requested_date]);
        }
        DB::table('design_target_changes')->where('id', $change)->update(['status' => $decision, 'decided_by' => $actor, 'decided_at' => now()]);

        return ['id' => $change, 'status' => $decision];
    }
}
