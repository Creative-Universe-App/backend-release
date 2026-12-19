<?php

namespace App\Http\Controllers\Fixtures\Communication;

use App\Events\FixtureInboxChanged;
use App\Services\Fixtures\PortalPrincipal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

final class CommunicationController
{
    public function __construct(private PortalPrincipal $principal) {}

    public function messages(Request $request, int $conversation): JsonResponse
    {
        $this->member($request, $conversation);

        $messages = DB::table('fixture_messages')->where('conversation_id', $conversation)
            ->select(['id', 'sender_id', 'body', 'created_at', 'reply_to'])
            ->selectRaw('encoded_attachment IS NOT NULL AS has_attachment')->latest('id')->limit(50)->get();

        return $this->json($messages->map(function ($message) use ($conversation): array {
            $attachmentUrl = $message->has_attachment ? $this->destination($conversation).'/'.$message->id.'/attachment' : null;
            unset($message->has_attachment);

            return (array) $message + ['attachment_url' => $attachmentUrl];
        }));
    }

    public function attachment(Request $request, int $conversation, int $message): Response
    {
        $this->member($request, $conversation);
        $encoded = DB::table('fixture_messages')->where(['conversation_id' => $conversation, 'id' => $message])->value('encoded_attachment');
        abort_if($encoded === null || ($contents = base64_decode($encoded, true)) === false, 404);

        return response($contents, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="attachment.txt"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function send(Request $request, int $conversation): JsonResponse
    {
        [$id, $created, $signals] = DB::transaction(function () use ($request, $conversation): array {
            $sender = $this->member($request, $conversation);
            // Serialize the send with a concurrent resolution in the SQLite fixture.
            DB::table('fixture_support_tickets')->where('conversation_id', $conversation)
                ->update(['status' => DB::raw('status')]);
            abort_if(DB::table('fixture_support_tickets')->where('conversation_id', $conversation)
                ->where('status', 'resolved')->exists(), 409);
            $input = $request->validate([
                'key' => ['required', 'string', 'max:64', 'regex:/\A[A-Za-z0-9_-]+\z/'],
                'body' => ['required', 'string', 'max:4000'],
                'reply_to' => ['sometimes', 'required', 'integer', Rule::exists('fixture_messages', 'id')->where('conversation_id', $conversation)],
                'attachment' => ['sometimes', 'required', 'file', 'mimetypes:text/plain', 'max:64'],
            ]);
            $identity = ['conversation_id' => $conversation, 'sender_id' => $sender, 'send_key' => $input['key']];
            $encoded = null;
            if (isset($input['attachment'])) {
                $contents = $input['attachment']->get();
                abort_if($contents === false || $contents === '', 422);
                $encoded = base64_encode($contents);
            }
            $replyTo = isset($input['reply_to']) ? (int) $input['reply_to'] : null;
            $created = DB::table('fixture_messages')->insertOrIgnore($identity + [
                'body' => $input['body'], 'created_at' => now(), 'reply_to' => $replyTo, 'encoded_attachment' => $encoded,
            ]) === 1;
            $message = DB::table('fixture_messages')->where($identity)->firstOrFail();
            abort_unless($message->body === $input['body'] && $message->reply_to === $replyTo && $message->encoded_attachment === $encoded, 409);
            $signals = [];
            if ($created) {
                $recipients = DB::table('fixture_conversation_members as members')
                    ->join('user_roles as roles', 'roles.user_id', '=', 'members.user_id')
                    ->where('members.conversation_id', $conversation)->where('members.user_id', '<>', $sender)
                    ->where('roles.access_enabled', true)->where(function ($query): void {
                        $query->where(function ($local): void {
                            $local->whereIn('roles.role', ['admin', 'member'])
                                ->whereExists(DB::table('auth_identities')->whereColumn('user_id', 'members.user_id')->where('provider', 'local'));
                        })->orWhere(function ($doran): void {
                            $doran->whereIn('roles.role', PortalPrincipal::DORAN_ROLES)
                                ->whereExists(DB::table('auth_identities')->whereColumn('user_id', 'members.user_id')->where('provider', 'doran'))
                                ->whereExists(DB::table('onboarding_states')->whereColumn('user_id', 'members.user_id')->where('status', 'completed'));
                        });
                    })->distinct()->pluck('members.user_id');
                foreach ($recipients as $recipient) {
                    $notification = DB::table('fixture_message_notifications')->insertGetId([
                        'message_id' => $message->id, 'recipient_id' => $recipient,
                    ]);
                    $signals[] = new FixtureInboxChanged($recipient, $notification);
                }
            }

            return [$message->id, $created, $signals];
        }, 3);

        foreach ($signals as $signal) {
            try {
                event($signal);
            } catch (Throwable $error) {
                report($error);
            }
        }

        return $this->json(['id' => $id], $created ? 201 : 200);
    }

    public function inbox(Request $request): JsonResponse
    {
        [$recipient] = $this->principal->resolve($request);
        $entries = DB::table('fixture_message_notifications as notifications')
            ->join('fixture_messages as messages', 'messages.id', '=', 'notifications.message_id')
            ->where('notifications.recipient_id', $recipient)->orderByDesc('notifications.id')->limit(50)
            ->get(['notifications.id', 'messages.conversation_id']);

        return $this->json($entries->map(fn ($entry) => [
            'id' => $entry->id,
            'destination' => $this->destination($entry->conversation_id),
        ]));
    }

    private function member(Request $request, int $conversation): int
    {
        [$user, $role] = $this->principal->resolve($request);
        abort_unless(DB::table('fixture_conversation_members')->where(['conversation_id' => $conversation, 'user_id' => $user])->exists(), 404);
        $ticket = DB::table('fixture_support_tickets')->where('conversation_id', $conversation)
            ->first(['reporter_user_id', 'assignee_user_id']);
        abort_if($ticket !== null && $ticket->reporter_user_id !== $user
            && ($ticket->assignee_user_id !== $user || $role !== 'admin'), 404);

        return $user;
    }

    private function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }

    private function destination(int $conversation): string
    {
        return '/api/communication/conversations/'.$conversation.'/messages';
    }
}
