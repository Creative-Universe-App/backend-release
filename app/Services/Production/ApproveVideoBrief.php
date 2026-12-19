<?php

namespace App\Services\Production;

use Illuminate\Support\Facades\DB;

final class ApproveVideoBrief
{
    public function approve(object $task, int $production, int $version, int $actor, string $side): void
    {
        abort_unless($task->brief_version === $version, 409);
        $approvals = DB::table('production_brief_approvals')->where(['production_request_id' => $production, 'version' => $version]);
        $existing = (clone $approvals)->where('side', $side)->lockForUpdate()->first();
        if ($existing !== null) {
            abort_unless($existing->actor_id === $actor, 409);

            return;
        }
        abort_unless($task->status === 'brief_review', 409);
        $at = now()->toDateTimeString();
        DB::table('production_brief_approvals')->insert([
            'production_request_id' => $production, 'version' => $version, 'actor_id' => $actor, 'side' => $side, 'approved_at' => $at,
        ]);
        if ($approvals->lockForUpdate()->get(['side'])->count() === 2) {
            $task->status = 'preproduction';
            $task->approved_brief_version = $version;
            $task->brief_approved_at = $at;
            DB::table('production_requests')->where('id', $production)->update([
                'status' => 'preproduction', 'approved_brief_version' => $version, 'brief_approved_at' => $at,
            ]);
        }
    }
}
