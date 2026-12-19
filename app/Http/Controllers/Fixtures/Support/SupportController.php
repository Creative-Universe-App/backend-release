<?php

namespace App\Http\Controllers\Fixtures\Support;

use App\Services\Fixtures\PortalPrincipal;
use App\Services\Fixtures\Support\ClaimFixtureSupportTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SupportController
{
    public function __construct(private PortalPrincipal $principal, private ClaimFixtureSupportTicket $claimTicket) {}

    public function guides(Request $request): JsonResponse
    {
        $query = $request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '';
        $guides = [
            ['topic' => 'login', 'text' => 'Laporkan kendala login tanpa menyertakan kata sandi.'],
            ['topic' => 'portal', 'text' => 'Laporkan fitur terdampak dan langkah untuk mengulang kendala.'],
        ];

        return $this->json(array_values(array_filter($guides, fn ($guide) => str_contains(strtolower(implode(' ', $guide)), strtolower($query)))));
    }

    public function store(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            [$actor] = $this->principal->resolve($request);
            $input = $request->validate([
                'key' => ['required', 'uuid'],
                'module' => ['required', 'string', 'max:60', 'regex:/\A[a-z0-9][a-z0-9_-]*\z/'],
                'summary' => ['required', 'string', 'max:200'],
                'description' => ['required', 'string', 'max:4000'],
                'steps' => ['nullable', 'string', 'max:4000'],
                'attachment' => ['missing'],
            ]) + ['steps' => null];
            $input['key'] = strtolower($input['key']);
            $created = DB::table('fixture_support_tickets')->insertOrIgnore($input + [
                'reporter_user_id' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $ticket = DB::table('fixture_support_tickets')->where('reporter_user_id', $actor)->where('key', $input['key'])->first();
            abort_if($ticket === null, 409);
            foreach ($input as $field => $value) {
                abort_unless($value === $ticket->$field, 409);
            }
            if ($created) {
                $this->record($ticket->id, $actor, 'open');
            }

            return $this->json(['id' => $ticket->id], $created ? 201 : 200);
        }, 3);
    }

    public function index(Request $request): JsonResponse
    {
        [$actor] = $this->principal->resolve($request);

        return $this->json(DB::table('fixture_support_tickets')->where('reporter_user_id', $actor)
            ->latest('id')->simplePaginate(25, ['id', 'module', 'summary', 'status', 'assignee_user_id']));
    }

    public function queue(Request $request): JsonResponse
    {
        $this->staff($request);

        return $this->json(DB::table('fixture_support_tickets')->where('status', '!=', 'resolved')->latest('id')
            ->limit(25)->get(['id', 'summary', 'status', 'assignee_user_id', 'created_at']));
    }

    public function show(Request $request, int $ticket): JsonResponse
    {
        [$actor, $role] = $this->principal->resolve($request);
        $row = $this->ticket($ticket);
        abort_unless($row->reporter_user_id === $actor || $role === 'admin', 404);
        $result = (array) $row;
        unset($result['key']);
        if (! in_array($actor, [$row->reporter_user_id, $row->assignee_user_id], true)) {
            unset($result['conversation_id']);
        }
        $result['history'] = DB::table('fixture_support_events')->where('ticket_id', $ticket)->orderBy('id')
            ->get(['status', 'actor_id', 'note', 'created_at']);

        return $this->json($result);
    }

    public function claim(Request $request, int $ticket): JsonResponse
    {
        return DB::transaction(function () use ($request, $ticket): JsonResponse {
            $actor = $this->staff($request);

            return $this->json($this->claimTicket->claim($ticket, $actor));
        }, 3);
    }

    public function status(Request $request, int $ticket): JsonResponse
    {
        return DB::transaction(function () use ($request, $ticket): JsonResponse {
            $actor = $this->staff($request);
            $row = $this->ticket($ticket);
            abort_unless($row->assignee_user_id === $actor, 403);
            $input = $request->validate([
                'status' => ['required', 'in:in_progress,waiting_for_information,resolved'],
                'note' => ['required', 'string', 'max:2000'],
            ]);
            $next = $input['status'];
            if ($row->status === $next) {
                $note = DB::table('fixture_support_events')->where('ticket_id', $ticket)->latest('id')->value('note');
                abort_unless($note === $input['note'], 409);

                return $this->json(['status' => $next]);
            }
            $transitions = ['in_progress' => ['waiting_for_information', 'resolved'], 'waiting_for_information' => ['in_progress', 'resolved']];
            abort_unless(in_array($next, $transitions[$row->status] ?? [], true), 409);
            $changed = DB::table('fixture_support_tickets')->where('id', $ticket)->where('status', $row->status)
                ->where('assignee_user_id', $actor)->update(['status' => $next, 'updated_at' => now()]);
            abort_unless($changed === 1, 409);
            $this->record($ticket, $actor, $next, $input['note']);

            return $this->json(['status' => $next]);
        }, 3);
    }

    private function ticket(int $id): object
    {
        $ticket = DB::table('fixture_support_tickets')->find($id);
        abort_if($ticket === null, 404);

        return $ticket;
    }

    private function staff(Request $request): int
    {
        [$actor, $role] = $this->principal->resolve($request);
        abort_unless($role === 'admin', 403);

        return $actor;
    }

    private function record(int $ticket, int $actor, string $status, ?string $note = null): void
    {
        DB::table('fixture_support_events')->insert([
            'ticket_id' => $ticket, 'actor_id' => $actor, 'status' => $status, 'note' => $note, 'created_at' => now(),
        ]);
    }

    private function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
