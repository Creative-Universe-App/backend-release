<?php

namespace App\Services\Design;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class StartDesignWork
{
    public function __construct(
        private DesignRequestAccess $access,
        private DesignPlanning $planning,
        private DesignTimer $timer,
    ) {}

    public function start(array $current, int $design): object
    {
        $this->planning->lockDesigner($current['user']->id);
        $task = $this->access->lockAssignedTask($current, $design);
        $active = DB::table('design_work_sessions')->where('active_designer_id', $task->designer_id)->lockForUpdate()->first();
        if ($task->status === 'working' && $active?->design_request_id === $design) {
            return $task;
        }
        abort_if($active !== null, 409, 'The Designer already has an active timer.');
        abort_unless(in_array($task->status, ['queued', 'paused', 'spv_revision', 'minor_queued'], true) && $task->accepted_minutes > 0, 409);
        $this->requireNext($task);
        $revision = $this->timer->lockActiveMinorRevision($design);
        $paused = $task->status === 'paused' ? DB::table('design_work_sessions')->where('design_request_id', $design)
            ->orderByDesc('id')->lockForUpdate()->first(['id', 'kind']) : null;
        $kind = match (true) {
            $paused !== null => $paused->kind,
            $task->status === 'spv_revision' => 'spv_revision',
            $revision !== null => 'orderer_revision',
            default => 'production',
        };
        $at = CarbonImmutable::now('UTC');
        $changes = ['status' => 'working'];
        if ($task->first_started_at === null) {
            $changes += ['first_started_at' => $at, 'sla_due_at' => $this->planning->dueAt($task->designer_id, $task->accepted_minutes, $at)];
        }
        $session = DB::table('design_work_sessions')->insertGetId([
            'design_request_id' => $design, 'designer_id' => $task->designer_id, 'active_designer_id' => $task->designer_id,
            'kind' => $kind, 'started_at' => $at, 'revision_id' => $revision?->id,
        ]);
        if ($paused !== null) {
            $this->timer->linkResumedSession($paused->id, $session);
        }
        DB::table('design_requests')->where('id', $design)->update($changes);

        return $this->access->task($design);
    }

    private function requireNext(object $task): void
    {
        $queue = DB::table('design_requests')->where('designer_id', $task->designer_id);
        $revision = (clone $queue)->where('status', 'spv_revision')
            ->orderBy(DB::table('design_output_reviews')->whereColumn('design_request_id', 'design_requests.id')->selectRaw('max(reviewed_at)'))
            ->orderBy('id')->lockForUpdate()->value('id');
        if ($revision !== null) {
            abort_unless($revision === $task->id, 409, 'An internal revision takes precedence.');
        } elseif ($task->status !== 'paused') {
            $today = CarbonImmutable::now('Asia/Jakarta')->toDateString();
            $head = $queue->leftJoin('design_revision_work as revisions', fn ($join) => $join->on('revisions.design_request_id', '=', 'design_requests.id')
                ->whereNull('revisions.resolved_output_version'))
                ->where(fn ($ready) => $ready->whereIn('status', ['queued', 'paused'])
                    ->orWhere(fn ($minor) => $minor->where('status', 'minor_queued')->where('revisions.planned_start_date', '<=', $today)))
                ->orderByRaw("case when status = 'paused' then 0 else 1 end")
                ->orderBy('accepted_quadrant')->orderByRaw("case when status = 'minor_queued' then 0 else 1 end")
                ->orderByRaw('case when queue_position is null then 1 else 0 end')->orderBy('queue_position')
                ->orderByRaw('coalesce(revisions.ready_at, design_requests.accepted_at)')
                ->orderBy('target_date')->orderBy('design_requests.id')->lockForUpdate()->value('design_requests.id');
            abort_unless($head === $task->id, 409, 'A queued request takes precedence.');
        }
    }
}
