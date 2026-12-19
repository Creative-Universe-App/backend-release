<?php

namespace App\Services\Support;

use App\Services\Messages\PortalMessageAccess;
use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use Closure;
use Illuminate\Support\Facades\DB;

final class SupportTicketChanges
{
    public function __construct(
        private PortalNotificationStore $notifications,
        private PortalAccountAccess $accounts,
        private PortalMessageAccess $messages,
    ) {}

    public function submit(PortalActor $current, Closure $validate): array
    {
        abort_unless($current->state === PortalAccessState::Completed, 403);
        $actor = $current->user->id;
        $input = $validate() + ['steps' => null];
        $input['context_conversation_id'] = isset($input['context_conversation_id']) ? (int) $input['context_conversation_id'] : null;
        $input['context_applicant_id'] = isset($input['context_applicant_id']) ? (int) $input['context_applicant_id'] : null;
        if ($input['context_applicant_id'] !== null) {
            abort_unless(SupportTicketAccess::isStaff($current) && $this->accounts->pendingCreativeApplications()->where('users.id', $input['context_applicant_id'])->exists(), 422);
        }
        if ($input['context_conversation_id'] !== null) {
            abort_unless($this->messages->canRead($current->toSessionArray(), $input['context_conversation_id']), 422);
        }
        $file = $input['attachment'] ?? null;
        unset($input['attachment']);
        $filename = $file?->getClientOriginalName();
        $bytes = $file === null ? null : file_get_contents($file->getRealPath());
        abort_if($file !== null && ($bytes === false || $bytes === '' || mb_strlen($filename) > 255 || preg_match('/[\x00-\x1f\x7f]/', $filename)), 422);
        $input['key'] = strtolower($input['key']);
        $created = DB::table('support_tickets')->insertOrIgnore($input + [
            'reporter_user_id' => $actor, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $ticket = DB::table('support_tickets')->where('reporter_user_id', $actor)->where('key', $input['key'])->first();
        abort_if($ticket === null, 409);
        foreach ($input as $field => $value) {
            abort_unless($value === $ticket->$field, 409);
        }
        if ($created) {
            if ($file !== null) {
                DB::table('support_ticket_files')->insert(['ticket_id' => $ticket->id, 'filename' => $filename,
                    'content_hash' => hash('sha256', $bytes), 'encoded_contents' => base64_encode($bytes)]);
            }
            DB::table('support_events')->insert(['ticket_id' => $ticket->id, 'actor_id' => $actor, 'status' => SupportTicketStatus::Open->value, 'created_at' => now()]);
        } else {
            $stored = DB::table('support_ticket_files')->where('ticket_id', $ticket->id)->first();
            abort_unless($file === null ? $stored === null : $stored !== null && $stored->filename === $filename
                && hash_equals($stored->content_hash, hash('sha256', $bytes)) && base64_decode($stored->encoded_contents, true) === $bytes, 409);
        }

        return [$ticket->id, (bool) $created];
    }

    public function updateStatus(PortalActor $current, int $ticket, Closure $validate): string
    {
        abort_unless($current->state === PortalAccessState::Completed && SupportTicketAccess::isStaff($current), 403);
        $row = DB::table('support_tickets')->where('id', $ticket)->lockForUpdate()->first();
        abort_if($row === null, 404);
        abort_unless($row->assignee_user_id === $current->user->id, 403);
        $input = $validate();
        $key = strtolower($input['key']);
        $previous = DB::table('support_events')->where(['ticket_id' => $ticket, 'action_key' => $key])->first();
        if ($previous !== null) {
            abort_unless($previous->actor_id === $current->user->id && $previous->status === $input['status'] && $previous->public_note === $input['note'], 409);

            return $previous->status;
        }
        abort_unless(in_array($row->status, [SupportTicketStatus::Processing->value, SupportTicketStatus::Waiting->value], true) && $row->status !== $input['status'], 409);
        DB::table('support_tickets')->where('id', $ticket)->update([
            'status' => $input['status'], 'updated_at' => now(),
            'waiting_after_message_id' => $input['status'] === SupportTicketStatus::Waiting->value
                ? DB::table('messages')->where('conversation_id', $row->conversation_id)->max('id') : null,
        ]);
        $event = DB::table('support_events')->insertGetId(['ticket_id' => $ticket, 'actor_id' => $current->user->id, 'status' => $input['status'], 'action_key' => $key, 'public_note' => $input['note'], 'created_at' => now()]);
        $this->notifications->supportEvent($ticket, $event, $row->reporter_user_id);

        return $input['status'];
    }
}
