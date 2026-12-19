<?php

namespace App\Services\Retail;

use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

final class RetailKvPerformance
{
    public function __construct(private PortalAccountAccess $accounts) {}

    public function forPeriod(array $period): array
    {
        $from = CarbonImmutable::parse($period['from'], 'Asia/Jakarta')->startOfDay()->utc();
        $until = CarbonImmutable::parse($period['to'], 'Asia/Jakarta')->addDay()->startOfDay()->utc();
        $tasks = DB::table('retail_kv_tasks')->where('created_at', '>=', $from)->where('created_at', '<', $until)->get();
        $statuses = $tasks->countBy('status');
        $totals = ['on_time' => 0, 'sent_late' => 0, 'open_overdue' => 0, 'no_deadline' => 0];
        $durations = [];
        $today = CarbonImmutable::now('Asia/Jakarta')->toDateString();
        foreach ($tasks as $task) {
            if ($task->status === 'cancelled') {
                continue;
            }
            if ($task->sent_at !== null) {
                $durations[] = CarbonImmutable::parse($task->created_at)->diffInSeconds(CarbonImmutable::parse($task->sent_at));
            }
            if ($task->deadline === null) {
                $totals['no_deadline']++;
            } elseif ($task->sent_at !== null) {
                $sentDate = CarbonImmutable::parse($task->sent_at, 'UTC')->setTimezone('Asia/Jakarta')->toDateString();
                $totals[$sentDate <= $task->deadline ? 'on_time' : 'sent_late']++;
            } elseif ($task->deadline < $today) {
                $totals['open_overdue']++;
            }
        }
        $queue = $tasks->whereNotIn('status', ['sent', 'cancelled'])->groupBy('status')->map(fn ($rows) => $rows->pluck('id')->values());
        $lastChanges = DB::table('retail_kv_events')->whereIn('task_id', $tasks->pluck('id'))->where('type', 'status')
            ->orderByDesc('id')->get(['task_id', 'created_at'])->unique('task_id')->keyBy('task_id');
        $waiting = $tasks->whereNotIn('status', ['sent', 'cancelled'])->groupBy('status')->map(function ($rows) use ($lastChanges): array {
            $durations = $rows->map(function ($task) use ($lastChanges): float {
                $started = $lastChanges->get($task->id)?->created_at ?? $task->created_at;

                return max(0, CarbonImmutable::parse($started)->diffInSeconds(now()));
            });

            return ['task_ids' => $rows->pluck('id')->values(), 'average_wait_seconds' => $durations->avg()];
        });

        return $totals + [
            'period' => $period, 'total' => $tasks->count(), 'statuses' => (object) $statuses->all(),
            'cancelled' => $statuses->get('cancelled', 0),
            'completion_ratio' => $tasks->isEmpty() ? null : $statuses->get('sent', 0) / $tasks->count(),
            'average_completion_seconds' => $durations === [] ? null : array_sum($durations) / count($durations),
            'active_queue' => (object) $queue->all(), 'waiting_by_status' => (object) $waiting->all(),
        ];
    }

    public function compare(PortalActor $current, Closure $validate): array
    {
        abort_unless($current->state === PortalAccessState::Completed && ($current->isCreativeLeader()
            || $this->accounts->activePermission($current->user->id, ManageRetailKvTasks::REPORT_PERMISSION)->exists()), 403);
        $input = $validate();
        $report = $this->forPeriod(['from' => $input['from'], 'to' => $input['to']]);
        if (isset($input['compare_from'], $input['compare_to'])) {
            $report['comparison'] = $this->forPeriod(['from' => $input['compare_from'], 'to' => $input['compare_to']]);
        }

        return $report;
    }
}
