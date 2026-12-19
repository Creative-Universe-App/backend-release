<?php

namespace App\Services\Design;

use App\Services\Portal\PortalAccountAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DecideDesignReplacement
{
    public function __construct(private PortalAccountAccess $accounts, private DesignBriefs $briefs) {}

    public function decide(int $design, int $proposal, object $task, int $actor, array $input): object
    {
        $query = DB::table('design_replacement_proposals')->where(['id' => $proposal, 'original_design_id' => $design]);
        $row = (clone $query)->lockForUpdate()->first();
        abort_if($row === null, 404);
        $reason = $input['reason'] ?? null;
        if ($row->status !== 'pending') {
            abort_unless($row->status === $input['decision'] && $row->decided_by === $actor && $row->decision_reason === $reason, 409);

            return $row;
        }
        abort_unless($task->status === 'replacement' && $task->designer_id === $row->proposed_by, 409);
        $changes = ['status' => $input['decision'], 'decided_by' => $actor, 'decision_reason' => $reason, 'decided_at' => now()];
        if ($input['decision'] === 'approved') {
            abort_unless($this->accounts->activeAccounts()->where('users.id', $task->user_id)->exists(), 409);
            $replacement = $this->createReplacement($row, $task->user_id);
            $changes['replacement_design_id'] = $replacement;
            DB::table('design_requests')->where('id', $design)->update(['status' => 'completed']);
            DB::table('design_cancellations')->where(['design_request_id' => $design, 'status' => 'pending'])
                ->update(['status' => 'superseded', 'decided_at' => now()]);
            $this->briefs->record($design, $task->brief_version, $actor, 'replaced');
        }
        $query->update($changes);

        return $query->first();
    }

    private function createReplacement(object $proposal, int $owner): int
    {
        $brief = json_decode($proposal->proposed_brief, true, flags: JSON_THROW_ON_ERROR);
        $brief['reference_links'] = json_encode($brief['reference_links'], JSON_THROW_ON_ERROR);
        $draft = $brief + [
            'user_id' => $owner, 'stage' => 'review', 'create_key' => (string) Str::uuid(),
            'initial_fingerprint' => $proposal->payload_hash, 'created_at' => now(), 'updated_at' => now(),
        ];
        $draft['id'] = DB::table('design_request_drafts')->insertGetId($draft);

        return $this->briefs->newRequest((object) $draft, $proposal->proposed_by);
    }
}
