<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\DesignPlanning;
use App\Services\Design\SpecialDesignWork;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class SpecialWorkController
{
    public function __construct(private PortalSession $sessions, private SpecialDesignWork $work) {}

    public function grant(Request $request, string $category, int $account): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->work->grant($actor, $category, $account, $request->isMethod('delete')));

        return response()->noContent();
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request): JsonResponse {
            [$result, $created] = $this->work->store($actor, fn () => $request->validate(['key' => ['required', 'uuid'], 'kind' => ['required', 'in:external,big_project'],
                'title' => ['required', 'string', 'max:180'], 'brief' => ['required', 'string', 'max:10000'],
                'category' => ['required_if:kind,external', 'prohibited_unless:kind,external', 'string', 'max:80'],
                'requires_ceo_acc' => ['prohibited_unless:kind,big_project', 'boolean']]));

            return response()->json($result, $created ? 201 : 200);
        });
    }

    public function show(Request $request, int $project): JsonResponse
    {
        return response()->json($this->work->details($this->sessions->currentActor($request), $project))
            ->header('Cache-Control', 'private, no-store');
    }

    public function clientAcc(Request $request, int $project): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->work->clientAcc($actor, $project));

        return response()->noContent();
    }

    public function milestone(Request $request, int $project, ?int $milestone = null): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $project, $milestone): JsonResponse {
            [$result, $created] = $this->work->milestone($actor, $project, $milestone, fn (array $rules) => $request->validate($rules));

            return response()->json($result, $created ? 201 : 200);
        });
    }

    public function milestoneAction(Request $request, int $project, int $milestone, string $action, DesignPlanning $planning): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => response()->json(
            $this->work->milestoneAction($actor, $project, $milestone, $action, $planning, fn () => $request->validate(['revision' => ['required', 'integer', 'min:1']] + ($action === 'estimate' ? [
                'minutes' => ['required', 'integer', 'between:1,30000'],
            ] : []))),
        ));
    }

    public function ceoDecision(Request $request, int $project): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->work->ceoDecision($actor, $project, fn () => $request->validate(['decision' => ['required', 'in:approved,changes_requested'], 'reference' => ['required', 'string', 'max:1000']])));

        return response()->noContent();
    }

    public function close(Request $request, int $project): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->work->close($actor, $project, fn () => $request->validate(['handoff_reference' => ['required', 'string', 'max:1000']])['handoff_reference']));

        return response()->noContent();
    }
}
