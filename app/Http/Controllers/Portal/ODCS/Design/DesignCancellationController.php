<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\DesignCancellations;
use App\Services\Design\DesignRequestAccess;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DesignCancellationController
{
    public function __construct(
        private PortalSession $sessions,
        private DesignCancellations $workflow,
        private DesignRequestAccess $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed', 403);
        $leader = in_array($current['role'], CreativeRoleGroups::CREATIVE_LEADERS, true);
        $input = $request->validate([
            'design_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'status' => ['sometimes', 'required', 'in:pending,approved,rejected,superseded'],
        ]);
        $tasks = $leader ? $this->access->requests() : $this->access->visible($current);
        $queue = $tasks->join('design_cancellations as cancellations', 'cancellations.design_request_id', '=', 'requests.id')
            ->when(isset($input['design_id']), fn (Builder $query) => $query->where('requests.id', $input['design_id']))
            ->when(isset($input['status']), fn (Builder $query) => $query->where('cancellations.status', $input['status']));

        return response()->json($queue->orderByDesc('cancellations.id')->paginate(25, ['cancellations.*'])
            ->through($this->details(...)));
    }

    public function requestCancellation(Request $request, int $design): JsonResponse
    {
        return $this->open($request, $design, leader: false);
    }

    public function cancel(Request $request, int $design): JsonResponse
    {
        return $this->open($request, $design, leader: true);
    }

    public function decide(Request $request, int $design, int $cancellation): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design, $cancellation): JsonResponse {
            $this->requireLeader($current);
            $task = $this->access->task($design, lock: true);
            abort_if($task->accepted_at === null, 409);
            $input = $request->validate([
                'decision' => ['required', 'in:approved,rejected'], 'reason' => ['nullable', 'string', 'max:4000'],
            ]);

            return response()->json($this->details($this->workflow->decide($design, $cancellation, $task, $current, $input)));
        });
    }

    private function open(Request $request, int $design, bool $leader): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design, $leader): JsonResponse {
            abort_unless($current['state'] === 'completed', 403);
            if ($leader) {
                $this->requireLeader($current);
            }
            $task = $this->access->task($design, lock: true);
            $actor = $current['user']->id;
            abort_unless($leader || $task->user_id === $actor, 404);
            $input = $request->validate(['key' => ['required', 'uuid'], 'reason' => ['nullable', 'string', 'max:4000']]);
            [$record, $created] = $this->workflow->open($design, $task, $actor, $leader, $input);

            return response()->json($this->details($record), $created ? 201 : 200);
        });
    }

    private function requireLeader(array $current): void
    {
        abort_unless($current['state'] === 'completed' && in_array($current['role'], CreativeRoleGroups::CREATIVE_LEADERS, true), 403);
    }

    private function details(object $cancellation): array
    {
        $result = (array) $cancellation;
        unset($result['action_key']);

        return $result;
    }
}
