<?php

namespace App\Services\Messages;

use App\Services\Design\DesignRequestAccess;
use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SendConversationMessage
{
    public function __construct(private PortalMessageAccess $access, private PortalAccountAccess $accounts, private PortalNotificationStore $notifications) {}

    public function send(array $current, int $actor, int $conversation, string $type, array $input, ?array $reference, ?string $filename, ?string $bytes): array
    {
        $key = ['conversation_id' => $conversation, 'sender_id' => $actor, 'client_send_id' => strtolower($input['client_send_id'])];
        $existing = DB::table('messages')->where($key)->first(['id', 'body']);
        if ($existing !== null) {
            abort_unless($existing->body === $input['body'], 409);
            $stored = DB::table('message_files')->where('message_id', $existing->id)->first();
            abort_unless($filename === null ? $stored === null : $stored !== null && $stored->filename === $filename
                && hash_equals($stored->content_hash, hash('sha256', $bytes)) && base64_decode($stored->encoded_contents, true) === $bytes, 409);
            $savedReference = DB::table('message_references')->where('message_id', $existing->id)->first(['target_type', 'target_id']);
            abort_unless(($savedReference === null ? null : (array) $savedReference) === $reference, 409);

            return [$existing->id, false];
        }
        $recipient = $this->recipient($current, $conversation, $type);
        $id = DB::table('messages')->insertGetId($key + ['body' => $input['body'], 'created_at' => now()]);
        if ($filename !== null) {
            DB::table('message_files')->insert(['message_id' => $id, 'filename' => $filename, 'content_hash' => hash('sha256', $bytes), 'encoded_contents' => base64_encode($bytes)]);
        }
        if ($reference !== null) {
            DB::table('message_references')->insert(['message_id' => $id] + $reference);
        }
        DB::table('conversations')->where('id', $conversation)->update(['last_activity_at' => now()]);
        DB::table('conversation_members')->where('conversation_id', $conversation)->update(['archived_at' => null]);
        $this->notifications->message($id, $conversation, $recipient->user_id, $recipient->muted_at === null, $type);

        return [$id, true];
    }

    private function recipient(array $current, int $conversation, string $type): object
    {
        $actor = $current['user']->id;
        $members = DB::table('conversation_members')->where('conversation_id', $conversation)->where('user_id', '<>', $actor);
        if ($type === 'design') {
            $assignment = $this->access->designAssignment($conversation);
            abort_unless(in_array($assignment?->status, ['queued', 'working', 'paused', 'spv_review', 'spv_revision', 'orderer_review', 'minor_estimate', 'minor_queued', 'replacement', 'handoff'], true), 403);
            $members->where('user_id', $actor === $assignment->designer_id ? $assignment->user_id : $assignment->designer_id);
        }
        if ($type === 'support') {
            $ticket = DB::table('support_tickets')->where('conversation_id', $conversation)->first();
            abort_unless($ticket !== null && $ticket->status !== 'resolved', 403);
            $members->where('user_id', $actor === $ticket->reporter_user_id ? $ticket->assignee_user_id : $ticket->reporter_user_id);
        }
        $recipient = $members->first(['user_id', 'muted_at']);
        abort_if($recipient === null, 409);
        $role = $this->accounts->activeAccounts()->where('users.id', $recipient->user_id)->value('user_roles.role');
        if ($type === 'design') {
            abort_unless($role !== null && ($actor === $assignment->designer_id || in_array($role, DesignRequestAccess::DESIGNER_ROLES, true)), 403);
        } elseif ($type === 'support') {
            abort_unless($ticket !== null && $ticket->status !== 'resolved' && $role !== null, 403);
            abort_unless($actor === $ticket->assignee_user_id || in_array($role, ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true), 403);
        } else {
            abort_unless($this->access->writable($current['role'], $role), 403);
        }

        return $recipient;
    }

    public function sendAsActor(PortalActor $current, int $conversation, Closure $validate): array
    {
        $actor = $this->access->actor($current->toSessionArray());
        $member = $this->access->member($current->toSessionArray(), $conversation);
        abort_if($member === null, 404);
        $input = $validate();
        $input['body'] = $input['body'] ?? '';
        $reference = isset($input['reference']) ? ['target_type' => $input['reference']['type'], 'target_id' => (int) $input['reference']['id']] : null;
        if ($reference !== null && $this->access->referenceDestination($current, $reference['target_type'], $reference['target_id']) === null) {
            throw ValidationException::withMessages(['reference' => 'The referenced object is unavailable.']);
        }
        $file = $input['attachment'] ?? null;
        $filename = $file?->getClientOriginalName();
        $bytes = $file === null ? null : file_get_contents($file->getRealPath());
        abort_if($file !== null && ($bytes === false || $bytes === '' || mb_strlen($filename) > 255 || preg_match('/[\x00-\x1f\x7f]/', $filename)), 422);

        return $this->send($current->toSessionArray(), $actor, $conversation, $member->type, $input, $reference, $filename, $bytes);
    }
}
