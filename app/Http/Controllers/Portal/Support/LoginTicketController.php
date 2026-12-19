<?php

namespace App\Http\Controllers\Portal\Support;

use App\Http\Support\LoginTicketSubmission;
use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use App\Services\Support\LoginTicketAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class LoginTicketController
{
    private const ACTIVE = ['in_progress', 'waiting_for_information'];

    public function __construct(
        private PortalSession $sessions,
        private PortalAccountAccess $access,
        private LoginTicketAccess $tickets,
        private PortalNotificationStore $notifications,
    ) {}

    public function store(Request $request, LoginTicketSubmission $submission): JsonResponse
    {
        return $submission->store($request, 'support_login_tickets');
    }

    public function queue(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        $tickets = $this->tickets->reviewableTickets($current);
        $filters = $request->validate([
            'status' => ['sometimes', 'required', Rule::in(['open', ...self::ACTIVE, 'resolved'])],
            'q' => ['sometimes', 'required', 'string', 'max:200'],
        ]);
        if (isset($filters['status'])) {
            $tickets->where('status', $filters['status']);
        }
        if (isset($filters['q'])) {
            $tickets->where(fn (Builder $query) => $query->whereLike('reference', '%'.$filters['q'].'%')
                ->orWhereLike('summary', '%'.$filters['q'].'%'));
        }

        return response()->json($tickets->orderByDesc('id')->paginate(25, ['reference', 'status', 'assignee_id', 'created_at']));
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        $ticket = $this->tickets->reviewableTickets($this->sessions->current($request))->where('reference', $reference)->first([
            'id', 'reference', 'status', 'assignee_id', 'summary', 'email', 'whatsapp', 'created_at',
        ]);
        abort_if($ticket === null, 404);
        $history = DB::table('support_login_ticket_events')->where('ticket_id', $ticket->id)->orderByDesc('id')
            ->paginate(25, ['actor_id', 'action', 'previous_status', 'status', 'previous_assignee_id', 'assignee_id', 'channel', 'summary', 'reason', 'created_at']);
        unset($ticket->id);

        return response()->json(['ticket' => $ticket, 'history' => $history]);
    }

    public function update(Request $request, string $reference, string $action): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $reference, $action): JsonResponse {
            $assignment = in_array($action, ['assign', 'reopen'], true);
            abort_if($assignment && $current['role'] !== 'admin', 403);
            $ticket = $this->tickets->reviewableTickets($current)->where('reference', $reference)->first();
            abort_if($ticket === null, 404);
            $actor = $current['user']->id;
            abort_unless($assignment || $ticket->assignee_id === $actor, 403);
            $fields = match ($action) {
                'assign' => ['assignee_id' => ['required', 'integer', 'min:1'], 'summary' => ['sometimes', 'required', 'string', 'max:2000'], 'reason' => ['sometimes', 'required', 'string', 'max:1000']],
                'reopen' => ['assignee_id' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']],
                'follow-up' => ['channel' => ['required', Rule::in(['email', 'whatsapp'])], 'summary' => ['required', 'string', 'max:2000']],
                'request-handoff' => ['summary' => ['required', 'string', 'max:2000'], 'reason' => ['required', 'string', 'max:1000']],
                'status' => ['status' => ['required', Rule::in([...self::ACTIVE, 'resolved'])], 'summary' => ['required', 'string', 'max:2000']],
            };
            $data = $request->validate(['key' => ['required', 'uuid']] + $fields);
            $key = strtolower($data['key']);
            unset($data['key']);
            if (isset($data['assignee_id'])) {
                $data['assignee_id'] = (int) $data['assignee_id'];
            }
            $fingerprint = hash('sha256', json_encode([$actor, $action, $data], JSON_THROW_ON_ERROR));
            $existing = DB::table('support_login_ticket_events')->where(['ticket_id' => $ticket->id, 'key' => $key])->value('fingerprint');
            if ($existing !== null) {
                abort_unless(hash_equals($existing, $fingerprint), 409);

                return $this->state($ticket);
            }

            $changes = $assignment
                ? $this->assignment($ticket, $actor, $data, $action === 'reopen')
                : $this->handling($ticket, $data, $action);
            if ($changes !== []) {
                DB::table('support_login_tickets')->where('id', $ticket->id)->update($changes + ['updated_at' => now()]);
            }
            DB::table('support_login_ticket_events')->insert([
                'ticket_id' => $ticket->id, 'actor_id' => $actor, 'key' => $key, 'fingerprint' => $fingerprint, 'action' => $action,
                'previous_status' => $ticket->status, 'status' => $changes['status'] ?? $ticket->status,
                'previous_assignee_id' => $ticket->assignee_id, 'assignee_id' => $changes['assignee_id'] ?? $ticket->assignee_id,
                'channel' => $data['channel'] ?? null, 'summary' => $data['summary'] ?? null, 'reason' => $data['reason'] ?? null,
                'created_at' => now(),
            ]);
            if ($assignment) {
                $this->notifications->loginTicketAssigned($reference, $key, $changes['assignee_id']);
            }

            return $this->state((object) array_replace((array) $ticket, $changes));
        });
    }

    private function assignment(object $ticket, int $actor, array $data, bool $reopen): array
    {
        abort_unless($reopen === ($ticket->status === 'resolved'), 409);
        $assignee = $data['assignee_id'];
        if ($assignee !== $actor) {
            $role = DB::table('user_roles')->where(['user_id' => $assignee, 'access_enabled' => true])->value('role');
            abort_unless(in_array($role, CreativeRoleGroups::CREATIVE_LEADERS, true)
                && $this->access->hasCreativeMembership($assignee, $role)
                && $this->access->restriction($assignee) === null, 422, 'Select an active Creative leader.');
        }
        if (! $reopen && $ticket->assignee_id !== null) {
            abort_if($ticket->assignee_id === $assignee, 409);
            abort_unless(isset($data['reason'], $data['summary']), 422, 'A reason and summary are required for handoff.');
        }

        return ['assignee_id' => $assignee, 'status' => $reopen || $ticket->status === 'open' ? 'in_progress' : $ticket->status];
    }

    private function handling(object $ticket, array $data, string $action): array
    {
        abort_unless(in_array($ticket->status, self::ACTIVE, true), 409);
        if ($action !== 'status') {
            return [];
        }
        abort_if($ticket->status === $data['status'], 409);

        return ['status' => $data['status']];
    }

    private function state(object $ticket): JsonResponse
    {
        return response()->json(['reference' => $ticket->reference, 'status' => $ticket->status, 'assignee_id' => $ticket->assignee_id]);
    }
}
