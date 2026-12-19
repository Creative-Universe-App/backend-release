<?php

namespace App\Services\Production;

use Illuminate\Support\Facades\DB;

final class ProductionAssignments
{
    public function openRequestsFor(int $account): array
    {
        $assignments = DB::table('video_assignment_events')->selectRaw('MAX(id) AS id')
            ->groupBy('production_request_id', 'brief_version', 'stage');

        return DB::table('production_requests as tasks')->whereNotNull('tasks.submitted_at')->whereNotIn('tasks.status', ['completed', 'cancelled'])
            ->where(fn ($query) => $query->where('tasks.moodboard_assignee_id', $account)
                ->orWhereExists(DB::table('video_assignment_events as events')->selectRaw('1')->whereIn('events.id', $assignments)
                    ->whereColumn('events.production_request_id', 'tasks.id')->whereColumn('events.brief_version', 'tasks.approved_brief_version')->where('events.user_id', $account)))
            ->pluck('tasks.id')->all();
    }
}
