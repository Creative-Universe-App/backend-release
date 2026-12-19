<?php

namespace App\Services\Design;

use Illuminate\Support\Facades\DB;

final class DesignTimer
{
    public function lockActiveMinorRevision(int $design): ?object
    {
        return DB::table('design_revision_work')->where('design_request_id', $design)
            ->whereNull('resolved_output_version')->lockForUpdate()->first();
    }

    public function stop(int $session, string $reason, ?int $trigger = null): void
    {
        $at = now();
        DB::table('design_work_sessions')->where('id', $session)->update([
            'active_designer_id' => null, 'ended_at' => $at, 'end_reason' => $reason, 'trigger_design_id' => $trigger,
        ]);
        DB::table('design_work_pauses')->where(['work_session_id' => $session, 'status' => 'pending'])
            ->update(['status' => 'superseded', 'decided_at' => $at]);
    }

    public function linkResumedSession(int $pausedSession, int $newSession): void
    {
        DB::table('design_work_pauses')->where(['work_session_id' => $pausedSession, 'status' => 'approved'])
            ->update(['resume_session_id' => $newSession]);
    }
}
