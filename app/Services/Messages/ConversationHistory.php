<?php

namespace App\Services\Messages;

use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ConversationHistory
{
    public function __construct(private PortalMessageAccess $access, private PortalAccountAccess $accounts) {}

    public function contacts(PortalActor $current, Closure $validate): LengthAwarePaginator
    {
        $actor = $this->access->actor($current->toSessionArray());
        abort_if($current->role === PortalRole::Member, 403);
        $search = $validate();
        $contacts = $this->accounts->activeAccounts()->where('users.id', '<>', $actor)
            ->when($current->role === PortalRole::Admin, fn (Builder $query) => $query->where('user_roles.role', '<>', PortalRole::Admin->value))
            ->when(isset($search['q']), fn (Builder $query) => $query->whereLike('users.name', '%'.$search['q'].'%'))
            ->orderBy('users.name')->orderBy('users.id')->paginate(30, ['users.id', 'users.name']);

        return $contacts;
    }

    public function index(PortalActor $current, Closure $validate): LengthAwarePaginator
    {
        $actor = $this->access->actor($current->toSessionArray());
        $input = $validate();
        $unread = DB::table('messages')->selectRaw('count(*)')->whereColumn('messages.conversation_id', 'conversations.id')
            ->where('messages.sender_id', '<>', $actor)->whereRaw('messages.id > COALESCE(mine.last_read_message_id, 0)');
        $conversations = $this->access->scopeParticipation(DB::table('conversations'), $current->toSessionArray());
        $list = $conversations
            ->join('conversation_members as mine', 'mine.conversation_id', '=', 'conversations.id')->where('mine.user_id', $actor)
            ->join('conversation_members as other', 'other.conversation_id', '=', 'conversations.id')->where('other.user_id', '<>', $actor)
            ->join('users', 'users.id', '=', 'other.user_id')
            ->where(function (Builder $query): void {
                $query->where('conversations.type', 'direct')
                    ->orWhere(fn (Builder $query) => $query->where('conversations.type', 'support')->whereExists(
                        DB::table('support_tickets')->whereColumn('support_tickets.conversation_id', 'conversations.id')
                            ->where(fn (Builder $query) => $query->whereColumn('other.user_id', 'support_tickets.reporter_user_id')->orWhereColumn('other.user_id', 'support_tickets.assignee_user_id'))
                    ))
                    ->orWhere(fn (Builder $query) => $query->where('conversations.type', 'design')->whereExists(
                        DB::table('design_requests as assignments')->join('design_request_drafts as owners', 'owners.id', '=', 'assignments.draft_id')
                            ->whereColumn('assignments.conversation_id', 'conversations.id')
                            ->where(fn (Builder $query) => $query->whereColumn('other.user_id', 'owners.user_id')->orWhereColumn('other.user_id', 'assignments.designer_id'))
                    ));
            })
            ->when($input['archived'] ?? false, fn (Builder $query) => $query->whereNotNull('mine.archived_at'), fn (Builder $query) => $query->whereNull('mine.archived_at'))
            ->when(isset($input['q']), fn (Builder $query) => $query->whereLike('users.name', '%'.$input['q'].'%'))
            ->orderByDesc('conversations.last_activity_at')->orderByDesc('conversations.id')
            ->select(['conversations.id', 'conversations.type', 'conversations.last_activity_at', 'users.id as contact_id', 'users.name as contact_name', 'mine.muted_at', 'mine.archived_at'])
            ->selectSub($unread, 'unread_count')->paginate(30);

        return $list;
    }

    public function messages(PortalActor $current, int $conversation, Closure $validate): LengthAwarePaginator
    {
        abort_unless($this->access->canRead($current->toSessionArray(), $conversation), 404);
        $after = $validate();
        $messages = DB::table('messages')->where('conversation_id', $conversation)
            ->when($after !== null, fn (Builder $query) => $query->where('id', '>', $after)->orderBy('id'), fn (Builder $query) => $query->orderByDesc('id'))
            ->paginate(30, ['id', 'sender_id', 'body', 'created_at']);

        $files = $this->fileMetadata()->whereIn('message_id', $messages->pluck('id'))->get()->keyBy('message_id');
        $references = DB::table('message_references')->whereIn('message_id', $messages->pluck('id'))->pluck('message_id')->flip();
        $messages->through(function (object $message) use ($files, $references, $conversation): object {
            $file = $files->get($message->id);
            $message->attachment = $file === null ? null : $this->fileFields($file, $conversation);
            $message->has_reference = $references->has($message->id);

            return $message;
        });

        return $messages;
    }

    public function showMessage(PortalActor $current, int $conversation, int $message): object
    {
        abort_unless($this->access->canRead($current->toSessionArray(), $conversation), 404);
        $row = DB::table('messages')->where(['id' => $message, 'conversation_id' => $conversation])
            ->first(['id', 'sender_id', 'body', 'created_at']);
        abort_if($row === null, 404);
        $file = $this->fileMetadata()->where('message_id', $message)->first();
        $row->attachment = $file === null ? null : $this->fileFields($file, $conversation);
        $row->has_reference = DB::table('message_references')->where('message_id', $message)->exists();

        return $row;
    }

    public function openReference(PortalActor $current, int $conversation, int $message): array
    {
        abort_unless($this->access->canRead($current->toSessionArray(), $conversation), 404);
        $reference = DB::table('message_references')->join('messages', 'messages.id', '=', 'message_references.message_id')
            ->where(['messages.id' => $message, 'messages.conversation_id' => $conversation])
            ->first(['target_type', 'target_id']);
        $destination = $reference === null ? null : $this->access->referenceDestination($current, $reference->target_type, $reference->target_id);
        abort_if($destination === null, 404);

        return ['destination' => $destination];
    }

    public function media(PortalActor $current, int $conversation): LengthAwarePaginator
    {
        abort_unless($this->access->canRead($current->toSessionArray(), $conversation), 404);
        $files = $this->fileMetadata()->whereIn('message_id', DB::table('messages')->where('conversation_id', $conversation)->select('id'))
            ->orderByDesc('message_id')->paginate(25);

        return $files->through(fn (object $file) => $this->fileFields($file, $conversation));
    }

    public function attachment(PortalActor $current, int $conversation, int $message): array
    {
        abort_unless($this->access->canRead($current->toSessionArray(), $conversation), 404);
        abort_unless(DB::table('messages')->where(['id' => $message, 'conversation_id' => $conversation])->exists(), 404);
        $file = DB::table('message_files')->where('message_id', $message)->first();
        abort_if($file === null, 404);
        $bytes = base64_decode($file->encoded_contents, true);
        abort_unless($bytes !== false && hash_equals($file->content_hash, hash('sha256', $bytes)), 500);

        return [$bytes, $file->filename];
    }

    private function fileMetadata(): Builder
    {
        return DB::table('message_files')->select(['message_id', 'filename'])->selectRaw("length(encoded_contents) * 3 / 4 - CASE WHEN substr(encoded_contents, -2) = '==' THEN 2 WHEN substr(encoded_contents, -1) = '=' THEN 1 ELSE 0 END AS byte_size");
    }

    private function fileFields(object $file, int $conversation): array
    {
        return ['message_id' => $file->message_id, 'filename' => $file->filename, 'byte_size' => (int) $file->byte_size,
            'download_url' => url('/api/portal/messages/conversations/'.$conversation.'/messages/'.$file->message_id.'/attachment')];
    }
}
