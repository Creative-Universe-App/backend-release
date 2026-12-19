<?php

namespace App\Services\Design;

use Illuminate\Support\Facades\DB;

final class DesignWorkPauses
{
    public function __construct(private DesignTimer $timer) {}

    public function decide(int $design, int $pause, object $task, array $current, array $input): object
    {
        $row = DB::table('design_work_pauses as pauses')->join('design_work_sessions as sessions', 'sessions.id', '=', 'pauses.work_session_id')
            ->where(['pauses.id' => $pause, 'sessions.design_request_id' => $design, 'pauses.source' => 'request'])
            ->lockForUpdate()->first(['pauses.*']);
        abort_if($row === null, 404);
        $reason = $input['reason'] ?? null;
        if ($row->status !== 'pending') {
            abort_unless($row->status === $input['decision'] && $row->decision_reason === $reason
                && $row->decided_by === $current['user']->id, 409);

            return $row;
        }
        $this->requireActive($task, $row->work_session_id);
        $changes = ['status' => $input['decision'], 'decision_reason' => $reason, 'decided_by' => $current['user']->id, 'decided_at' => now()];
        DB::table('design_work_pauses')->where('id', $pause)->update($changes);
        if ($input['decision'] === 'approved') {
            $this->pauseTimer($task, $row->work_session_id);
        }

        return DB::table('design_work_pauses')->find($pause);
    }

    public function open(int $design, object $task, int $actor, bool $direct, array $input): array
    {
        $sessionId = (int) $input['session_id'];
        abort_if(DB::table('design_work_sessions')->where(['id' => $sessionId, 'design_request_id' => $design])
            ->lockForUpdate()->value('id') === null, 404);
        $key = ['work_session_id' => $sessionId, 'action_key' => strtolower($input['key'])];
        $source = $direct ? 'direct' : 'request';
        $reason = $input['reason'] ?? null;
        $existing = DB::table('design_work_pauses')->where($key)->lockForUpdate()->first();
        if ($existing !== null) {
            abort_unless($existing->opened_by === $actor && $existing->source === $source && $existing->reason === $reason, 409);

            return [$existing, false];
        }
        $this->requireActive($task, $sessionId);
        if (! $direct) {
            abort_if(DB::table('design_work_pauses')->where(['work_session_id' => $sessionId, 'status' => 'pending'])
                ->lockForUpdate()->value('id') !== null, 409);
        }
        $at = now();
        $id = DB::table('design_work_pauses')->insertGetId($key + [
            'opened_by' => $actor, 'source' => $source, 'status' => $direct ? 'approved' : 'pending',
            'reason' => $reason, 'opened_at' => $at, 'decided_by' => $direct ? $actor : null, 'decided_at' => $direct ? $at : null,
        ]);
        if ($direct) {
            $this->pauseTimer($task, $sessionId);
        }

        return [DB::table('design_work_pauses')->find($id), true];
    }

    private function requireActive(object $task, int $session): void
    {
        $active = DB::table('design_work_sessions')->where(['id' => $session, 'design_request_id' => $task->id])
            ->lockForUpdate()->value('active_designer_id');
        abort_unless($task->status === 'working' && $active === $task->designer_id, 409);
    }

    private function pauseTimer(object $task, int $session): void
    {
        $this->timer->stop($session, 'paused_by_leader');
        DB::table('design_requests')->where('id', $task->id)->update(['status' => 'paused']);
    }
}
