<?php

namespace App\Services\Support;

use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalActor;
use Illuminate\Support\Facades\DB;

final class ClaimSupportTicket
{
    public function __construct(private PortalNotificationStore $notifications) {}

    public function claim(int $ticket, int $actor): array
    {
        $row = DB::table('support_tickets')->where('id', $ticket)->lockForUpdate()->first();
        abort_if($row === null, 404);
        abort_if($row->reporter_user_id === $actor, 403);
        if ($row->assignee_user_id !== null) {
            abort_unless($row->assignee_user_id === $actor, 409);

            return [$row->conversation_id, false];
        }
        abort_unless($row->status === SupportTicketStatus::Open->value, 409);
        $conversation = DB::table('conversations')->insertGetId(['type' => 'support', 'created_at' => now(), 'last_activity_at' => now()]);
        foreach ([$actor, $row->reporter_user_id] as $user) {
            DB::table('conversation_members')->insert(['conversation_id' => $conversation, 'user_id' => $user]);
        }
        DB::table('support_tickets')->where('id', $ticket)->update(['assignee_user_id' => $actor, 'conversation_id' => $conversation, 'status' => SupportTicketStatus::Processing->value, 'updated_at' => now()]);
        $event = DB::table('support_events')->insertGetId(['ticket_id' => $ticket, 'actor_id' => $actor, 'status' => SupportTicketStatus::Processing->value, 'created_at' => now()]);
        $this->notifications->supportEvent($ticket, $event, $row->reporter_user_id);

        return [$conversation, true];
    }

    public function claimAsStaff(PortalActor $current, int $ticket): array
    {
        abort_unless($current->state === PortalAccessState::Completed && SupportTicketAccess::isStaff($current), 403);

        return $this->claim($ticket, $current->user->id);
    }
}
