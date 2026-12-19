<?php

namespace App\Services\Support;

use App\Services\Messages\PortalMessageAccess;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Facades\DB;

final class SupportTicketAccess
{
    public function __construct(private PortalAccountAccess $accounts, private PortalMessageAccess $messages, private LoginTicketAccess $loginTickets) {}

    public function visibleTo(array $current, int|string $ticketId): bool
    {
        return DB::table('support_tickets')->where('id', $ticketId)
            ->where(fn ($query) => $query->where('reporter_user_id', $current['user']->id)
                ->when(in_array($current['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true), fn ($query) => $query->orWhereNotNull('id')))
            ->exists();
    }

    public static function isStaff(PortalActor $current): bool
    {
        return in_array($current->roleValue(), [PortalRole::Admin->value, ...CreativeRoleGroups::CREATIVE_LEADERS], true);
    }

    public function reportedBy(PortalActor $current, Closure $validate): Paginator
    {
        abort_unless($current->state === PortalAccessState::Completed, 403);
        $actor = $current->user->id;
        $input = $validate();

        return DB::table('support_tickets')->where('reporter_user_id', $actor)
            ->when(isset($input['status']), fn ($query) => $query->where('status', $input['status']))
            ->when(isset($input['q']), fn ($query) => $query->where(fn ($query) => $query->whereLike('summary', '%'.$input['q'].'%')
                ->orWhere('id', ctype_digit($input['q']) ? (int) $input['q'] : -1)))
            ->latest('id')->simplePaginate(25, ['id', 'module', 'summary', 'status', 'assignee_user_id']);
    }

    public function queue(PortalActor $current, Closure $assignedToMe, Closure $validate): LengthAwarePaginator
    {
        abort_unless($current->state === PortalAccessState::Completed && self::isStaff($current), 403);
        $input = $validate();

        return DB::table('support_tickets')
            ->when($assignedToMe(), fn ($query) => $query->where('assignee_user_id', $current->user->id))
            ->when(isset($input['status']), fn ($query) => $query->where('status', $input['status']))
            ->when(isset($input['q']), fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('summary', '%'.$input['q'].'%')->orWhere('id', ctype_digit($input['q']) ? (int) $input['q'] : -1)))
            ->orderBy('id')->paginate(25, ['id', 'summary', 'module', 'status', 'assignee_user_id', 'created_at']);
    }

    public function summary(PortalActor $current): array
    {
        abort_unless($current->state === PortalAccessState::Completed && self::isStaff($current), 403);
        $regular = DB::table('support_tickets')->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $login = $this->loginTickets->reviewableTickets($current->toSessionArray())
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'regular' => array_replace(array_fill_keys([SupportTicketStatus::Open->value, SupportTicketStatus::Processing->value, SupportTicketStatus::Waiting->value, SupportTicketStatus::Resolved->value], 0), $regular->map(fn ($count) => (int) $count)->all()),
            'login' => $login->map(fn ($count) => (int) $count),
            'assigned_regular_active' => DB::table('support_tickets')->where('assignee_user_id', $current->user->id)->where('status', '!=', SupportTicketStatus::Resolved->value)->count(),
            'regular_queue' => '/api/portal/support/tickets/queue', 'login_queue' => '/api/portal/support/login-queue',
        ];
    }

    public function details(PortalActor $current, int $ticket): array
    {
        abort_unless($current->state === PortalAccessState::Completed, 403);
        $row = DB::table('support_tickets')->where('id', $ticket)->first();
        abort_if($row === null, 404);
        abort_unless($row->reporter_user_id === $current->user->id || self::isStaff($current), 404);
        $result = (array) $row;
        $contextAvailable = $row->context_conversation_id !== null && $this->messages->canRead($current->toSessionArray(), $row->context_conversation_id);
        $result['context'] = $row->context_conversation_id === null ? null : [
            'available' => $contextAvailable, 'destination' => $contextAvailable ? '/api/portal/messages/conversations/'.$row->context_conversation_id.'/messages' : null,
        ];
        unset($result['context_conversation_id']);
        if ($row->context_applicant_id !== null) {
            $available = self::isStaff($current) && $this->accounts->pendingCreativeApplications()->where('users.id', $row->context_applicant_id)->exists();
            $result['context'] = ['available' => $available, 'destination' => $available ? '/api/portal/creative-approvals/'.$row->context_applicant_id : null];
        }
        unset($result['context_applicant_id']);
        $result['attachment'] = DB::table('support_ticket_files')->where('ticket_id', $ticket)->first(['filename']);
        $result['reporter_replied'] = $row->status === SupportTicketStatus::Waiting->value && DB::table('messages')
            ->where('conversation_id', $row->conversation_id)->where('sender_id', $row->reporter_user_id)
            ->where('id', '>', $row->waiting_after_message_id ?? 0)->exists();
        unset($result['key']);
        if (! in_array($current->user->id, [$row->reporter_user_id, $row->assignee_user_id], true)) {
            unset($result['conversation_id']);
        }
        $columns = ['status', 'actor_id', 'created_at', 'public_note'];
        if (self::isStaff($current)) {
            $columns[] = 'note';
        }
        $result['history'] = DB::table('support_events')->where('ticket_id', $ticket)->orderBy('id')->get($columns);

        return $result;
    }

    public function attachment(PortalActor $actor, int $ticket, Closure $serializeDetails): array
    {
        // Preserve the detail checks and serialization before reading a private file.
        $serializeDetails($this->details($actor, $ticket));
        $file = DB::table('support_ticket_files')->where('ticket_id', $ticket)->first();
        abort_if($file === null, 404);
        $bytes = base64_decode($file->encoded_contents, true);
        abort_unless($bytes !== false && hash_equals($file->content_hash, hash('sha256', $bytes)), 500);

        return [$bytes, $file->filename];
    }
}
