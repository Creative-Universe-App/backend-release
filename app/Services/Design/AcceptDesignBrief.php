<?php

namespace App\Services\Design;

use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use Closure;
use Illuminate\Support\Facades\DB;

final class AcceptDesignBrief
{
    public function __construct(
        private PortalAccountAccess $accounts,
        private DesignPlanning $planning,
        private DesignBriefs $briefs,
        private PortalNotificationStore $notifications,
        private DesignRequestAccess $access,
    ) {}

    public function accept(int $design, object $row, int $expected): bool
    {
        abort_unless($row->brief_version === $expected, 409);
        if ($row->accepted_at !== null) {
            return false;
        }
        abort_unless($row->status === 'pending' && $this->accounts->activeAccounts()->where('users.id', $row->user_id)->exists(), 409);
        $plan = $this->planning->estimate($row->designer_id, $row->category_code, $design, reserving: true);
        $target = $this->briefs->target($plan, $row->requested_date);
        $conversation = DB::table('conversations')->insertGetId(['type' => 'design', 'created_at' => now(), 'last_activity_at' => now()]);
        DB::table('conversation_members')->insert([
            ['conversation_id' => $conversation, 'user_id' => $row->user_id],
            ['conversation_id' => $conversation, 'user_id' => $row->designer_id],
        ]);
        $allocations = [];
        foreach ($plan['slots'] as $date => $minutes) {
            $allocations[] = ['design_request_id' => $design, 'work_date' => $date, 'minutes' => $minutes];
        }
        DB::table('design_request_allocations')->insert($allocations);
        DB::table('design_requests')->where('id', $design)->update([
            'status' => 'queued', 'target_date' => $target, 'accepted_minutes' => $plan['policy']['minutes'],
            'accepted_quadrant' => $plan['policy']['quadrant'], 'revision_limit' => $plan['policy']['revisions'],
            'conversation_id' => $conversation, 'accepted_at' => now(),
        ]);
        $this->briefs->record($design, $row->brief_version, $row->designer_id, 'accepted');
        $this->notifications->designEvent($design, $row->brief_version, PortalNotificationStore::DESIGN_BRIEF_ACCEPTED, $row->user_id);

        return true;
    }

    public function acceptAssigned(PortalActor $current, int $design, Closure $validate): object
    {
        $this->planning->lockDesigner($current->user->id);
        $row = $this->access->assigned($current, $design, lock: true);
        $expected = $validate();
        $accepted = $this->accept($design, $row, (int) $expected);

        return $accepted ? $this->access->find($design) : $row;
    }
}
