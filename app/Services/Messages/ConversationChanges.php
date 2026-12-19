<?php

namespace App\Services\Messages;

use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ConversationChanges
{
    public function __construct(private PortalMessageAccess $access, private PortalAccountAccess $accounts) {}

    public function createDirect(PortalActor $current, Closure $validate): array
    {
        $actor = $this->access->actor($current->toSessionArray());
        abort_if($current->role === PortalRole::Member, 403);
        $other = $validate();
        abort_if($other === $actor, 422);
        $role = $this->accounts->activeAccounts()->where('users.id', $other)->value('user_roles.role');
        abort_unless($this->access->writable($current->roleValue(), $role), 403);
        $pair = ['direct_lower_id' => min($actor, $other), 'direct_higher_id' => max($actor, $other)];
        $added = DB::table('conversations')->insertOrIgnore($pair + ['type' => 'direct', 'created_at' => now(), 'last_activity_at' => now()]);
        $conversation = DB::table('conversations')->where($pair)->where('type', 'direct')->value('id');
        abort_if($conversation === null, 409);
        if ($added === 1) {
            DB::table('conversation_members')->insert([
                ['conversation_id' => $conversation, 'user_id' => $actor],
                ['conversation_id' => $conversation, 'user_id' => $other],
            ]);
        }

        return [$conversation, $added === 1];
    }

    public function advanceReadCheckpoint(PortalActor $current, int $conversation, Closure $validate): void
    {
        $actor = $this->access->actor($current->toSessionArray());
        abort_if($this->access->member($current->toSessionArray(), $conversation) === null, 404);
        $message = $validate();
        abort_unless(DB::table('messages')->where(['id' => $message, 'conversation_id' => $conversation])->exists(), 404);
        DB::table('conversation_members')->where(['conversation_id' => $conversation, 'user_id' => $actor])
            ->where(fn (Builder $query) => $query->whereNull('last_read_message_id')->orWhere('last_read_message_id', '<', $message))
            ->update(['last_read_message_id' => $message]);
    }

    public function updatePreferences(PortalActor $current, int $conversation, Closure $validate): void
    {
        $actor = $this->access->actor($current->toSessionArray());
        abort_if($this->access->member($current->toSessionArray(), $conversation) === null, 404);
        $input = $validate();
        if ($input === []) {
            throw ValidationException::withMessages(['preferences' => 'Choose at least one conversation preference.']);
        }
        $changes = [];
        foreach ($input as $field => $value) {
            $changes[$field.'_at'] = $value ? now() : null;
        }
        DB::table('conversation_members')->where(['conversation_id' => $conversation, 'user_id' => $actor])->update($changes);
    }
}
