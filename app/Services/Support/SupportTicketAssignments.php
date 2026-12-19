<?php

namespace App\Services\Support;

use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use Closure;
use Illuminate\Support\Facades\DB;

final class SupportTicketAssignments
{
    public function __construct(private PortalNotificationStore $notifications, private PortalAccountAccess $accounts) {}

    public function assign(int $ticket, array $current, array $input): ?int
    {
        $input['key'] = strtolower($input['key']);
        $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
        $row = DB::table('support_tickets')->where('id', $ticket)->lockForUpdate()->first();
        abort_if($row === null, 404);
        $previous = DB::table('support_events')->where(['ticket_id' => $ticket, 'action_key' => $input['key']])->first();
        if ($previous !== null) {
            abort_unless($previous->actor_id === $current['user']->id && $previous->action_kind === $input['action'] && $previous->payload_hash === $hash, 409);

            return $row->conversation_id;
        }
        abort_unless($row->conversation_id !== null && ($input['action'] === 'reopen' ? $row->status === 'resolved' : in_array($row->status, ['processing', 'waiting'], true)), 409);
        $assignee = (int) $input['assignee_id'];
        abort_if($assignee === $row->reporter_user_id, 403);
        abort_unless($this->accounts->activeAccounts()->where('users.id', $assignee)
            ->whereIn('user_roles.role', ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS])->exists(), 422);
        DB::table('conversation_members')->insertOrIgnore(['conversation_id' => $row->conversation_id, 'user_id' => $assignee]);
        DB::table('support_tickets')->where('id', $ticket)->update(['status' => 'processing', 'assignee_user_id' => $assignee, 'waiting_after_message_id' => null, 'updated_at' => now()]);
        $event = DB::table('support_events')->insertGetId(['ticket_id' => $ticket, 'actor_id' => $current['user']->id, 'status' => 'processing',
            'action_key' => $input['key'], 'action_kind' => $input['action'], 'payload_hash' => $hash,
            'note' => json_encode(['previous_assignee' => $row->assignee_user_id, 'assignee' => $assignee, 'reason' => $input['reason'], 'summary' => $input['summary']], JSON_THROW_ON_ERROR), 'created_at' => now()]);
        $this->notifications->supportEvent($ticket, $event, $assignee);

        return $row->conversation_id;
    }

    public function requestHandoff(int $ticket, object $row, array $current, array $input): array
    {
        $input['key'] = strtolower($input['key']);
        $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
        $previous = DB::table('support_events')->where(['ticket_id' => $ticket, 'action_key' => $input['key']])->first();
        if ($previous !== null) {
            abort_unless($previous->actor_id === $current['user']->id && $previous->action_kind === 'handoff_request' && $previous->payload_hash === $hash, 409);

            return [$previous->id, false];
        }
        abort_unless(in_array($row->status, ['processing', 'waiting'], true), 409);
        $event = DB::table('support_events')->insertGetId(['ticket_id' => $ticket, 'actor_id' => $current['user']->id, 'status' => $row->status,
            'action_key' => $input['key'], 'action_kind' => 'handoff_request', 'payload_hash' => $hash,
            'note' => json_encode(['reason' => $input['reason'], 'summary' => $input['summary']], JSON_THROW_ON_ERROR), 'created_at' => now()]);
        $admins = $this->accounts->activeAccounts()->where('user_roles.role', 'admin')
            ->where('users.id', '<>', $current['user']->id)->pluck('users.id')->all();
        $this->notifications->supportEvent($ticket, $event, $admins);

        return [$event, true];
    }

    public function assignAsAdmin(PortalActor $current, int $ticket, Closure $validate): ?int
    {
        abort_unless($current->state === PortalAccessState::Completed && $current->role === PortalRole::Admin, 403);
        $input = $validate();

        return $this->assign($ticket, $current->toSessionArray(), $input);
    }

    public function handoffAsAssignee(PortalActor $current, int $ticket, Closure $validate): array
    {
        abort_unless($current->state === PortalAccessState::Completed && SupportTicketAccess::isStaff($current), 403);
        $row = DB::table('support_tickets')->where('id', $ticket)->lockForUpdate()->first();
        abort_if($row === null, 404);
        abort_unless($row->assignee_user_id === $current->user->id, 403);
        $input = $validate();

        return $this->requestHandoff($ticket, $row, $current->toSessionArray(), $input);
    }
}
