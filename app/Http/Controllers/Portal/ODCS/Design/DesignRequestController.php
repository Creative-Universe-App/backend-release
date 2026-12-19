<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\AcceptDesignBrief;
use App\Services\Design\ChangeDesignTarget;
use App\Services\Design\DesignBriefs;
use App\Services\Design\DesignRequestAccess;
use App\Services\Design\DesignRequestStatus;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class DesignRequestController
{
    public function __construct(
        private PortalSession $sessions,
        private AcceptDesignBrief $acceptBrief,
        private DesignRequestAccess $access,
        private DesignBriefs $briefs,
        private ChangeDesignTarget $targets,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->currentActor($request);
        $status = $request->validate(['status' => ['sometimes', 'required', Rule::in(array_column(DesignRequestStatus::cases(), 'value'))]])['status'] ?? null;

        return response()->json($this->access->paginateVisible($current, $status));
    }

    public function estimate(Request $request, int $draft): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => response()->json(
            $this->briefs->estimate($actor, $draft),
        ));
    }

    public function submit(Request $request, int $draft): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $draft): JsonResponse {
            [$row, $created] = $this->briefs->submit($actor, $draft, fn () => (int) $request->validate(['revision' => ['required', 'integer', 'min:1']])['revision']);

            return $this->result($row, $created ? 201 : 200);
        });
    }

    public function show(Request $request, int $design): JsonResponse
    {
        return $this->result($this->participant($request, $design), extra: $this->access->replacementLinks($design));
    }

    public function returnBrief(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->result(
            $this->briefs->returnBrief($actor, $design, fn (): array => $request->validate([
                'brief_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:4000'],
            ])),
        ));
    }

    public function resubmit(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->result(
            $this->briefs->resubmit($actor, $design, fn (?string $mode): array => $request->validate([
                'brief_version' => ['required', 'integer', 'min:1'], 'title' => ['required', 'string', 'max:255'],
                'brief' => ['required', 'string'],
                'reference_links' => ['sometimes', 'array', 'list'],
                'reference_links.*' => ['required', 'url:http,https', 'max:2048'],
                'requested_date' => ['sometimes', 'required', Rule::prohibitedIf($mode !== 'manual'), 'date_format:Y-m-d'],
            ])),
        ));
    }

    public function briefs(Request $request, int $design): JsonResponse
    {
        return response()->json($this->access->briefHistory($this->sessions->currentActor($request), $design));
    }

    public function history(Request $request, int $design): JsonResponse
    {
        $this->participant($request, $design);

        return response()->json(DB::table('design_request_events')->where('design_request_id', $design)->orderByDesc('id')
            ->paginate(25, ['kind', 'brief_version', 'actor_id', 'reason', 'created_at']));
    }

    public function updateTarget(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->result(
            $this->targets->update($actor, $design, fn () => $request->validate(['requested_date' => ['required', 'date_format:Y-m-d']])['requested_date']),
        ));
    }

    public function requestTargetChange(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $design): JsonResponse {
            [$result, $created] = $this->targets->request($actor, $design, fn () => $request->validate([
                'key' => ['required', 'uuid'], 'requested_date' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:2000'],
            ]));

            return response()->json($result, $created ? 201 : 200);
        });
    }

    public function decideTargetChange(Request $request, int $design, int $change): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => response()->json(
            $this->targets->decide($actor, $design, $change, fn () => $request->validate(['decision' => ['required', 'in:approved,rejected']])['decision']),
        ));
    }

    public function accept(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->result(
            $this->acceptBrief->acceptAssigned($actor, $design, fn () => $request->validate(['brief_version' => ['sometimes', 'required', 'integer', 'min:1']])['brief_version'] ?? 1),
        ));
    }

    private function participant(Request $request, int $design): object
    {
        $current = $this->sessions->currentActor($request);

        return $this->access->find($design, $this->access->visible($current));
    }

    private function result(object $row, int $status = 200, array $extra = []): JsonResponse
    {
        $ratedDesign = DB::table('design_replacement_proposals')->where('original_design_id', $row->id)->whereNotNull('replacement_design_id')
            ->latest('id')->value('replacement_design_id') ?? $row->id;

        return response()->json([
            'id' => $row->id, 'status' => $row->status, 'brief_version' => $row->brief_version, 'title' => $row->title, 'brief' => $row->brief,
            'reference_links' => json_decode($row->reference_links ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            'mode' => $row->mode, 'requested_date' => $row->requested_date, 'target_date' => $row->target_date,
            'designer_id' => $row->designer_id, 'category_code' => $row->category_code, 'conversation_id' => $row->conversation_id,
            'rating' => DB::table('design_handoffs')->where('design_request_id', $ratedDesign)->value('stars'),
        ] + $extra, $status);
    }
}
