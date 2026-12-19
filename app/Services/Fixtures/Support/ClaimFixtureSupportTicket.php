<?php

namespace App\Services\Fixtures\Support;

use Illuminate\Support\Facades\DB;

final class ClaimFixtureSupportTicket
{
    public function claim(int $ticket, int $actor): array
    {
        $row = DB::table('fixture_support_tickets')->find($ticket);
        abort_if($row === null, 404);
        abort_if($row->reporter_user_id === $actor, 403);
        if ($row->assignee_user_id === $actor && $row->status !== 'resolved') {
            return ['status' => $row->status, 'conversation_id' => $row->conversation_id];
        }
        $changed = DB::table('fixture_support_tickets')->where('id', $ticket)->where('status', 'open')
            ->whereNull('assignee_user_id')->update(['status' => 'in_progress', 'assignee_user_id' => $actor, 'updated_at' => now()]);
        abort_unless($changed === 1, 409);
        $chat = DB::table('fixture_conversations')->insertGetId([]);
        DB::table('fixture_conversation_members')->insert([
            ['conversation_id' => $chat, 'user_id' => $row->reporter_user_id],
            ['conversation_id' => $chat, 'user_id' => $actor],
        ]);
        DB::table('fixture_support_tickets')->where('id', $ticket)->update(['conversation_id' => $chat]);
        DB::table('fixture_support_events')->insert([
            'ticket_id' => $ticket, 'actor_id' => $actor, 'status' => 'in_progress', 'note' => null, 'created_at' => now(),
        ]);

        return ['status' => 'in_progress', 'conversation_id' => $chat];
    }
}
