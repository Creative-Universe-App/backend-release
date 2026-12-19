<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\DesignOutputReviews;
use App\Services\Design\DesignOutputs;
use App\Services\Design\DesignRequestAccess;
use App\Services\Design\DesignUrgency;
use App\Services\Design\ReassignDesignWork;
use App\Services\Design\StartDesignWork;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class DesignWorkController
{
    public function __construct(
        private PortalSession $sessions,
        private ReassignDesignWork $reassignWork,
        private DesignOutputReviews $reviews,
        private DesignRequestAccess $access,
        private DesignOutputs $outputs,
        private StartDesignWork $startWork,
        private DesignUrgency $urgency,
    ) {}

    public function start(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $current) => $this->state($this->startWork->start($current->toSessionArray(), $design)));
    }

    public function requestUrgent(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $design): JsonResponse {
            [$result, $created] = $this->urgency->request($actor, $design, fn () => $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason']);

            return response()->json($result, $created ? 201 : 200);
        });
    }

    public function decideUrgent(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => response()->json(
            $this->urgency->decide($actor, $design, fn () => $request->validate(['decision' => ['required', 'in:move,after_next,reject'],
                'position' => ['required_if:decision,move', 'prohibited_unless:decision,move', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']])),
        ));
    }

    public function reassign(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => response()->json([
            'designer_id' => $this->reassignWork->byLeader($actor, $design, fn () => $request->validate(['key' => ['required', 'uuid'], 'expected_designer' => ['required', 'integer', 'min:1'],
                'designer_id' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'in:leave,illness']])),
        ]));
    }

    public function submitOutput(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $design): JsonResponse {
            [$task, $version, $created] = $this->outputs->submit($actor, $design, fn () => $request->validate(['key' => ['required', 'uuid'], 'output' => ['required', 'string', 'max:10000'],
                'file' => ['sometimes', 'required', 'file', 'max:10240', 'mimes:png,jpg,jpeg,webp,pdf,txt']]));

            return $this->state($task, $version, $created ? 201 : 200);
        });
    }

    public function review(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $design): JsonResponse {
            [$task, $version] = $this->reviews->supervisorDecision($actor, $design, fn () => $request->validate([
                'version' => ['required', 'integer', 'min:1'], 'decision' => ['required', 'in:approve,revise'],
                'reason' => ['required_if:decision,revise', 'nullable', 'string', 'max:4000'],
            ]));

            return $this->state($task, $version);
        });
    }

    public function estimateMinor(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $design): JsonResponse {
            [$row, $created] = $this->reviews->reserveMinorRevision($actor, $design, fn () => $request->validate([
                'version' => ['required', 'integer', 'min:1'],
                'minutes' => ['required', 'integer', 'min:1', 'max:37800'],
                'can_split' => ['required', 'boolean'],
            ]));

            return response()->json($row, $created ? 201 : 200);
        });
    }

    public function reviewOrderer(Request $request, int $design): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $design): JsonResponse {
            [$task, $version] = $this->reviews->ordererDecision($actor, $design, fn () => $request->validate([
                'version' => ['required', 'integer', 'min:1'],
                'decision' => ['required', 'in:approve,revise'],
                'revision_kind' => ['missing_unless:decision,revise', 'required_if:decision,revise', 'in:minor,major'],
                'reason' => ['missing_unless:decision,revise', 'required_if:decision,revise', 'string', 'max:4000'],
            ]));

            return $this->state($task, $version);
        });
    }

    public function outputFile(Request $request, int $design, int $version): Response
    {
        [$bytes, $filename] = $this->outputs->file($this->sessions->currentActor($request), $design, $version);

        return response($bytes, 200, ['Content-Type' => 'application/octet-stream', 'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function outputs(Request $request, int $design): JsonResponse
    {
        return response()->json($this->outputs->visible($this->sessions->currentActor($request), $design));
    }

    public function timing(Request $request, int $design): JsonResponse
    {
        $task = $this->access->readable($this->sessions->currentActor($request), $design);
        $sessions = DB::table('design_work_sessions')->where('design_request_id', $design)->orderByDesc('id')
            ->paginate(25, ['id', 'designer_id', 'kind', 'started_at', 'ended_at', 'end_reason', 'trigger_design_id', 'revision_id']);

        return response()->json($this->fields($task) + ['work_sessions' => $sessions]);
    }

    private function state(object $task, ?int $version = null, int $status = 200): JsonResponse
    {
        return response()->json($this->fields($task) + ['output_version' => $version], $status);
    }

    private function fields(object $task): array
    {
        return [
            'id' => $task->id, 'status' => $task->status, 'first_started_at' => $task->first_started_at, 'sla_due_at' => $task->sla_due_at,
            'first_delivered_at' => $task->first_delivered_at, 'first_delivered_version' => $task->first_delivered_version,
            'sla_met' => $task->first_delivered_at === null ? null : $task->first_delivered_at <= $task->sla_due_at,
        ];
    }
}
