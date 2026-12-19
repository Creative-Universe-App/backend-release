<?php

namespace App\Services\Design;

use App\Services\Notifications\PortalNotificationStore;
use Illuminate\Support\Facades\DB;

final class DesignCancellations
{
    public function __construct(private DesignTimer $timer, private DesignBriefs $briefs, private PortalNotificationStore $notifications) {}

    public function decide(int $design, int $cancellation, object $task, array $current, array $input): object
    {
        $actor = $current['user']->id;
        $reason = $input['reason'] ?? null;
        $query = DB::table('design_cancellations')->where(['id' => $cancellation, 'design_request_id' => $design, 'source' => 'owner']);
        $row = (clone $query)->lockForUpdate()->first();
        abort_if($row === null, 404);
        if ($row->status !== 'pending') {
            abort_unless($row->status === $input['decision'] && $row->decided_by === $actor && $row->decision_reason === $reason, 409);

            return $row;
        }
        $this->requireOpen($task);
        $query->update(['status' => $input['decision'], 'decided_by' => $actor, 'decision_reason' => $reason, 'decided_at' => now()]);
        if ($input['decision'] === 'approved') {
            $this->close($task, $actor, $cancellation, $reason ?? $row->reason);
        } else {
            $this->notifications->designEvent($design, $cancellation, PortalNotificationStore::DESIGN_CANCELLATION_REJECTED, $task->user_id);
        }

        return $query->first();
    }

    public function open(int $design, object $task, int $actor, bool $leader, array $input): array
    {
        $key = ['design_request_id' => $design, 'action_key' => strtolower($input['key'])];
        $source = $leader ? 'leader' : 'owner';
        $reason = $input['reason'] ?? null;
        $existing = DB::table('design_cancellations')->where($key)->lockForUpdate()->first();
        if ($existing !== null) {
            abort_unless($existing->source === $source && $existing->opened_by === $actor && $existing->reason === $reason, 409);

            return [$existing, false];
        }
        $this->requireOpen($task);
        abort_if($leader && $task->accepted_at === null, 409);
        $immediate = $leader || $task->accepted_at === null;
        if (! $immediate) {
            abort_if(DB::table('design_cancellations')->where(['design_request_id' => $design, 'status' => 'pending'])
                ->lockForUpdate()->value('id') !== null, 409);
        }
        $at = now();
        $id = DB::table('design_cancellations')->insertGetId($key + [
            'opened_by' => $actor, 'source' => $source, 'reason' => $reason, 'opened_at' => $at,
            'status' => $immediate ? 'approved' : 'pending', 'decided_at' => $immediate ? $at : null, 'decided_by' => $immediate ? $actor : null,
        ]);
        if ($immediate) {
            $this->close($task, $actor, $id, $reason);
        }

        return [DB::table('design_cancellations')->find($id), true];
    }

    private function requireOpen(object $task): void
    {
        abort_if(in_array($task->status, ['completed', 'cancelled'], true), 409);
    }

    private function close(object $task, int $actor, int $cancellation, ?string $reason): void
    {
        $active = DB::table('design_work_sessions')->where('design_request_id', $task->id)->whereNotNull('active_designer_id')
            ->lockForUpdate()->value('id');
        if ($active !== null) {
            $this->timer->stop($active, 'task_cancelled');
        }
        DB::table('design_requests')->where('id', $task->id)->update(['status' => 'cancelled']);
        DB::table('design_replacement_proposals')->where(['original_design_id' => $task->id, 'status' => 'pending'])
            ->update(['status' => 'superseded', 'decided_at' => now()]);
        DB::table('design_cancellations')->where(['design_request_id' => $task->id, 'status' => 'pending'])
            ->update(['status' => 'superseded', 'decided_at' => now()]);
        $this->briefs->record($task->id, $task->brief_version, $actor, 'cancelled', $reason);
        $recipients = array_diff([$task->user_id, $task->designer_id], [$actor]);
        $this->notifications->designEvent($task->id, $cancellation, PortalNotificationStore::DESIGN_CANCELLED, $recipients);
    }
}
