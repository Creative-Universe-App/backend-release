<?php

namespace App\Services\Design;

use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalActor;
use Closure;
use Illuminate\Support\Facades\DB;

final class DesignUrgency
{
    public function __construct(private DesignRequestAccess $access, private DesignPlanning $planning) {}

    public function request(PortalActor $current, int $design, Closure $validate): array
    {
        abort_unless($current->state === PortalAccessState::Completed, 403);
        $task = $this->access->task($design, lock: true);
        abort_unless($task->user_id === $current->user->id, 404);
        abort_unless($task->status === DesignRequestStatus::Queued->value, 409);
        $reason = $validate();
        $requestRow = DB::table('design_urgent_requests')->where('design_request_id', $design)->first();
        if ($requestRow !== null) {
            abort_unless($requestRow->reason === $reason, 409);

            return [['id' => $requestRow->id, 'decision' => $requestRow->decision], false];
        }
        $id = DB::table('design_urgent_requests')->insertGetId(['design_request_id' => $design, 'requested_by' => $current->user->id,
            'reason' => $reason, 'created_at' => now()]);

        return [['id' => $id, 'decision' => null], true];
    }

    public function decide(PortalActor $current, int $design, Closure $validate): array
    {
        abort_unless($current->state === PortalAccessState::Completed && $current->isCreativeLeader(), 403);
        $input = $validate();
        $designer = $this->access->task($design)->designer_id;
        $this->planning->lockDesigner($designer);
        $task = $this->access->task($design, lock: true);
        $query = DB::table('design_urgent_requests')->where('design_request_id', $design);
        $row = (clone $query)->lockForUpdate()->first();
        abort_if($row === null, 404);
        $decision = $input['decision'];
        $position = isset($input['position']) ? (int) $input['position'] : null;
        $actor = $current->user->id;
        if ($row->decision !== null) {
            abort_unless($row->decision === $decision && $row->decided_by === $actor && $row->position === $position && $row->decision_reason === $input['reason'], 409);

            return ['affected' => json_decode($row->affected, true, flags: JSON_THROW_ON_ERROR)];
        }
        $affected = [];
        if ($decision !== 'reject') {
            abort_unless($task->status === DesignRequestStatus::Queued->value && $task->designer_id === $designer, 409);
            $order = DB::table('design_requests')->where(['designer_id' => $designer, 'accepted_quadrant' => $task->accepted_quadrant, 'status' => DesignRequestStatus::Queued->value])
                ->orderByRaw('case when queue_position is null then 1 else 0 end')->orderBy('queue_position')
                ->orderBy('accepted_at')->orderBy('target_date')->orderBy('id')->lockForUpdate()->get(['id', 'target_date']);
            $index = $order->search(fn (object $item): bool => $item->id === $design);
            $newIndex = $decision === 'after_next' ? 1 : $position - 1;
            abort_unless($index !== false && $newIndex < $index, 409);
            $affected = $order->slice($newIndex, $index - $newIndex)->values()->all();
            $items = $order->all();
            $item = array_splice($items, $index, 1);
            array_splice($items, $newIndex, 0, $item);
            foreach ($items as $rank => $queued) {
                DB::table('design_requests')->where('id', $queued->id)->update(['queue_position' => $rank + 1]);
            }
        }
        $query->update(['decision' => $decision, 'decided_by' => $actor, 'position' => $position, 'decided_at' => now(),
            'decision_reason' => $input['reason'], 'affected' => json_encode($affected, JSON_THROW_ON_ERROR)]);

        return ['affected' => $affected];
    }
}
