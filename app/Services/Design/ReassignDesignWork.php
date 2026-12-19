<?php

namespace App\Services\Design;

use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalActor;
use Closure;
use Illuminate\Support\Facades\DB;

final class ReassignDesignWork
{
    public function __construct(private DesignPlanning $planning, private DesignRequestAccess $access, private DesignTimer $timer) {}

    public function reassign(int $actor, int $design, array $input): int
    {
        $old = (int) $input['expected_designer'];
        $new = (int) $input['designer_id'];
        abort_if($old === $new, 422);
        $this->planning->lockDesigner(min($old, $new));
        $this->planning->lockDesigner(max($old, $new));
        $task = $this->access->task($design, lock: true);
        $key = ['design_request_id' => $design, 'action_key' => strtolower($input['key'])];
        $prior = DB::table('design_reassignments')->where($key)->first();
        if ($prior !== null) {
            abort_unless($prior->actor_id === $actor && $prior->old_designer_id === $old && $prior->new_designer_id === $new && $prior->reason === $input['reason'], 409);

            return $prior->new_designer_id;
        }
        abort_if($task->user_id === $new, 422);
        abort_unless($task->designer_id === $old && in_array($task->status, ['queued', 'working'], true) && $task->first_delivered_at === null
            && $task->accepted_minutes > 0 && $task->conversation_id !== null && ! DB::table('design_outputs')->where('design_request_id', $design)->exists(), 409);
        $plan = $this->planning->estimate($new, $task->category_code, $design, reserving: true, accepted: ['minutes' => $task->accepted_minutes, 'quadrant' => $task->accepted_quadrant]);
        abort_if($plan['slots'] === [], 409);
        $target = max($task->target_date, $plan['earliest_date']);
        $slots = DB::table('design_request_allocations')->where('design_request_id', $design);
        $snapshot = ['old_target' => $task->target_date, 'new_target' => $target, 'old_sla_due_at' => $task->sla_due_at,
            'old_slots' => (clone $slots)->orderBy('work_date')->pluck('minutes', 'work_date')->all(), 'new_slots' => $plan['slots']];
        $session = DB::table('design_work_sessions')->where(['design_request_id' => $design, 'active_designer_id' => $old])->lockForUpdate()->value('id');
        if ($session !== null) {
            $this->timer->stop($session, 'reassigned');
        }
        $slots->delete();
        foreach ($plan['slots'] as $date => $minutes) {
            DB::table('design_request_allocations')->insert(['design_request_id' => $design, 'work_date' => $date, 'minutes' => $minutes]);
        }
        DB::table('conversation_members')->where(['conversation_id' => $task->conversation_id, 'user_id' => $old])->delete();
        DB::table('conversation_members')->insertOrIgnore(['conversation_id' => $task->conversation_id, 'user_id' => $new]);
        DB::table('design_requests')->where('id', $design)->update(['designer_id' => $new, 'status' => 'queued', 'target_date' => $target,
            'first_started_at' => null, 'sla_due_at' => null, 'queue_position' => null]);
        DB::table('design_reassignments')->insert($key + ['actor_id' => $actor, 'old_designer_id' => $old, 'new_designer_id' => $new,
            'reason' => $input['reason'], 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'created_at' => now()]);

        return $new;
    }

    public function byLeader(PortalActor $current, int $design, Closure $validate): int
    {
        abort_unless($current->state === PortalAccessState::Completed && $current->isCreativeLeader(), 403);
        $input = $validate();

        return $this->reassign($current->user->id, $design, $input);
    }
}
