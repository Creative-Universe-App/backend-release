<?php

namespace App\Http\Controllers\Portal\Support;

use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalSession;
use App\Services\Support\ClaimSupportTicket;
use App\Services\Support\SupportTicketAccess;
use App\Services\Support\SupportTicketAssignments;
use App\Services\Support\SupportTicketChanges;
use App\Services\Support\SupportTicketStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class SupportController
{
    public function __construct(private PortalSession $sessions, private SupportTicketAssignments $assignments, private ClaimSupportTicket $claimTicket, private SupportTicketChanges $changes, private SupportTicketAccess $tickets) {}

    public function guides(Request $request): JsonResponse
    {
        abort_unless($this->sessions->currentActor($request)->state === PortalAccessState::Completed, 403);
        $input = $request->validate(['q' => ['sometimes', 'required', 'string', 'max:100']]);
        $guides = [
            ['topic' => 'login', 'text' => 'Laporkan kendala login dari layar Login tanpa menyertakan kata sandi. Petugas menghubungi melalui email atau WhatsApp yang diisi.'],
            ['topic' => 'portal', 'text' => 'Pilih fitur terdampak, tulis ringkasan dan deskripsi kendala. Langkah kejadian dan satu bukti privat maksimal 20 MiB dapat ditambahkan.'],
            ['topic' => 'tiket', 'text' => 'Buka Tiket Saya untuk memantau status. Setelah petugas mengambil tiket, balas melalui percakapan privat di Messages. Tiket selesai menjadi baca-saja.'],
        ];
        $query = mb_strtolower($input['q'] ?? '');

        return response()->json(['guides' => array_values(array_filter($guides,
            fn (array $guide) => str_contains(mb_strtolower($guide['topic'].' '.$guide['text']), $query)))]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request): JsonResponse {
            [$id, $created] = $this->changes->submit($actor, fn () => $request->validate([
                'key' => ['required', 'uuid'],
                'module' => ['required', 'string', 'max:60', 'regex:/\A[a-z0-9][a-z0-9_-]*\z/'],
                'summary' => ['required', 'string', 'max:200'],
                'description' => ['required', 'string', 'max:4000'],
                'steps' => ['nullable', 'string', 'max:4000'],
                'attachment' => ['sometimes', 'required', 'file', 'max:20480'],
                'context_conversation_id' => ['sometimes', 'required', 'integer', 'min:1'],
                'context_applicant_id' => ['sometimes', 'required', 'integer', 'min:1', 'prohibits:context_conversation_id'],
            ]));

            return response()->json(['id' => $id], $created ? 201 : 200);
        });
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->tickets->reportedBy($this->sessions->currentActor($request), fn () => $request->validate(['status' => ['sometimes', 'required', Rule::in([SupportTicketStatus::Open->value, SupportTicketStatus::Processing->value, SupportTicketStatus::Waiting->value, SupportTicketStatus::Resolved->value])],
            'q' => ['sometimes', 'required', 'string', 'max:200']])));
    }

    public function queue(Request $request): JsonResponse
    {
        return response()->json($this->tickets->queue($this->sessions->currentActor($request), fn () => $request->boolean('assigned_to_me'), fn () => $request->validate([
            'status' => ['sometimes', 'required', Rule::in([SupportTicketStatus::Open->value, SupportTicketStatus::Processing->value, SupportTicketStatus::Waiting->value, SupportTicketStatus::Resolved->value])],
            'q' => ['sometimes', 'required', 'string', 'max:200'],
            'assigned_to_me' => ['sometimes', 'boolean'],
        ])));
    }

    public function summary(Request $request): JsonResponse
    {
        return response()->json($this->tickets->summary($this->sessions->currentActor($request)));
    }

    public function show(Request $request, int $ticket): JsonResponse
    {
        return response()->json($this->tickets->details($this->sessions->currentActor($request), $ticket));
    }

    public function attachment(Request $request, int $ticket): Response
    {
        [$bytes, $filename] = $this->tickets->attachment(
            $this->sessions->currentActor($request),
            $ticket,
            fn (array $details) => response()->json($details),
        );

        return response($bytes, 200, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'])
            ->withHeaders(['Content-Disposition' => HeaderUtils::makeDisposition('attachment', $filename, 'evidence')]);
    }

    public function status(Request $request, int $ticket): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => response()->json([
            'status' => $this->changes->updateStatus($actor, $ticket, fn () => $request->validate(['key' => ['required', 'uuid'], 'status' => ['required', Rule::in([SupportTicketStatus::Processing->value, SupportTicketStatus::Waiting->value, SupportTicketStatus::Resolved->value])], 'note' => ['required', 'string', 'max:4000']])),
        ]));
    }

    public function claim(Request $request, int $ticket): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($ticket): JsonResponse {
            [$id, $created] = $this->claimTicket->claimAsStaff($actor, $ticket);

            return response()->json(['conversation_id' => $id], $created ? 201 : 200);
        });
    }

    public function assign(Request $request, int $ticket): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => response()->json([
            'conversation_id' => $this->assignments->assignAsAdmin($actor, $ticket, fn () => $request->validate(['key' => ['required', 'uuid'], 'action' => ['required', Rule::in(['handoff', 'reopen'])],
                'assignee_id' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000'], 'summary' => ['required', 'string', 'max:4000']])),
        ]));
    }

    public function requestHandoff(Request $request, int $ticket): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $ticket): JsonResponse {
            [$id, $created] = $this->assignments->handoffAsAssignee($actor, $ticket, fn () => $request->validate(['key' => ['required', 'uuid'], 'reason' => ['required', 'string', 'max:1000'], 'summary' => ['required', 'string', 'max:4000']]));

            return response()->json(['id' => $id], $created ? 201 : 200);
        });
    }
}
